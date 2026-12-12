<?php

namespace App\Services;

use App\Enums\BookingType;
use App\Models\Booking;
use App\Models\FixedDeparture;
use App\Models\Package;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Applies the per-booking-type rules before a booking is saved, and moves fixed-departure seats
 * afterwards:
 *
 * - Fixed group: must join a departure; package and dates come from it; seats are reserved.
 * - Private group: package optional (custom trip); own dates; at least 2 travellers.
 * - Individual: package optional (custom trip); own dates.
 *
 * The end date is always start date + duration − 1, worked out here rather than trusted from input.
 *
 * Every type: 1 to 50 travellers; only published packages; a trip start in the future and an
 * arrival date before it. The package, departure and date rules apply to a new booking, or when
 * that value is changed, so bookings already under way or completed stay editable.
 */
class BookingSchedule
{
    public const MAX_PAX = 50;

    /**
     * Today in the agency's own timezone, as Y-m-d.
     */
    public static function today(): string
    {
        return static::now()->toDateString();
    }

    public static function tomorrow(): string
    {
        return static::now()->addDay()->toDateString();
    }

    private static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(app(TenantContext::class)->get()?->timezone ?: config('app.timezone'));
    }

    /**
     * @param  array<string, mixed>  $data  Form data (keys as on the bookings table).
     * @param  string  $errorPrefix  Prefix for validation error keys, e.g. "data." on a Filament page.
     * @param  ?Booking  $existing  The booking as saved, when editing one.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalize(array $data, string $errorPrefix = '', ?Booking $existing = null): array
    {
        $type = $data['booking_type'] instanceof BookingType
            ? $data['booking_type']
            : (BookingType::tryFrom((string) ($data['booking_type'] ?? '')) ?? BookingType::Individual);
        $data['booking_type'] = $type;
        $pax = $this->wholePax($data['pax_count'] ?? 1, $errorPrefix);

        if ($type->usesFixedDeparture()) {
            $departure = filled($data['fixed_departure_id'] ?? null)
                ? FixedDeparture::query()->find($data['fixed_departure_id'])
                : null;

            if ($departure === null) {
                throw ValidationException::withMessages([$errorPrefix.'fixed_departure_id' => 'Choose the fixed departure this group joins.']);
            }

            if ((int) $existing?->fixed_departure_id !== (int) $departure->getKey()) {
                $this->assertDepartureBookable($departure, $errorPrefix);
            }

            $data['package_id'] = $departure->package_id;
            $data['start_date'] = $departure->start_date->toDateString();
            $data['end_date'] = $departure->end_date->toDateString();
            $data['duration_days'] = (int) $departure->start_date->diffInDays($departure->end_date) + 1;
        } else {
            $data['fixed_departure_id'] = null;

            if (filled($data['start_date'] ?? null) && (int) ($data['duration_days'] ?? 0) > 0) {
                $data['end_date'] = CarbonImmutable::parse($data['start_date'])->addDays((int) $data['duration_days'] - 1)->toDateString();
            }
        }

        $package = filled($data['package_id'] ?? null) ? Package::query()->find($data['package_id']) : null;

        if ($type->requiresPackage() && $package === null) {
            throw ValidationException::withMessages([$errorPrefix.'package_id' => 'Choose the package for this booking.']);
        }

        if ($package !== null && (int) $existing?->package_id !== (int) $package->getKey() && ! $package->isPublished()) {
            $field = $type->usesFixedDeparture() ? 'fixed_departure_id' : 'package_id';

            throw ValidationException::withMessages([$errorPrefix.$field => 'Only published packages can be booked.']);
        }

        $this->assertDates($data, $type, $errorPrefix, $existing);

        $minimumPax = $type === BookingType::PrivateGroup ? 2 : 1;

        if ($pax < $minimumPax) {
            throw ValidationException::withMessages([$errorPrefix.'pax_count' => "This booking needs at least {$minimumPax} travellers."]);
        }

        return $data;
    }

    /**
     * @throws ValidationException
     */
    private function wholePax(mixed $value, string $errorPrefix): int
    {
        $pax = filter_var($value, FILTER_VALIDATE_INT);

        if ($pax === false || $pax < 1 || $pax > self::MAX_PAX) {
            throw ValidationException::withMessages([$errorPrefix.'pax_count' => 'Travellers must be a whole number from 1 to '.self::MAX_PAX.'.']);
        }

        return $pax;
    }

    /**
     * @throws ValidationException
     */
    private function assertDepartureBookable(FixedDeparture $departure, string $errorPrefix): void
    {
        $message = match (true) {
            in_array($departure->status, ['closed', 'cancelled'], true) => 'That departure is no longer open for booking.',
            $departure->start_date->toDateString() <= static::today() => 'That departure has already started.',
            default => null,
        };

        if ($message !== null) {
            throw ValidationException::withMessages([$errorPrefix.'fixed_departure_id' => $message]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function assertDates(array $data, BookingType $type, string $errorPrefix, ?Booking $existing): void
    {
        $date = fn (string $key): ?string => filled($data[$key] ?? null) ? CarbonImmutable::parse($data[$key])->toDateString() : null;
        $start = $date('start_date');
        $arrival = $date('arrival_date');
        $startChanged = $start !== $existing?->start_date?->toDateString();
        $arrivalChanged = $arrival !== $existing?->arrival_date?->toDateString();

        // A departure's own start is checked when the departure is chosen.
        if (! $type->usesFixedDeparture() && $start !== null && $startChanged && $start <= static::today()) {
            throw ValidationException::withMessages([$errorPrefix.'start_date' => 'The trip must start in the future.']);
        }

        if ($arrival === null) {
            return;
        }

        if ($arrivalChanged && $arrival < static::today()) {
            throw ValidationException::withMessages([$errorPrefix.'arrival_date' => 'The arrival date cannot be in the past.']);
        }

        if ($start !== null && ($startChanged || $arrivalChanged) && $arrival >= $start) {
            throw ValidationException::withMessages([$errorPrefix.'arrival_date' => 'The arrival date must be before the trip start date.']);
        }
    }

    /**
     * The departure seats a booking holds right now: a live booking on a departure holds its pax
     * there; cancelled bookings hold nothing. (normalize() clears the departure on every type but
     * fixed group, so only fixed-group bookings ever have one.)
     *
     * @return array{0: ?FixedDeparture, 1: int}
     */
    public function seatsHeld(Booking $booking): array
    {
        if ($booking->status === 'cancelled' || $booking->fixed_departure_id === null) {
            return [null, 0];
        }

        return [FixedDeparture::query()->find($booking->fixed_departure_id), (int) $booking->pax_count];
    }

    /**
     * Moves seats from what the booking held before a save to what it holds after it.
     *
     * @param  array{0: ?FixedDeparture, 1: int}  $before
     *
     * @throws ValidationException when the departure hasn't enough seats left.
     */
    public function moveSeats(array $before, Booking $after, string $errorPrefix = ''): void
    {
        [$toDeparture, $toPax] = $this->seatsHeld($after);

        try {
            app(FixedDepartureCapacity::class)->adjust($before[0], $before[1], $toDeparture, $toPax);
        } catch (LogicException $exception) {
            throw ValidationException::withMessages([$errorPrefix.'pax_count' => $exception->getMessage()]);
        }
    }
}
