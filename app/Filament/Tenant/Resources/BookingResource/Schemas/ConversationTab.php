<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;

/**
 * Messages and requests between the customer and the agency.
 */
class ConversationTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            Section::make('Conversation')
                ->description('Everything sent here is kept. New messages appear when the page is reloaded.')
                ->visibleOn('edit')
                ->schema([View::make('filament.bookings.conversation')])
                ->columnSpanFull(),
            TextEntry::make('conversation_after_save')
                ->hiddenLabel()
                ->state('The conversation starts once the booking is saved.')
                ->visibleOn('create'),
        ];
    }
}
