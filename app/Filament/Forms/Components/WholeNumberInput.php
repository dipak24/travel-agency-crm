<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\TextInput;

/**
 * A count such as a number of days: 1 or more, with no sign or decimals. The browser refuses the
 * characters as they are typed or pasted; the server validates the same rule.
 */
class WholeNumberInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->numeric()
            ->integer()
            ->minValue(1)
            ->step(1)
            ->extraInputAttributes([
                'x-on:keydown' => "['-', '+', '.', ',', 'e', 'E'].includes(\$event.key) && \$event.preventDefault()",
                'x-on:paste' => "/^\\d+$/.test(\$event.clipboardData.getData('text').trim()) || \$event.preventDefault()",
            ]);
    }
}
