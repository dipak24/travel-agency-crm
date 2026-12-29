<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Resources\TenantResource;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use App\Models\TenantUser;
use App\Services\TenantOnboarding;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class CreateTenant extends CreateRecord
{
    use HasFullWidthForm;

    protected static string $resource = TenantResource::class;

    private ?string $ownerEmail = null;

    /**
     * Opened from a company's page (?company_id=…): start with that company's details.
     */
    protected function afterFill(): void
    {
        $companyId = TenantResource::requestedCompanyId();

        if ($companyId !== null) {
            $this->data = [...$this->data, 'company_id' => $companyId, ...TenantResource::detailsFrom($companyId)];
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        $this->ownerEmail = $data['owner_email'] ?? null;

        return app(TenantOnboarding::class)->create(
            Company::query()->findOrFail($data['company_id']),
            Arr::except($data, ['company_id', 'plan_id', 'owner_name', 'owner_email']),
            $this->ownerEmail === null ? null : ['name' => $data['owner_name'], 'email' => $this->ownerEmail],
            isset($data['plan_id']) ? SubscriptionPlan::query()->findOrFail($data['plan_id']) : null,
        );
    }

    /**
     * The Super Admin never sets the owner's password — email the owner a link to choose it.
     */
    protected function afterCreate(): void
    {
        $owner = $this->ownerEmail === null
            ? null
            : TenantUser::query()->withoutGlobalScopes()->where('email', $this->ownerEmail)->first();

        if ($owner !== null) {
            TenantResource::sendStaffAccessLink($owner);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
