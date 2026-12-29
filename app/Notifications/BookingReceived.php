<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer their website booking arrived. Only the booking's own customer gets it, never
 * the other travellers on it.
 */
class BookingReceived extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Booking $booking, public string $paymentUrl) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->transactionalMail($this->booking->tenant_id, TransactionalEmailTypes::BOOKING_RECEIVED, [
            'customer_name' => $notifiable->full_name,
            'booking_number' => $this->booking->booking_number,
            'trip_name' => $this->booking->trip_name,
            'start_date' => $this->booking->start_date?->toFormattedDateString() ?? 'To be confirmed',
            'pax_count' => $this->booking->pax_count,
            'booking_total' => $this->formatMoney((int) $this->booking->total_amount, $this->booking->tenant->currency),
            'action_url' => $this->paymentUrl,
        ]);
    }
}
