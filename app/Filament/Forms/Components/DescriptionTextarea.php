<?php

namespace App\Filament\Forms\Components;

use App\Rules\MaxWords;
use Filament\Forms\Components\Textarea;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * A description field limited to 500 words, with a word counter that updates in the browser.
 */
class DescriptionTextarea
{
    public const MAX_WORDS = 500;

    public static function make(string $name = 'description'): Textarea
    {
        return Textarea::make($name)
            ->rows(4)
            ->rule(new MaxWords(self::MAX_WORDS))
            ->hint(fn (Textarea $component): HtmlString => new HtmlString(sprintf(
                '<span x-data x-text="($wire.$get(%s) ?? \'\').split(/\s+/).filter(Boolean).length + \' / %d words\'"></span>',
                e((string) Js::from($component->getStatePath())),
                self::MAX_WORDS,
            )))
            ->columnSpanFull();
    }
}
