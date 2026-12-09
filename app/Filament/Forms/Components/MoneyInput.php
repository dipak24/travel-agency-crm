<?php

namespace App\Filament\Forms\Components;

use App\Support\DisplayCurrency;
use App\Support\Money;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

/**
 * A plain TextInput pre-wired to show/accept a normal decimal amount (e.g. "100.00") while the
 * underlying model attribute stores an integer in minor units (cents), as every money column in
 * this app does — converts on the way in (afterStateHydrated) and out (dehydrateStateUsing) via
 * App\Support\Money, so the cents/dollars conversion isn't reinvented per field. The currency code
 * is shown as the prefix. Fully chainable like a normal TextInput::make() — add ->label(),
 * ->required(), ->live(), etc. as usual, or ->prefix() to force a particular currency.
 *
 * Not suitable for a field whose "money-ness" is conditional on a sibling field (e.g. a discount
 * that's either a flat amount or a percentage, like PromoCode/GroupDiscountTier's discount_value)
 * — build that field's own afterStateHydrated/dehydrateStateUsing directly against
 * Money::toDecimal()/toCents(), gated on the sibling field's value, instead.
 */
class MoneyInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->numeric()
            ->step(0.01)
            ->prefix(fn (Get $get, ?Model $record, mixed $livewire): string => static::currency($get, $record, $livewire))
            ->afterStateHydrated(function (TextInput $component, $state): void {
                $component->state(Money::toDecimal($state));
            })
            ->dehydrateStateUsing(fn ($state) => Money::toCents($state));
    }

    /**
     * The form's own currency field (beside the amount, or above its repeater), else the record's
     * currency, else that of the record a relation manager belongs to, else the tenant's.
     */
    private static function currency(Get $get, ?Model $record, mixed $livewire): string
    {
        $owner = $livewire instanceof RelationManager ? $livewire->getOwnerRecord() : null;

        return $get('currency')
            ?: $get('../../currency')
            ?: ($record?->getAttributes()['currency'] ?? null)
            ?: ($owner?->getAttributes()['currency'] ?? null)
            ?: DisplayCurrency::current();
    }
}
