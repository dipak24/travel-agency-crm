<?php

namespace App\Notifications;

use App\Contracts\UnstoredEmail;
use App\Models\Subscriber;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Not stored in the communication log: opening its link resubscribes the address.
 */
class SubscriptionReconfirm extends Notification implements UnstoredEmail
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Subscriber $subscriber, public string $url) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->subscriber->tenant_id, TransactionalEmailTypes::SUBSCRIPTION_RECONFIRM, [
            'subscriber_name' => $this->subscriber->full_name ?: 'there',
            'action_url' => $this->url,
        ]);
    }
}
