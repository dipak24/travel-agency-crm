<?php

namespace App\Services;

use App\Models\Tenant;
use Carbon\CarbonImmutable;

/**
 * Issues Booking IDs such as BK-2026-000001. Each agency has its own sequence, restarting every
 * year in the agency's timezone; bookings.booking_number is also unique per agency in the
 * database. A number is never reused, even after a booking is deleted.
 */
class BookingNumberGenerator
{
    public function __construct(private TenantSequence $sequence) {}

    public function next(int $tenantId): string
    {
        $timezone = Tenant::query()->withTrashed()->whereKey($tenantId)->value('timezone');
        $year = CarbonImmutable::now($timezone ?: config('app.timezone'))->year;

        return sprintf('BK-%d-%06d', $year, $this->sequence->next($tenantId, 'booking_sequences', (string) $year));
    }
}
