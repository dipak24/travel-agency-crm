<?php

namespace App\Filament;

use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;

/**
 * Help text and character counters, registered once for every panel: ->info() on an input field,
 * and ->limit() on a textarea or rich editor. Sections and read-only entries use Filament's own
 * ->description() and ->helperText().
 */
class FieldInfo
{
    /**
     * Help longer than this many words goes in a tooltip.
     */
    public const MAX_VISIBLE_WORDS = 10;

    public static function isLong(?string $text): bool
    {
        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/\s+/', (string) $text))) > self::MAX_VISIBLE_WORDS;
    }

    public static function register(): void
    {
        // Long help sits behind an ⓘ beside the label; short help stays under the field.
        Field::macro('info', function (string|Closure $text): static {
            /** @var Field $this */
            $isLong = fn (?string $help): bool => FieldInfo::isLong($help);

            return $this
                ->hintIcon(
                    fn (Field $component): ?Heroicon => $isLong($component->evaluate($text)) ? Heroicon::OutlinedInformationCircle : null,
                    tooltip: fn (Field $component): ?string => $isLong($help = $component->evaluate($text)) ? $help : null,
                )
                ->helperText(fn (Field $component): ?string => $isLong($help = $component->evaluate($text)) ? null : $help);
        });

        // The editor's text isn't in the form state as plain text, so it is counted on screen.
        RichEditor::macro('limit', function (int $characters): static {
            /** @var RichEditor $this */
            return $this->maxLength($characters)->hint(new HtmlString(sprintf(
                '<span x-data="{ length: 0 }" x-init="const field = $el.closest(\'.fi-fo-field\'); const count = () => length = (field.querySelector(\'.ProseMirror\')?.textContent ?? \'\').length; new MutationObserver(count).observe(field, { subtree: true, childList: true, characterData: true }); count()" x-text="length + \' / %d\'"></span>',
                $characters,
            )));
        });

        Textarea::macro('limit', function (int $characters): static {
            /** @var Textarea $this */
            return $this->maxLength($characters)->hint(fn (Textarea $component): HtmlString => new HtmlString(sprintf(
                '<span x-data x-text="($wire.$get(%s) ?? \'\').length + \' / %d\'"></span>',
                e((string) Js::from($component->getStatePath())),
                $characters,
            )));
        });
    }
}
