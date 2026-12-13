<?php

namespace App\Services;

use App\Enums\PricingUnit;
use App\Support\Money;

/**
 * What a package costs the agency for one traveller: the sum of its ticked "included in the price"
 * items. Excluded items, add-on services and group discounts are never part of it. Shared items
 * (per trip, per day) are borne in full by that one traveller.
 */
class PackageCosting
{
    private const TRAVELLERS = 1;

    /**
     * @param  array<array-key, array<string, mixed>>  $rows  The package form's inclusion rows (money in dollars).
     * @return array{lines: list<array{title: string, unit_price: int, pricing_unit: PricingUnit, quantity: int, total: int}>, total: int}
     */
    public function calculate(array $rows, int $days): array
    {
        $lines = [];

        foreach ($rows as $row) {
            if (! filter_var($row['selected'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($row['placement'] ?? 'include') !== 'include') {
                continue;
            }

            $unit = PricingUnit::tryFrom((string) ($row['pricing_unit'] ?? '')) ?? PricingUnit::PerPerson;
            $unitPrice = max(0, Money::toCents($row['unit_price'] ?? 0) ?? 0);
            $quantity = $unit->units(self::TRAVELLERS, $days);

            $lines[] = [
                'title' => (string) ($row['title'] ?? ''),
                'unit_price' => $unitPrice,
                'pricing_unit' => $unit,
                'quantity' => $quantity,
                'total' => $unitPrice * $quantity,
            ];
        }

        return ['lines' => $lines, 'total' => array_sum(array_column($lines, 'total'))];
    }
}
