<?php

namespace App\Filament\Tenant\Resources\IncludeExcludeResource\Pages;

use App\Filament\Tenant\Resources\IncludeExcludeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIncludeExcludes extends ListRecords
{
    protected static string $resource = IncludeExcludeResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
