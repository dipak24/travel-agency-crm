<?php

namespace App\Filament\Tenant\Resources\SubscriberResource\Pages;

use App\Filament\Tenant\Resources\SubscriberResource;
use Filament\Resources\Pages\EditRecord;

class EditSubscriber extends EditRecord
{
    protected static string $resource = SubscriberResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
