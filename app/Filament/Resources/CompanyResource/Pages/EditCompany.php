<?php

namespace App\Filament\Resources\CompanyResource\Pages;

use App\Filament\Concerns\HasContainedRelationManagerTabs;
use App\Filament\Resources\CompanyResource;
use App\Filament\Resources\TenantResource;
use App\Models\Company;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;

class EditCompany extends EditRecord
{
    use HasContainedRelationManagerTabs;

    protected static string $resource = CompanyResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Company $company */
        $company = $this->getRecord();

        return [
            Action::make('createTenant')
                ->label('Create tenant')
                ->icon('heroicon-o-building-office-2')
                ->visible(fn (): bool => TenantResource::canCreate() && $company->tenant()->withTrashed()->doesntExist())
                ->url(fn (): string => TenantResource::getUrl('create', ['company_id' => $company->getKey()])),
            Action::make('openTenant')
                ->label('Open tenant')
                ->icon('heroicon-o-building-office-2')
                ->color('gray')
                ->visible(fn (): bool => $company->tenant !== null && TenantResource::canEdit($company->tenant))
                ->url(fn (): string => TenantResource::getUrl('edit', ['record' => $company->tenant])),
        ];
    }
}
