<?php

namespace App\Filament\Resources\CompanyPaymentResource\Pages;

use App\Filament\Resources\CompanyPaymentResource;
use Filament\Resources\Pages\EditRecord;

class EditCompanyPayment extends EditRecord
{
    protected static string $resource = CompanyPaymentResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
