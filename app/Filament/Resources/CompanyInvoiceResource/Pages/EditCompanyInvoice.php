<?php

namespace App\Filament\Resources\CompanyInvoiceResource\Pages;

use App\Filament\Resources\CompanyInvoiceResource;
use App\Models\CompanyInvoice;
use App\Models\CompanyInvoiceItem;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditCompanyInvoice extends EditRecord
{
    protected static string $resource = CompanyInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        // Each reloads the page, so the locked fields and status follow the new state.
        return [
            CompanyInvoiceResource::issueAction()->successRedirectUrl(fn (): string => $this->editUrl()),
            CompanyInvoiceResource::pdfAction()->color('gray'),
            CompanyInvoiceResource::cancelAction()->successRedirectUrl(fn (): string => $this->editUrl()),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var CompanyInvoice $invoice */
        $invoice = $this->getRecord();

        $data['items'] = $invoice->items()->oldest('id')->get()
            ->map(fn (CompanyInvoiceItem $item): array => [
                ...$item->only(['type', 'description', 'qty', 'unit_price']),
                'period_start' => $item->period_start?->toDateString(),
                'period_end' => $item->period_end?->toDateString(),
            ])
            ->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var CompanyInvoice $record */
        $items = $data['items'] ?? [];
        unset($data['items']);

        $record->update($data);
        $record->items()->delete();
        $record->items()->createMany($items);
        $record->refreshTotals();

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    private function editUrl(): string
    {
        return $this->getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
