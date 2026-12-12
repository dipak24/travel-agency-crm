<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReviewRequest extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Booking $booking, public string $url) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->booking->tenant_id, TransactionalEmailTypes::REVIEW_REQUEST, [
            'customer_name' => $notifiable->full_name,
            'trip_name' => $this->booking->trip_name,
            'booking_number' => $this->booking->booking_number,
            'action_url' => $this->url,
        ]);
    }
}
