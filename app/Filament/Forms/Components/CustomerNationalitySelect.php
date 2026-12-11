<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;

/**
 * A customer's nationality, which preselects the dial code of every phone number on the same form.
 */
class CustomerNationalitySelect
{
    public static function make(): Select
    {
        return PhoneInput::preselectedBy(
            CountrySelect::make('nationality_id', nationality: true)->label('Nationality'),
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
