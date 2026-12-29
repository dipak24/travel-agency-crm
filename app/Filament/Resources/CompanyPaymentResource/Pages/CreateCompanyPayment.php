<?php

namespace App\Filament\Resources\CompanyPaymentResource\Pages;

use App\Filament\Resources\CompanyInvoiceResource;
use App\Filament\Resources\CompanyPaymentResource;
use Filament\Resources\Pages\CreateRecord;

class CreateCompanyPayment extends CreateRecord
{
    protected static string $resource = CompanyPaymentResource::class;

    /**
     * Opened from a company's page (?company_id=…): start with that company.
     */
    protected function afterFill(): void
    {
        $company = CompanyInvoiceResource::requestedCompany();

        if ($company !== null) {
            $this->data = [...$this->data, 'company_id' => $company->id, 'currency' => $company->currency];
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
