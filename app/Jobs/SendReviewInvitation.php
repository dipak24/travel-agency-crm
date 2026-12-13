<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Models\Scopes\TenantScope;
use App\Services\ReviewRequests;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One booking's review invitation from a bulk send. Skips bookings already invited.
 */
class SendReviewInvitation implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $bookingId) {}

    public function handle(ReviewRequests $requests): void
    {
        $booking = Booking::query()->withoutGlobalScope(TenantScope::class)->with(['tenant', 'customer'])->find($this->bookingId);

        if ($booking === null || $booking->status !== 'completed' || $booking->tenant === null || $booking->tenant->status === 'suspended') {
            return;
        }

        app(TenantContext::class)->wrap($booking->tenant, fn (): bool => $requests->sendOnce($booking));
    }
}
