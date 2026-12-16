<?php

namespace App\Services;

use App\Models\BookingWaitlist;
use App\Models\TenantUser;
use App\Notifications\WaitlistSeatAvailable;
use App\Services\Mail\TenantMailer;
use App\Support\PlanFeatures;
use Illuminate\Support\Facades\Notification;
use LogicException;

/**
 * The staff-driven half of the departure waitlist (visitors join it through the public API — see
 * PublicInquiry::joinWaitlist()). Notifying is deliberately manual: staff decide who gets offered
 * a freed-up seat, since capacity can open for reasons (a cancellation, a raised slot count) the
 * app can't judge on its own.
 */
class WaitlistNotifier
{
    /**
     * Emails the waitlisted customer that seats are available. Returns false (and leaves the entry
     * `waiting`) when the email could not be delivered.
     */
    public function notify(BookingWaitlist $entry, TenantUser $staff): bool
    {
        abort_unless(PlanFeatures::allowsTenantId($entry->tenant_id, PlanFeatures::WAITLISTS), 403, PlanFeatures::message(PlanFeatures::WAITLISTS));

        if ($entry->status !== 'waiting') {
            throw new LogicException('Only a waiting waitlist entry can be notified.');
        }

        $recipient = $entry->customer ?? (filled($entry->contactEmail()) ? Notification::route('mail', $entry->contactEmail()) : null);

        if ($recipient === null) {
            throw new LogicException('This waitlist entry has no email address to notify.');
        }

        $delivered = app(TenantMailer::class)->send($entry->tenant_id, $recipient, new WaitlistSeatAvailable($entry));

        if ($delivered) {
            $entry->update([
                'status' => 'notified',
                'notified_at' => now(),
                'notified_by_staff_id' => $staff->id,
            ]);
        }

        return $delivered;
    }
}
