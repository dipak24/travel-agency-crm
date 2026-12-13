<?php

namespace App\Filament\Tenant\Resources\CustomerResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Concerns\HasTabbedSaveActions;
use App\Filament\Tenant\Resources\CustomerResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditCustomer extends EditRecord
{
    use HasFullWidthForm, HasTabbedSaveActions;

    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function getExitUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
