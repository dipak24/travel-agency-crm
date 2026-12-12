<?php

namespace App\Filament\Tenant\Resources\SubscriberResource\Pages;

use App\Filament\Tenant\Resources\SubscriberResource;
use App\Services\SubscriberSpreadsheet;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListSubscribers extends ListRecords
{
    protected static string $resource = SubscriberResource::class;

    private const ERRORS_SHOWN = 10;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('import')
                    ->label('Import CSV or Excel')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->authorize('create', SubscriberResource::getModel())
                    ->modalDescription('New email addresses are added. Existing subscribers and addresses that unsubscribed are left as they are. No email is sent.')
                    ->schema([
                        FileUpload::make('file')
                            ->required()
                            ->storeFiles(false)
                            ->maxSize(5120)
                            ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->info('A .csv or .xlsx file, up to 5 MB and 5,000 rows. Download the sample template for the columns.'),
                    ])
                    ->action(fn (array $data) => $this->import($data['file'])),
                Action::make('sample')
                    ->label('Sample import template')
                    ->icon('heroicon-o-document-text')
                    ->schema([$this->formatField()])
                    ->action(fn (array $data): BinaryFileResponse => $this->download(
                        app(SubscriberSpreadsheet::class)->template($data['format']),
                        "subscriber-import-template.{$data['format']}",
                    )),
                Action::make('downloadRejected')
                    ->label('Download rejected rows')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->authorize('create', SubscriberResource::getModel())
                    ->visible(fn (): bool => Cache::has($this->rejectedRowsKey()))
                    ->action(fn (): BinaryFileResponse => $this->download(
                        app(SubscriberSpreadsheet::class)->problemsFile(Cache::get($this->rejectedRowsKey(), [])),
                        'rejected-subscribers.csv',
                    )),
                Action::make('export')
                    ->label('Export')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->authorize('viewAny', SubscriberResource::getModel())
                    ->modalDescription('Exports every subscriber matching the current search and filters.')
                    ->schema([$this->formatField()])
                    ->action(fn (array $data): BinaryFileResponse => $this->download(
                        app(SubscriberSpreadsheet::class)->export($this->getFilteredSortedTableQuery()->with('country')->lazy(), $data['format']),
                        'subscribers-'.now()->format('Y-m-d').".{$data['format']}",
                    )),
            ])
                ->label('Import / export')
                ->icon('heroicon-o-arrows-up-down')
                ->button()
                ->color('gray'),
            CreateAction::make(),
        ];
    }

    private function formatField(): Select
    {
        return Select::make('format')->options(SubscriberSpreadsheet::FORMATS)->default('csv')->required()->selectablePlaceholder(false);
    }

    private function download(string $path, string $name): BinaryFileResponse
    {
        return response()->download($path, $name)->deleteFileAfterSend();
    }

    private function import(TemporaryUploadedFile $file): void
    {
        $format = Str::lower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';

        try {
            $result = app(SubscriberSpreadsheet::class)->import($file->getRealPath(), $format);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title('Nothing was imported')->body($exception->getMessage())->persistent()->send();

            return;
        }

        $result['problems'] === []
            ? Cache::forget($this->rejectedRowsKey())
            : Cache::put($this->rejectedRowsKey(), $result['problems'], now()->addHour());

        $lines = collect($result['problems'])
            ->take(self::ERRORS_SHOWN)
            ->map(fn (array $problem): string => e("Row {$problem['row']}: {$problem['reason']}"));

        if (count($result['problems']) > self::ERRORS_SHOWN) {
            $lines->push('More rows were not imported. Use Import / export → Download rejected rows.');
        }

        Notification::make()
            ->title("Imported {$result['imported']}, skipped {$result['skipped']}, failed {$result['failed']}")
            ->body($lines->implode('<br>') ?: null)
            ->status($result['failed'] > 0 ? 'warning' : 'success')
            ->persistent()
            ->send();
    }

    private function rejectedRowsKey(): string
    {
        return 'subscriber-import-rejected:'.auth('tenant')->id();
    }
}
