<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a booking and frees the departure seats it held. Invoices and payments are left as they
 * are. Does nothing to a booking that is already cancelled or completed.
 */
class BookingCancellation
{
    public function canCancel(Booking $booking): bool
    {
        return ! in_array($booking->status, ['cancelled', 'completed'], true);
    }

    public function cancel(Booking $booking): void
    {
        DB::transaction(function () use ($booking): void {
            // Re-read under a lock so two cancellations can't release the seats twice.
            Booking::query()->whereKey($booking->getKey())->lockForUpdate()->first();
            $booking->refresh();

            if (! $this->canCancel($booking)) {
                return;
            }

            [$departure, $pax] = app(BookingSchedule::class)->seatsHeld($booking);

            if ($departure !== null) {
                app(FixedDepartureCapacity::class)->release($departure, $pax);
            }

            $booking->update(['status' => 'cancelled']);
        });
    }
}
