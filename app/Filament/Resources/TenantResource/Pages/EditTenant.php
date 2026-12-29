<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Resources\TenantResource;
use App\Models\Tenant;
use App\Services\TenantOnboarding;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

class EditTenant extends EditRecord
{
    use HasFullWidthForm;

    protected static string $resource = TenantResource::class;

    /**
     * @var ?array{name: string, email: string}
     */
    private ?array $newOwner = null;

    /**
     * The owner is asked for when the dashboard is switched on for a tenant that has no staff yet.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (isset($data['owner_email'])) {
            $this->newOwner = ['name' => $data['owner_name'], 'email' => $data['owner_email']];
        }

        return Arr::except($data, ['owner_name', 'owner_email']);
    }

    protected function afterSave(): void
    {
        if ($this->newOwner === null) {
            return;
        }

        /** @var Tenant $tenant */
        $tenant = $this->getRecord();

        TenantResource::sendStaffAccessLink(app(TenantOnboarding::class)->createOwner($tenant, $this->newOwner));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
