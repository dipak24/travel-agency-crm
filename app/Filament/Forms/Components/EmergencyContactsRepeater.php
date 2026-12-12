<?php

namespace App\Filament\Forms\Components;

use App\Models\Country;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

/**
 * A customer's emergency contacts, shared by the staff customer form and the portal profile.
 */
class EmergencyContactsRepeater
{
    public static function make(): Repeater
    {
        return Repeater::make('emergencyContacts')
            ->relationship()
            ->hiddenLabel()
            ->schema([
                TextInput::make('full_name')->label('Full name')->required()->maxLength(255),
                TextInput::make('relationship')->maxLength(255),
                PhoneInput::make('mobile', 'Mobile number', required: true,
                    defaultDialCode: fn (Get $get): ?string => Country::dialCodeFor($get('../../country_of_residence_id') ?? $get('../../nationality_id'))),
                Toggle::make('is_primary')
                    ->label('Primary contact')
                    ->info('Called first in an emergency.')
                    ->inline(false)
                    ->live()
                    ->afterStateUpdated(function (Toggle $component, bool $state, Get $get, Set $set): void {
                        if (! $state) {
                            return;
                        }

                        $currentKey = Str::of($component->getStatePath())->beforeLast('.')->afterLast('.')->toString();

                        foreach (array_keys($get('../../emergencyContacts') ?? []) as $key) {
                            if ((string) $key !== $currentKey) {
                                $set("../../emergencyContacts.{$key}.is_primary", false);
                            }
                        }
                    }),
            ])
            ->columns(2)
            ->defaultItems(0)
            ->addActionLabel('Add emergency contact');
    }
}
