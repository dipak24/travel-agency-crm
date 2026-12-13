<?php

namespace App\Notifications;

use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a staff member that a customer's special date is coming up — see
 * App\Services\SpecialDateReminders.
 */
class SpecialDateReminder extends Notification
{
    use Queueable, RendersEmailTemplate;

    /**
     * @param  array<string, scalar|null>  $mergeData
     */
    public function __construct(public int $tenantId, public array $mergeData) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->tenantId, TransactionalEmailTypes::SPECIAL_DATE_REMINDER, $this->mergeData);
    }
}
