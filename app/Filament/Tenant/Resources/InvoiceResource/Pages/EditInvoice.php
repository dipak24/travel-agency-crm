<?php

namespace App\Filament\Tenant\Resources\InvoiceResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Tenant\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Services\InvoicePaymentOptions;
use Filament\Resources\Pages\EditRecord;

class EditInvoice extends EditRecord
{
    use HasFullWidthForm;

    protected static string $resource = InvoiceResource::class;

    /**
     * An invoice without its own options yet shows the agency's, which is what it follows.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Invoice $record */
        $record = $this->getRecord();
        $data['payment_options'] = app(InvoicePaymentOptions::class)->configFor($record);

        return $data;
    }
}
