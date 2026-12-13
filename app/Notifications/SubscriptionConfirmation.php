<?php

namespace App\Notifications;

use App\Models\Subscriber;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SubscriptionConfirmation extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Subscriber $subscriber, public string $unsubscribeUrl) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->subscriber->tenant_id, TransactionalEmailTypes::SUBSCRIPTION_CONFIRMATION, [
            'subscriber_name' => $this->subscriber->full_name ?: 'there',
            'unsubscribe_url' => $this->unsubscribeUrl,
        ], $this->unsubscribeUrl);
    }
}
