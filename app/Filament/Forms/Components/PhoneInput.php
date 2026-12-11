<?php

namespace App\Filament\Forms\Components;

use App\Models\Country;
use App\Rules\ValidPhoneNumber;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;

/**
 * Dial code picker plus national number, bound to `{prefix}_dial_code` and `{prefix}_number` —
 * use it for every phone number so all panels share one format and one set of rules.
 */
class PhoneInput
{
    /**
     * @param  Closure|null  $defaultDialCode  evaluated like any field default (may inject Get)
     * @param  Closure|null  $uniqueRule  returns the uniqueness rule (see App\Rules\UniquePhoneNumber)
     */
    public static function make(
        string $prefix,
        string $label,
        bool $required = false,
        ?Closure $defaultDialCode = null,
        ?Closure $uniqueRule = null,
    ): FusedGroup {
        $dialCode = Select::make("{$prefix}_dial_code")
            ->hiddenLabel()
            ->placeholder('Dial code')
            ->options(fn (): array => Country::dialCodeOptions())
            ->searchable()
            ->required($required)
            ->requiredWith("{$prefix}_number")
            ->validationAttribute("{$label} dial code")
            ->default($defaultDialCode);

        $number = TextInput::make("{$prefix}_number")
            ->hiddenLabel()
            ->placeholder('Number without dial code')
            ->tel()
            ->required($required)
            ->maxLength(30)
            ->validationAttribute($label)
            ->rule(new ValidPhoneNumber)
            ->columnSpan(2);

        if ($uniqueRule !== null) {
            $number->rule($uniqueRule);
        }

        return FusedGroup::make([$dialCode, $number])
            ->label($label)
            ->markAsRequired($required)
            ->columns(3);
    }

    /**
     * Makes a country field preselect the dial code of the phone fields on the same form.
     *
     * @param  Closure(Get): list<string>  $prefixes  state paths without the `_dial_code` suffix
     */
    public static function preselectedBy(Select $countrySelect, Closure $prefixes): Select
    {
        return $countrySelect
            ->live()
            ->afterStateUpdated(function (mixed $state, mixed $old, Get $get, Set $set, ?Model $record) use ($prefixes): void {
                self::preselectDialCode($prefixes($get), $state, $old, $get, $set, $record === null);
            });
    }

    /**
     * A field with a number keeps its code, unless the record is new and the code is still the one
     * the previous country preselected.
     *
     * @param  list<string>  $prefixes
     */
    private static function preselectDialCode(
        array $prefixes,
        int|string|null $countryId,
        int|string|null $previousCountryId,
        Get $get,
        Set $set,
        bool $isNewRecord,
    ): void {
        $dialCode = Country::dialCodeFor($countryId);

        if ($dialCode === null) {
            return;
        }

        $previousDialCode = Country::dialCodeFor($previousCountryId);

        foreach ($prefixes as $prefix) {
            $current = $get("{$prefix}_dial_code");

            if (blank($current) || blank($get("{$prefix}_number")) || ($isNewRecord && $current === $previousDialCode)) {
                $set("{$prefix}_dial_code", $dialCode);
            }
        }
    }
}
