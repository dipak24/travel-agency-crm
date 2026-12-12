<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * A customer's nationality and country of residence, which preselect the dial code of every phone
 * number on the same form.
 */
class CustomerNationalitySelect
{
    public static function make(): Select
    {
        return self::preselecting(CountrySelect::make('nationality_id', nationality: true)->label('Nationality'));
    }

    public static function residence(): Select
    {
        return self::preselecting(CountrySelect::make('country_of_residence_id')->label('Country of residence'));
    }

    private static function preselecting(Select $countrySelect): Select
    {
        return PhoneInput::preselectedBy(
            $countrySelect,
            fn (Get $get): array => [
                'mobile',
                'whatsapp',
                ...array_map(
                    fn (int|string $key): string => "emergencyContacts.{$key}.mobile",
                    array_keys($get('emergencyContacts') ?? []),
                ),
            ],
        );
    }
}
