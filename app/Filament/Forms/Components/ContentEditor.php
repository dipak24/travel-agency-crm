<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\RichEditor;

/**
 * The app's rich text editor. Its fixed height and scrolling come from
 * resources/views/filament/rich-editor-styles.blade.php.
 */
class ContentEditor
{
    public static function make(string $name, bool $links = false): RichEditor
    {
        return RichEditor::make($name)
            ->toolbarButtons([
                ['bold', 'italic', 'underline', 'strike', ...($links ? ['link'] : [])],
                ['h2', 'h3'],
                ['bulletList', 'orderedList', 'blockquote'],
                ['undo', 'redo'],
            ])
            ->columnSpanFull();
    }
}
