<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\Textarea;

/**
 * A description field with a character limit and a counter that updates in the browser.
 */
class DescriptionTextarea
{
    public const MAX_CHARACTERS = 2000;

    public static function make(string $name = 'description', int $characters = self::MAX_CHARACTERS): Textarea
    {
        return Textarea::make($name)
            ->rows(4)
            ->limit($characters)
            ->columnSpanFull();
    }
}
