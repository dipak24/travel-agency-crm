<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * A failed email sent again from the communication log, exactly as it was first rendered.
 */
class ResentEmail extends Notification
{
    public function __construct(public string $subject, public string $html) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->subject)
            ->view(['html' => new HtmlString($this->html)]);
    }
}
