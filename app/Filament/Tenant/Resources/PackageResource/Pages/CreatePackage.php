<?php

namespace App\Filament\Tenant\Resources\PackageResource\Pages;

use App\Filament\Concerns\HasFullWidthForm;
use App\Filament\Concerns\HasTabbedSaveActions;
use App\Filament\Tenant\Resources\PackageResource;
use App\Filament\Tenant\Resources\PackageResource\Concerns\SyncsPackageExtras;
use Filament\Resources\Pages\CreateRecord;

class CreatePackage extends CreateRecord
{
    use HasFullWidthForm, HasTabbedSaveActions, SyncsPackageExtras;

    protected static string $resource = PackageResource::class;

    protected function afterCreate(): void
    {
        $this->syncPackageExtras();
    }
}
