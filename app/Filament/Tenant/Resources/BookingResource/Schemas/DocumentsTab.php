<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use App\Enums\DocumentType;
use App\Models\Booking;
use App\Models\BookingDocument;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;

/**
 * Which travel documents the trip needs, and the files on the booking.
 */
class DocumentsTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            static::documentRequirementsSection(),
            Section::make('Traveller documents')
                ->description('One checklist per traveller, as last saved. '.BookingDocument::UPLOAD_RULES_HINT)
                ->visibleOn('edit')
                ->schema([View::make('filament.bookings.documents')])
                ->columnSpanFull(),
            TextEntry::make('documents_after_save')
                ->hiddenLabel()
                ->state('Documents can be uploaded once the booking is saved.')
                ->visibleOn('create'),
        ];
    }

    private static function documentRequirementsSection(): Section
    {
        return Section::make('Travel document requirements')
            ->description('Customers are asked to upload only the required documents. "Other documents" is always optional — customers can add up to '.BookingDocument::MAX_OTHER_FILES.' extra files.')
            ->schema(collect(DocumentType::requirable())
                ->map(fn (DocumentType $type): Toggle => Toggle::make("document_requirements.{$type->value}")
                    ->label($type->getLabel())
                    ->onIcon('heroicon-m-check')
                    ->helperText(fn ($state): string => $state ? 'Required' : 'Optional')
                    ->live()
                    ->default(DocumentType::defaultRequirements()[$type->value])
                    ->afterStateHydrated(function (Toggle $component, ?Booking $record) use ($type): void {
                        if ($record !== null) {
                            $component->state($record->documentRequirements()[$type->value] ?? false);
                        }
                    }))
                ->all())
            ->columns(5)
            ->collapsible()
            ->columnSpanFull();
    }
}
