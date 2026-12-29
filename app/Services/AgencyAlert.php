<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Lead;
use App\Models\Payment;
use App\Models\Tenant;
use App\Notifications\BookingCreated;
use App\Notifications\InquiryReceived;
use App\Notifications\PaymentReceived;
use App\Services\Mail\TenantMailer;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;

/**
 * Every email that tells the agency something happened (new booking, website inquiry, online
 * payment, customer message, special date) goes through here, to the one address the agency chose: see
 * Tenant::notificationEmail(). Emails about a person's own account, such as password links, go to
 * that person instead.
 */
class AgencyAlert
{
    /**
     * Returns false when there is no address to use or the email could not be sent.
     */
    public function send(Tenant $tenant, Notification $notification, ?Model $related = null): bool
    {
        $email = $tenant->notificationEmail();

        return $email !== null
            && app(TenantMailer::class)->send($tenant->getKey(), NotificationFacade::route('mail', $email), $notification, $related);
    }

    /**
     * Waits for the surrounding transaction, so a booking that is rolled back alerts nobody and
     * the email shows the final price.
     */
    public function booking(Booking $booking): void
    {
        DB::afterCommit(function () use ($booking): void {
            $booking = $booking->fresh(['tenant', 'customer', 'createdByStaff']);

            if ($booking !== null) {
                $this->send($booking->tenant, new BookingCreated($booking), $booking);
            }
        });
    }

    /**
     * An online payment that went through. The customer's return and the gateway's own webhook can
     * both report the same payment at the same moment, so only the first one alerts.
     */
    public function payment(Payment $payment): void
    {
        DB::afterCommit(function () use ($payment): void {
            if (! Cache::add("payment-alert:{$payment->getKey()}", true, now()->addDay())) {
                return;
            }

            $payment = Payment::query()->withoutGlobalScopes()->findOrFail($payment->getKey());

            app(TenantContext::class)->wrap($payment->tenant, fn (): bool => $this->send($payment->tenant, new PaymentReceived($payment), $payment));
        });
    }

    /**
     * A lead from the agency's website: an inquiry or a departure waitlist sign-up.
     */
    public function inquiry(Lead $lead): void
    {
        DB::afterCommit(fn (): bool => $this->send($lead->tenant, new InquiryReceived($lead), $lead));
    }
}
