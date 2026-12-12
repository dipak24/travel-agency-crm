<?php

namespace App\Filament\Tenant\Resources\BookingResource\Concerns;

use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Models\BookingIncludeExclude;
use App\Models\FixedDeparture;
use App\Models\PromoCode;
use App\Services\BookingPricing;
use App\Services\BookingSchedule;

/**
 * Shared save logic for CreateBooking and EditBooking. Syncs the form sections that aren't bound
 * to an Eloquent relationship (inclusion/exclusion rows), moves
 * fixed-departure seats, then re-prices the booking from its saved rows. Both pages run this
 * inside their database transaction, so a failed seat reservation rolls the whole save back.
 */
trait SyncsBookingExtras
{
    /**
     * Seats the booking held before this save: [departure, pax].
     *
     * @var array{0: ?FixedDeparture, 1: int}
     */
    protected array $seatsHeldBeforeSave = [null, 0];

    protected ?string $promoCodeBeforeSave = null;

    protected function syncBookingExtras(): void
    {
        BookingIncludeExclude::syncRows($this->record, BookingFormState::stateToRows(
            $this->data[BookingFormState::INCLUSIONS] ?? [],
            $this->data[BookingFormState::EXCLUSIONS] ?? [],
        ));

        app(BookingSchedule::class)->moveSeats($this->seatsHeldBeforeSave, $this->record->refresh(), 'data.');

        // Staff asked for today's package price, so today's group discount applies with it.
        if ($this->data['refresh_rates'] ?? false) {
            $this->record->discount_tiers = null;
        }

        app(BookingPricing::class)->recalculate($this->record);

        if (filled($this->record->promo_code) && $this->record->promo_code !== $this->promoCodeBeforeSave) {
            PromoCode::query()->where('code', $this->record->promo_code)->increment('used_count');
        }
    }
}
