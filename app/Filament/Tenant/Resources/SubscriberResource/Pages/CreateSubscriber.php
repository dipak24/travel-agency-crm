<?php

namespace App\Filament\Tenant\Resources\SubscriberResource\Pages;

use App\Enums\SubscriberStatus;
use App\Filament\Tenant\Resources\SubscriberResource;
use App\Models\Subscriber;
use App\Services\Subscriptions;
use Filament\Resources\Pages\CreateRecord;

class CreateSubscriber extends CreateRecord
{
    protected static string $resource = SubscriberResource::class;

    protected function afterCreate(): void
    {
        /** @var Subscriber $subscriber */
        $subscriber = $this->getRecord();

        if (($this->data['send_confirmation'] ?? false) && $subscriber->status === SubscriberStatus::Active) {
            app(Subscriptions::class)->sendWelcome($subscriber);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
