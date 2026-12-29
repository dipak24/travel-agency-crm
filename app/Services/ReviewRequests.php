<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Tenant;
use App\Models\TenantReviewChannel;
use App\Notifications\ReviewRequest;
use App\Services\Mail\TenantMailer;
use App\Support\AgencySubdomain;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Asks customers to review a completed trip on the sites the agency chose
 * (App\Filament\Tenant\Pages\ReviewSettings, `tenants.review_settings` and
 * `tenant_review_channels`). Staff can send or copy the link from a booking; with automatic
 * sending on, it also goes out a set number of hours after the booking was marked completed.
 * `bookings.review_requested_at` keeps it to one automatic email per booking.
 */
class ReviewRequests
{
    /**
     * @var array<int, string>
     */
    public const DELAY_OPTIONS = [
        2 => '2 hours',
        5 => '5 hours',
        24 => '24 hours',
        48 => '48 hours',
        72 => '72 hours',
    ];

    public const DEFAULT_DELAY_HOURS = 24;

    /**
     * Trips completed longer ago than this are never emailed automatically, so switching the
     * feature on doesn't write to every past customer.
     */
    private const MAX_AGE_DAYS = 14;

    private const LINK_VALID_DAYS = 90;

    /**
     * @return array{enabled: bool, delay_hours: int}
     */
    public function settingsFor(Tenant $tenant): array
    {
        $delay = (int) ($tenant->review_settings['delay_hours'] ?? self::DEFAULT_DELAY_HOURS);

        return [
            'enabled' => (bool) ($tenant->review_settings['enabled'] ?? false),
            'delay_hours' => array_key_exists($delay, self::DELAY_OPTIONS) ? $delay : self::DEFAULT_DELAY_HOURS,
        ];
    }

    public function hasChannels(int $tenantId): bool
    {
        return PlanFeatures::allowsTenantId($tenantId, PlanFeatures::REVIEWS) && TenantReviewChannel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->exists();
    }

    public function url(Booking $booking): string
    {
        $booking->loadMissing('tenant');

        // The link names the booking by a random token, never its database id.
        if ($booking->review_token === null) {
            $booking->forceFill(['review_token' => Str::random(40)])->saveQuietly();
        }

        return AgencySubdomain::within($booking->tenant, fn (): string => URL::temporarySignedRoute(
            'public.reviews',
            now()->addDays(self::LINK_VALID_DAYS),
            ['token' => $booking->review_token],
        ));
    }

    /**
     * Emails the review link to the booking's customer. Returns false when it could not be sent.
     */
    public function send(Booking $booking): bool
    {
        if (blank($booking->customer?->email) || ! PlanFeatures::allowsTenantId($booking->tenant_id, PlanFeatures::REVIEWS)) {
            return false;
        }

        $delivered = app(TenantMailer::class)->send($booking->tenant_id, $booking->customer, new ReviewRequest($booking, $this->url($booking)), $booking);

        if ($delivered) {
            $booking->forceFill(['review_requested_at' => now()])->saveQuietly();
        }

        return $delivered;
    }

    /**
     * Sends the request only if this booking was never invited. The booking is claimed first, so
     * the scheduler and a bulk send running together can't both email it.
     */
    public function sendOnce(Booking $booking): bool
    {
        $claimed = Booking::query()->whereKey($booking->getKey())->whereNull('review_requested_at')->update(['review_requested_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        if ($this->send($booking)) {
            return true;
        }

        Booking::query()->whereKey($booking->getKey())->update(['review_requested_at' => null]);

        return false;
    }

    /**
     * Sends every automatic request that is due across all active tenants. Returns how many.
     */
    public function sendDue(): int
    {
        return Tenant::query()
            ->where('status', '!=', 'suspended')
            ->get()
            ->sum(fn (Tenant $tenant): int => app(TenantContext::class)->wrap(
                $tenant,
                fn (): int => $this->sendDueForTenant($tenant),
            ));
    }

    private function sendDueForTenant(Tenant $tenant): int
    {
        $settings = $this->settingsFor($tenant);

        if (! $settings['enabled'] || ! $this->hasChannels($tenant->id)) {
            return 0;
        }

        $sent = 0;

        Booking::query()
            ->where('status', 'completed')
            ->whereNull('review_requested_at')
            ->where('completed_at', '<=', now()->subHours($settings['delay_hours']))
            ->where('completed_at', '>=', now()->subDays(self::MAX_AGE_DAYS))
            ->whereHas('customer', fn ($query) => $query->whereNotNull('email'))
            ->with(['customer', 'tenant'])
            ->eachById(function (Booking $booking) use (&$sent): void {
                $sent += (int) $this->sendOnce($booking);
            });

        return $sent;
    }
}
