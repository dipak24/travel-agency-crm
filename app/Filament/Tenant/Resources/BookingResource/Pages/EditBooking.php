<?php

namespace App\Filament\Tenant\Resources\BookingResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Concerns\HasTabbedSaveActions;
use App\Filament\Concerns\ManagesBookingConversation;
use App\Filament\Concerns\ManagesBookingDocuments;
use App\Filament\Tenant\Actions\PaymentDetailsActions;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\Concerns\SyncsBookingExtras;
use App\Filament\Tenant\Resources\InvoiceResource;
use App\Models\Booking;
use App\Models\BookingMessage;
use App\Models\Customer;
use App\Models\Invoice;
use App\Services\BookingInvoicing;
use App\Services\BookingSchedule;
use App\Services\InvoicePaymentLinks;
use App\Services\ManualPaymentLinks;
use App\Services\ReviewRequests;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class EditBooking extends EditRecord
{
    use HasFullWidthForm, HasTabbedSaveActions, ManagesBookingConversation, ManagesBookingDocuments, SyncsBookingExtras;

    protected static string $resource = BookingResource::class;

    protected ?int $customerBeforeSave = null;

    public function canReviewDocuments(): bool
    {
        return BookingResource::canEdit($this->getRecord());
    }

    public function answersRequests(): bool
    {
        return BookingResource::canEdit($this->getRecord());
    }

    protected function documentUploader(): string
    {
        return auth('tenant')->user()->email;
    }

    /**
     * The form is already open with the old values, and saving it would write them back. Only the
     * fields the request changed are refreshed, so other unsaved edits stay.
     */
    protected function afterRequestStatusChange(BookingMessage $request): void
    {
        $this->data['status'] = $this->getRecord()->refresh()->status;

        $addonKey = "record-{$request->booking_addon_id}";

        if (isset($this->data['addons'][$addonKey])) {
            $this->data['addons'][$addonKey]['status'] = $request->status === 'approved' ? 'approved' : ($request->status === 'rejected' ? 'rejected' : $this->data['addons'][$addonKey]['status']);
        }
    }

    public function getSubheading(): ?string
    {
        return $this->getRecord()->booking_number;
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('createInvoice')
                    ->label(fn (): string => $this->needsSupplementaryInvoice() ? 'Create invoice for the balance' : 'Create invoice from booking')
                    ->icon('heroicon-o-document-text')
                    ->requiresConfirmation()
                    ->modalDescription('Creates a draft invoice with one line per price line of this booking. Save any unsaved changes first.')
                    ->visible(fn (): bool => (bool) auth('tenant')->user()?->can('create', Invoice::class) && $this->canInvoice())
                    ->action(function (): void {
                        $invoice = app(BookingInvoicing::class)->createDraft($this->record, auth('tenant')->user());

                        $this->redirect(InvoiceResource::getUrl('edit', ['record' => $invoice]));
                    }),
                Action::make('paymentLink')
                    ->label('Copy payment link')
                    ->icon('heroicon-o-clipboard-document')
                    ->visible(fn (): bool => $this->openInvoices()->isNotEmpty())
                    ->modalHeading('Payment link')
                    ->modalDescription('Send this link to the customer by WhatsApp, SMS or email. They can pay without logging in, using the payment methods enabled for your agency.')
                    ->modalIcon('heroicon-o-link')
                    ->schema(fn (): array => [
                        Select::make('invoice_id')
                            ->label('Invoice')
                            ->options(fn (): array => $this->openInvoices()->mapWithKeys(fn (Invoice $invoice): array => [
                                $invoice->id => "{$invoice->invoice_no} — ".Money::format($invoice->balanceDue(), $invoice->currency).' due'
                                    .match (true) {
                                        $invoice->status === 'draft' => ' (draft — issue it first)',
                                        ! app(InvoicePaymentLinks::class)->canBePaidOnline($invoice) => ' (no payment method enabled)',
                                        default => '',
                                    },
                            ])->all())
                            ->default(fn (): ?int => $this->openInvoices()->first()?->id)
                            ->selectablePlaceholder(false)
                            ->live(),
                        ...InvoiceResource::paymentLinkFields(fn (Get $get): ?Invoice => $this->openInvoices()
                            ->first(fn (Invoice $invoice): bool => $invoice->id === (int) $get('invoice_id')
                                && app(InvoicePaymentLinks::class)->canBePaidOnline($invoice))),
                    ])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                PaymentDetailsActions::copyLink(fn (): ?Invoice => $this->invoiceAwaitingPayment())
                    ->visible(fn (): bool => app(ManualPaymentLinks::class)->isAvailable($this->record->tenant_id, $this->invoiceAwaitingPayment())),
                PaymentDetailsActions::email(fn (): ?Invoice => $this->invoiceAwaitingPayment(), fn (): ?Customer => $this->record->customer)
                    ->visible(fn (): bool => $this->record->customer?->email !== null
                        && app(ManualPaymentLinks::class)->isAvailable($this->record->tenant_id, $this->invoiceAwaitingPayment())),
                Action::make('sendReviewRequest')
                    ->label('Send review request')
                    ->icon('heroicon-o-star')
                    ->visible(fn (): bool => $this->canAskForReview() && filled($this->record->customer?->email))
                    ->requiresConfirmation()
                    ->modalDescription(fn (): string => "Email the review links to {$this->record->customer?->email}?"
                        .($this->record->review_requested_at ? " One was already sent on {$this->record->review_requested_at->format('j M Y')}." : ''))
                    ->action(function (): void {
                        if (! app(ReviewRequests::class)->send($this->record)) {
                            Notification::make()->title('Review request failed to send')->body('Check the tenant\'s mail settings.')->danger()->send();

                            return;
                        }

                        Notification::make()->title('Review request sent')->success()->send();
                    }),
                Action::make('copyReviewLink')
                    ->label('Copy review link')
                    ->icon('heroicon-o-clipboard-document')
                    ->visible(fn (): bool => $this->canAskForReview())
                    ->modalHeading('Review link')
                    ->modalDescription('Send this link to the customer by WhatsApp or SMS.')
                    ->schema(fn (): array => [
                        TextEntry::make('review_link')
                            ->label('Link')
                            ->state(app(ReviewRequests::class)->url($this->record))
                            ->copyable()
                            ->copyMessage('Link copied')
                            ->fontFamily('mono'),
                    ])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('downloadAllDocuments')
                    ->label('Download all documents')
                    ->icon('heroicon-o-archive-box-arrow-down')
                    ->visible(fn (): bool => $this->record->documents()->exists())
                    ->action(fn (): ?BinaryFileResponse => $this->downloadAllDocuments()),
            ])
                ->label('Booking actions')
                ->button()
                ->color('gray'),
        ];
    }

    private function canInvoice(): bool
    {
        $invoicing = app(BookingInvoicing::class);

        return ! $this->record->invoices()->where('status', '!=', 'cancelled')->exists()
            || $invoicing->draftFor($this->record) !== null
            || $invoicing->uninvoiced($this->record) > 0;
    }

    private function needsSupplementaryInvoice(): bool
    {
        return $this->record->invoices()->where('status', '!=', 'cancelled')->exists()
            && app(BookingInvoicing::class)->draftFor($this->record) === null;
    }

    protected function beforeSave(): void
    {
        $this->customerBeforeSave = $this->record->customer_id;
        $this->promoCodeBeforeSave = $this->record->promo_code;
        $this->seatsHeldBeforeSave = app(BookingSchedule::class)->seatsHeld($this->record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return BookingResource::prepareFormData($data, $this->getRecord(), (bool) ($this->data['refresh_rates'] ?? false));
    }

    protected function afterSave(): void
    {
        $this->syncBookingExtras();
        $this->syncLoneTraveller();
    }

    /**
     * A booking for one person has no Travellers section: its traveller is the customer, so a
     * change of customer replaces them. One with documents on file is left alone.
     */
    private function syncLoneTraveller(): void
    {
        $booking = $this->record->refresh()->unsetRelation('customer');

        if ((int) $booking->pax_count !== 1) {
            return;
        }

        if ((int) $booking->customer_id !== $this->customerBeforeSave && $booking->travelers()->count() === 1) {
            $booking->travelers()->whereDoesntHave('documents')->first()?->delete();
        }

        $booking->ensureLeadTraveller();
    }

    /**
     * The booking's invoices that still have money owing, newest first.
     *
     * @return Collection<int, Invoice>
     */
    private function openInvoices(): Collection
    {
        return $this->record->invoices()
            ->whereNotIn('status', ['cancelled', 'paid'])
            ->latest()
            ->get()
            ->filter(fn (Invoice $invoice): bool => $invoice->balanceDue() > 0)
            ->values();
    }

    /**
     * The newest issued invoice still owing, which the bank details link quotes. Without one the
     * link is the agency's general payment details.
     */
    private function invoiceAwaitingPayment(): ?Invoice
    {
        return $this->openInvoices()->first(fn (Invoice $invoice): bool => $invoice->status !== 'draft');
    }

    private function canAskForReview(): bool
    {
        return $this->record->status === 'completed' && app(ReviewRequests::class)->hasChannels($this->record->tenant_id);
    }

    /**
     * Zips every document on the booking (booking-level and per-traveller) into one download.
     */
    private function downloadAllDocuments(): ?BinaryFileResponse
    {
        /** @var Booking $booking */
        $booking = $this->record;
        $disk = Storage::disk('local');
        $zipPath = tempnam(sys_get_temp_dir(), 'booking-docs');
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($booking->documents()->with('traveler')->get() as $index => $document) {
            if (! $disk->exists($document->file_path)) {
                continue;
            }

            $folder = $document->traveler?->name ?? 'Booking';
            $zip->addFile($disk->path($document->file_path), sprintf('%s/%s-%d-%s', $folder, $document->doc_type, $index + 1, basename($document->file_path)));
        }

        $zip->close();

        return response()->download($zipPath, "booking-{$booking->getKey()}-documents.zip")->deleteFileAfterSend();
    }
}
