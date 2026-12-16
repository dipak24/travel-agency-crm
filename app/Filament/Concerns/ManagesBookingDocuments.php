<?php

namespace App\Filament\Concerns;

use App\Models\Booking;
use App\Models\BookingDocument;
use App\Support\StoredFiles;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The per-file and per-traveller document actions behind the checklist in
 * resources/views/filament/bookings/documents.blade.php, for the staff booking page and the
 * customer's own. Every action resolves its traveller and document through the booking being
 * viewed, so an id from another booking finds nothing.
 */
trait ManagesBookingDocuments
{
    /**
     * Staff verify, reject and remove files; customers only add them.
     */
    public function canReviewDocuments(): bool
    {
        return false;
    }

    abstract protected function documentUploader(): string;

    public function uploadDocumentAction(): Action
    {
        return Action::make('uploadDocument')
            ->label('Upload')
            ->icon('heroicon-m-arrow-up-tray')
            ->size('sm')
            ->link()
            ->modalHeading(fn (array $arguments): string => 'Upload '.(BookingDocument::TYPES[$arguments['type'] ?? ''] ?? 'document'))
            ->modalDescription(BookingDocument::UPLOAD_RULES_HINT)
            ->modalSubmitActionLabel('Upload')
            ->schema([
                FileUpload::make('files')
                    ->label('Files')
                    ->disk('local')
                    ->directory('booking-documents')
                    ->visibility('private')
                    ->multiple()
                    ->maxFiles(BookingDocument::MAX_OTHER_FILES)
                    ->required()
                    ->acceptedFileTypes(BookingDocument::ACCEPTED_MIME_TYPES)
                    ->minSize(BookingDocument::MIN_SIZE_KB)
                    ->maxSize(BookingDocument::MAX_SIZE_KB),
            ])
            ->action(function (array $arguments, array $data): void {
                $traveler = filled($arguments['traveller'] ?? null)
                    ? $this->documentBooking()->travelers()->find($arguments['traveller'])
                    : null;

                if (filled($arguments['traveller'] ?? null) && $traveler === null) {
                    foreach ((array) ($data['files'] ?? []) as $path) {
                        StoredFiles::delete('local', $path);
                    }

                    Notification::make()->title('That traveller is not part of this booking.')->danger()->send();

                    return;
                }

                $added = BookingDocument::addCustomerUploads(
                    $this->documentBooking(),
                    [$arguments['type'] ?? '' => $data['files'] ?? []],
                    $this->documentUploader(),
                    $traveler,
                );

                Notification::make()->title("{$added} file(s) uploaded — awaiting verification")->success()->send();
            });
    }

    public function verifyDocumentAction(): Action
    {
        return Action::make('verifyDocument')
            ->label('Verify')
            ->icon('heroicon-m-check')
            ->color('success')
            ->size('sm')
            ->link()
            ->requiresConfirmation()
            ->modalDescription('The customer is emailed that this document is verified.')
            ->action(function (array $arguments): void {
                $this->reviewDocument($arguments, BookingDocument::STATUS_VERIFIED);
            });
    }

    public function rejectDocumentAction(): Action
    {
        return Action::make('rejectDocument')
            ->label('Reject')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->size('sm')
            ->link()
            ->modalHeading('Reject document')
            ->modalDescription('The customer is emailed your note and can upload a new file.')
            ->schema([
                Textarea::make('note')->limit(500)->label('Why is it rejected?')->required()->rows(3),
            ])
            ->action(function (array $arguments, array $data): void {
                $this->reviewDocument($arguments, BookingDocument::STATUS_REJECTED, $data['note']);
            });
    }

    public function deleteDocumentAction(): Action
    {
        return Action::make('deleteDocument')
            ->label('Remove')
            ->icon('heroicon-m-trash')
            ->color('gray')
            ->size('sm')
            ->link()
            ->requiresConfirmation()
            ->action(function (array $arguments): void {
                abort_unless($this->canReviewDocuments(), 403);

                $this->documentBooking()->documents()->find($arguments['document'] ?? null)?->delete();

                Notification::make()->title('Document removed')->success()->send();
            });
    }

    public function downloadDocumentAction(): Action
    {
        return Action::make('downloadDocument')
            ->label('Download')
            ->icon('heroicon-m-arrow-down-tray')
            ->color('gray')
            ->size('sm')
            ->link()
            ->action(function (array $arguments): ?StreamedResponse {
                $path = $this->documentBooking()->documents()->find($arguments['document'] ?? null)?->file_path;

                if ($path === null || ! Storage::disk('local')->exists($path)) {
                    Notification::make()->title('That file is not available.')->danger()->send();

                    return null;
                }

                return Storage::disk('local')->download($path);
            });
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function reviewDocument(array $arguments, string $status, ?string $note = null): void
    {
        abort_unless($this->canReviewDocuments(), 403);

        $document = $this->documentBooking()->documents()->find($arguments['document'] ?? null);

        if ($document === null) {
            Notification::make()->title('That document is not part of this booking.')->danger()->send();

            return;
        }

        $document->update([
            'status' => $status,
            'rejection_reason' => $note,
            'reviewed_by_staff_id' => auth('tenant')->id(),
            'reviewed_at' => now(),
        ]);

        Notification::make()->title('Document '.$status)->success()->send();
    }

    private function documentBooking(): Booking
    {
        /** @var Booking $booking */
        $booking = $this->getRecord();

        return $booking;
    }
}
