<?php

namespace App\Services;

use App\Enums\BookingType;
use App\Enums\DiscountType;
use App\Enums\PricingUnit;
use App\Models\Booking;
use App\Models\BookingAddon;
use App\Models\BookingIncludeExclude;
use App\Models\FixedDeparture;
use App\Models\GroupDiscountTier;
use App\Models\Package;
use App\Models\PromoCode;
use App\Support\BookingQuote;
use App\Support\Money;
use Illuminate\Support\Str;

/**
 * The single source of truth for a booking's price. Every total is built from traceable lines:
 *
 *   per-person price × pax
 *   − group discount (fixed and private groups only; best matching tier, package-specific first)
 *   ± inclusion/exclusion changes against the package defaults
 *   + approved add-ons
 *   + surcharge
 *   − staff discount
 *   − promo code
 *
 * The total never goes below zero. Gift vouchers are credit against an invoice, not a price change.
 *
 * A saved booking is priced only from its own snapshot (price per person, inclusion rows, add-ons,
 * discount tiers and promo terms), so later catalog edits don't change it.
 */
class BookingPricing
{
    /**
     * The starting per-person price for a booking: the departure's override, else the package's
     * price, else zero (a custom trip priced by hand).
     */
    public function defaultPerPersonPrice(?Package $package, ?FixedDeparture $departure = null): int
    {
        return $departure?->price_override ?? $package?->sales_price ?? 0;
    }

    /**
     * Price a booking from raw values (all money in cents).
     *
     * @param  array<int, array{title: string, type: string, default_included: ?bool, unit_price: int, pricing_unit: PricingUnit|string|null}>  $items
     * @param  array<int, array{label: string, price: int, status: string}>  $addons
     * @param  ?list<array<string, mixed>>  $tiers  Discount tiers to apply; null means the current ones.
     * @param  ?array{code: string, type: string, value: int}  $promo
     */
    public function calculate(
        BookingType|string|null $bookingType,
        ?int $packageId,
        int $pax,
        int $days,
        int $perPersonPrice,
        array $items = [],
        array $addons = [],
        ?array $tiers = null,
        int $surcharge = 0,
        ?string $surchargeReason = null,
        int $staffDiscount = 0,
        ?string $staffDiscountReason = null,
        ?array $promo = null,
        string $currency = '',
    ): BookingQuote {
        $bookingType = $bookingType instanceof BookingType ? $bookingType : (BookingType::tryFrom((string) $bookingType) ?? BookingType::Individual);
        $pax = max(1, $pax);
        $days = max(1, $days);
        $perPersonPrice = max(0, $perPersonPrice);

        $lines = [];

        $baseAmount = $perPersonPrice * $pax;
        $lines[] = [
            'kind' => 'base',
            'label' => $packageId === null ? 'Trip price' : 'Package price',
            'detail' => Money::format($perPersonPrice, $currency).' × '.$pax.' '.($pax === 1 ? 'person' : 'people'),
            'amount' => $baseAmount,
        ];

        [$tier, $groupDiscountAmount] = $bookingType->earnsGroupDiscount()
            ? $this->groupDiscount($tiers ?? $this->currentTiers($packageId), $pax, $baseAmount)
            : [null, 0];

        if ($tier !== null && $groupDiscountAmount > 0) {
            $lines[] = [
                'kind' => 'discount',
                'label' => 'Group discount',
                'detail' => $this->describeTier($tier, $currency),
                'amount' => -$groupDiscountAmount,
            ];
        }

        $inclusionsAdjustment = 0;

        foreach ($items as $item) {
            $unit = $this->pricingUnit($item['pricing_unit'] ?? null);
            $units = $unit->units($pax, $days);
            $lineTotal = max(0, (int) $item['unit_price']) * $units;
            $delta = self::itemDelta($item['type'], $item['default_included'] ?? null, $lineTotal);

            if ($delta === 0) {
                continue;
            }

            $inclusionsAdjustment += $delta;
            $lines[] = [
                'kind' => 'inclusion',
                'label' => ($delta > 0 ? 'Added: ' : 'Removed: ').$item['title'],
                'detail' => Money::format($item['unit_price'], $currency).' × '.$units.' '.$unit->shortLabel(),
                'amount' => $delta,
            ];
        }

        $addonsAmount = 0;

        foreach ($addons as $addon) {
            if (! in_array($addon['status'], BookingAddon::BILLABLE_STATUSES, true)) {
                continue;
            }

            $price = max(0, (int) $addon['price']);
            $addonsAmount += $price;
            $lines[] = [
                'kind' => 'addon',
                'label' => 'Add-on: '.$addon['label'],
                'detail' => null,
                'amount' => $price,
            ];
        }

        $surcharge = max(0, $surcharge);

        if ($surcharge > 0) {
            $lines[] = ['kind' => 'surcharge', 'label' => 'Surcharge', 'detail' => $surchargeReason, 'amount' => $surcharge];
        }

        $beforeDiscounts = max(0, $baseAmount - $groupDiscountAmount + $inclusionsAdjustment + $addonsAmount + $surcharge);
        $staffDiscount = min(max(0, $staffDiscount), $beforeDiscounts);

        if ($staffDiscount > 0) {
            $lines[] = ['kind' => 'staff_discount', 'label' => 'Discount', 'detail' => $staffDiscountReason, 'amount' => -$staffDiscount];
        }

        $promoDiscount = 0;

        if ($promo !== null) {
            $remaining = $beforeDiscounts - $staffDiscount;
            $promoDiscount = max(0, min($remaining, $promo['type'] === 'percent'
                ? (int) round($remaining * $promo['value'] / 100)
                : $promo['value']));

            if ($promoDiscount > 0) {
                $lines[] = ['kind' => 'promo', 'label' => 'Promo code '.$promo['code'], 'detail' => null, 'amount' => -$promoDiscount];
            }
        }

        return new BookingQuote(
            perPersonPrice: $perPersonPrice,
            pax: $pax,
            days: $days,
            baseAmount: $baseAmount,
            groupDiscountTierId: $groupDiscountAmount > 0 ? ($tier['id'] ?? null) : null,
            groupDiscountAmount: $groupDiscountAmount,
            inclusionsAdjustment: $inclusionsAdjustment,
            addonsAmount: $addonsAmount,
            surchargeAmount: $surcharge,
            staffDiscountAmount: $staffDiscount,
            promoDiscountAmount: $promoDiscount,
            total: $beforeDiscounts - $staffDiscount - $promoDiscount,
            lines: $lines,
        );
    }

    /**
     * Re-price a saved booking from its own rows, refreshing each inclusion row's units and line
     * total, writing every amount column plus total_amount, and rebuilding its draft invoice.
     */
    public function recalculate(Booking $booking): BookingQuote
    {
        $quote = $this->quoteFor($booking, persistLineTotals: true);
        $attributes = $quote->toBookingAttributes();

        // The tier may have been deleted since the booking took its snapshot.
        if ($attributes['group_discount_tier_id'] !== null && ! GroupDiscountTier::query()->whereKey($attributes['group_discount_tier_id'])->exists()) {
            $attributes['group_discount_tier_id'] = null;
        }

        $booking->forceFill([
            ...$attributes,
            'discount_tiers' => ['package_id' => $booking->package_id, 'tiers' => $this->tiersFor($booking)],
        ]);

        if ($booking->isDirty()) {
            $booking->save();
        }

        app(BookingInvoicing::class)->syncDrafts($booking, $quote);

        return $quote;
    }

    /**
     * The terms a promo code gives this booking: the ones already recorded on it, else the code's
     * current terms. Null when there is no such code.
     *
     * @return ?array{code: string, type: string, value: int}
     */
    public function promoTerms(?string $code, ?Booking $booking = null): ?array
    {
        $code = Str::upper(trim((string) $code));

        if ($code === '') {
            return null;
        }

        if ($booking?->promo_code === $code) {
            return ['code' => $code, 'type' => (string) $booking->promo_discount_type, 'value' => (int) $booking->promo_discount_value];
        }

        $promo = PromoCode::query()->where('code', $code)->first();

        return $promo === null ? null : ['code' => $code, 'type' => $promo->discount_type, 'value' => (int) $promo->discount_value];
    }

    /**
     * The discount tiers on offer today for a package (its own, and those for every package).
     *
     * @return list<array{id: int, package_id: ?int, min_pax: int, max_pax: ?int, discount_type: string, discount_value: int}>
     */
    public function currentTiers(?int $packageId): array
    {
        return GroupDiscountTier::query()
            ->where(fn ($query) => $query->whereNull('package_id')->when($packageId, fn ($q) => $q->orWhere('package_id', $packageId)))
            ->orderBy('min_pax')
            ->get()
            ->map(fn (GroupDiscountTier $tier): array => $tier->only(['id', 'package_id', 'min_pax', 'max_pax', 'discount_type', 'discount_value']))
            ->values()
            ->all();
    }

    /**
     * The booking's own tiers; today's when it has none yet or has moved to another package.
     *
     * @return list<array<string, mixed>>
     */
    public function tiersFor(Booking $booking): array
    {
        $snapshot = $booking->discount_tiers;

        return $snapshot !== null && $snapshot['package_id'] === $booking->package_id
            ? $snapshot['tiers']
            : $this->currentTiers($booking->package_id);
    }

    /**
     * Price a saved booking from its own rows without changing the booking — e.g. to show the
     * breakdown in the customer portal.
     */
    public function quoteFor(Booking $booking, bool $persistLineTotals = false): BookingQuote
    {
        $booking->loadMissing('package');
        $pax = max(1, (int) $booking->pax_count);
        $days = $this->daysFor($booking);

        $items = [];

        foreach ($booking->includeExcludes()->orderBy('sort_order')->get() as $row) {
            /** @var BookingIncludeExclude $row */
            $unit = $this->pricingUnit($row->pricing_unit);
            $units = $unit->units($pax, $days);
            $row->forceFill(['units' => $units, 'line_total' => $row->unit_price * $units]);

            if ($persistLineTotals && $row->isDirty()) {
                $row->save();
            }

            $items[] = [
                'title' => $row->title,
                'type' => $row->type,
                'default_included' => $row->default_included,
                'unit_price' => $row->unit_price,
                'pricing_unit' => $unit,
            ];
        }

        $addons = $booking->addons()->with('service')->get()->map(fn (BookingAddon $addon): array => [
            'label' => $addon->label().' × '.$addon->quantity,
            'price' => $addon->price,
            'status' => $addon->status,
        ])->all();

        return $this->calculate(
            bookingType: $booking->booking_type,
            packageId: $booking->package_id,
            pax: $pax,
            days: $days,
            perPersonPrice: (int) $booking->per_person_price,
            items: $items,
            addons: $addons,
            tiers: $this->tiersFor($booking),
            surcharge: (int) $booking->surcharge_amount,
            surchargeReason: $booking->surcharge_reason,
            staffDiscount: (int) $booking->staff_discount_amount,
            staffDiscountReason: $booking->staff_discount_reason,
            promo: $this->promoTerms($booking->promo_code, $booking),
            currency: $booking->tenant?->currency ?? '',
        );
    }

    /**
     * How an inclusion/exclusion row moves the price against the package defaults: dropping a
     * default inclusion refunds it, adding a default exclusion (or any custom/extra item) charges
     * it, and anything left as the package intends is already in the base price.
     */
    public static function itemDelta(string $type, ?bool $defaultIncluded, int $lineTotal): int
    {
        $included = $type === 'include';

        if ($included && $defaultIncluded !== true) {
            return $lineTotal;
        }

        if (! $included && $defaultIncluded === true) {
            return -$lineTotal;
        }

        return 0;
    }

    public function daysFor(Booking $booking): int
    {
        if ($booking->duration_days) {
            return $booking->duration_days;
        }

        if ($booking->start_date && $booking->end_date) {
            return (int) $booking->start_date->diffInDays($booking->end_date) + 1;
        }

        return max(1, (int) ($booking->package?->duration_days ?? 1));
    }

    /**
     * The best group discount tier for this many travellers: a tier set on the package beats a
     * global one, and among those the one with the highest minimum pax wins.
     *
     * @param  list<array<string, mixed>>  $tiers
     * @return array{0: ?array<string, mixed>, 1: int}
     */
    public function groupDiscount(array $tiers, int $pax, int $baseAmount): array
    {
        $tier = collect($tiers)
            ->filter(fn (array $tier): bool => $tier['min_pax'] <= $pax && ($tier['max_pax'] === null || $tier['max_pax'] >= $pax))
            ->sortBy([
                fn (array $a, array $b): int => ($a['package_id'] === null) <=> ($b['package_id'] === null),
                fn (array $a, array $b): int => $b['min_pax'] <=> $a['min_pax'],
            ])
            ->first();

        if ($tier === null) {
            return [null, 0];
        }

        $amount = $tier['discount_type'] === DiscountType::Percentage->value
            ? (int) round($baseAmount * $tier['discount_value'] / 100)
            : $tier['discount_value'] * $pax;

        return [$tier, min($amount, $baseAmount)];
    }

    /**
     * Who qualifies for the tier and what it takes off, e.g. "5+ travellers, 10% off".
     *
     * @param  array<string, mixed>  $tier
     */
    private function describeTier(array $tier, string $currency): string
    {
        $range = $tier['max_pax'] ? "{$tier['min_pax']}–{$tier['max_pax']} travellers" : "{$tier['min_pax']}+ travellers";

        $value = $tier['discount_type'] === DiscountType::Percentage->value
            ? "{$tier['discount_value']}% off"
            : Money::format($tier['discount_value'], $currency).' off per person';

        return "{$range}, {$value}";
    }

    private function pricingUnit(PricingUnit|string|null $unit): PricingUnit
    {
        if ($unit instanceof PricingUnit) {
            return $unit;
        }

        return PricingUnit::tryFrom((string) $unit) ?? PricingUnit::PerPerson;
    }
}
