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
            // No image uploads: text only, so there are no attached files to track.
            ->fileAttachments(false)
            ->toolbarButtons([
                ['bold', 'italic', 'underline', 'strike', ...($links ? ['link'] : [])],
                ['h2', 'h3'],
                ['bulletList', 'orderedList', 'blockquote'],
                ['undo', 'redo'],
            ])
            ->columnSpanFull();
    }
}
