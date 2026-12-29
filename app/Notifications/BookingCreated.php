<?php

namespace App\Notifications;

use App\Filament\Tenant\Resources\BookingResource;
use App\Models\Booking;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Support\AgencySubdomain;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the agency about a new booking. Sent through App\Services\AgencyAlert.
 */
class BookingCreated extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Booking $booking) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking;
        $customer = $booking->customer;

        return $this->transactionalMail($booking->tenant_id, TransactionalEmailTypes::BOOKING_CREATED_TO_STAFF, [
            'booking_number' => $booking->booking_number,
            'trip_name' => $booking->trip_name,
            'start_date' => $booking->start_date?->toFormattedDateString() ?? 'Not set',
            'pax_count' => $booking->pax_count,
            'booking_total' => $this->formatMoney((int) $booking->total_amount, $booking->tenant->currency),
            'booking_source' => $booking->createdByStaff->name ?? 'Customer, on the website',
            'customer_name' => $customer->full_name ?? '—',
            'customer_email' => $customer->email ?? '—',
            'customer_mobile' => $customer?->formattedPhone('mobile') ?? '—',
            'booking_url' => AgencySubdomain::within($booking->tenant, fn (): string => BookingResource::getUrl('edit', ['record' => $booking], panel: 'tenant')),
        ]);
    }
}
