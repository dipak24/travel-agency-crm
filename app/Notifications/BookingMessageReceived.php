<?php

namespace App\Notifications;

use App\Models\BookingMessage;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BookingMessageReceived extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public BookingMessage $message) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->message->booking()->withoutGlobalScopes()->first();
        $toStaff = $this->message->sender_type === BookingMessage::FROM_CUSTOMER;

        return $this->transactionalMail(
            $this->message->tenant_id,
            $toStaff ? TransactionalEmailTypes::BOOKING_MESSAGE_TO_STAFF : TransactionalEmailTypes::BOOKING_MESSAGE_TO_CUSTOMER,
            [
                'recipient_name' => $toStaff ? $booking?->tenant->name : $notifiable->full_name,
                'sender_name' => $this->message->sender_name,
                'message_type' => BookingMessage::TYPES[$this->message->type] ?? 'Message',
                'message' => $this->message->body,
                'trip_name' => $booking?->trip_name,
                'booking_number' => $booking?->booking_number,
            ],
        );
    }
}
