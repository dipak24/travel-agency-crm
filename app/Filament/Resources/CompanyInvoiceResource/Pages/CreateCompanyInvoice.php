<?php

namespace App\Filament\Resources\CompanyInvoiceResource\Pages;

use App\Filament\Resources\CompanyInvoiceResource;
use App\Models\CompanyInvoice;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCompanyInvoice extends CreateRecord
{
    protected static string $resource = CompanyInvoiceResource::class;

    /**
     * Opened from a company's page (?company_id=…): start with that company's details.
     */
    protected function afterFill(): void
    {
        $company = CompanyInvoiceResource::requestedCompany();

        if ($company !== null) {
            $this->data = [...$this->data, 'company_id' => $company->id, 'currency' => $company->currency, ...$company->billedDetails()];
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        $items = $data['items'] ?? [];
        unset($data['items']);

        $invoice = CompanyInvoice::query()->create($data);
        $invoice->items()->createMany($items);
        $invoice->refreshTotals();

        return $invoice;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
