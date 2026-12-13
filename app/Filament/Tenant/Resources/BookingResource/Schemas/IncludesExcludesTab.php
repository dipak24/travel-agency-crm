<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use App\Enums\PricingUnit;
use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Models\Booking;
use App\Models\IncludeExclude;
use App\Support\Money;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * What the trip price covers for this booking and what it doesn't.
 */
class IncludesExcludesTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            static::lineItemsSection(BookingFormState::INCLUSIONS),
            static::lineItemsSection(BookingFormState::EXCLUSIONS),
        ];
    }

    /**
     * "Inclusions" lists what the package covers — untick an item to take it out (and refund it).
     * "Exclusions" lists what it doesn't — tick an item to add it to this trip (and charge it).
     * Both accept custom items for this booking only.
     */
    /**
     * A row copied from the package (it has the package's included/excluded default), as opposed
     * to a catalog item or custom line CST added to this booking only.
     */
    private static function isPackageRow(Get $get): bool
    {
        return ! in_array($get('default_included'), [null, ''], true);
    }

    /**
     * The booking's inclusions or exclusions as a table, like the package form: rows copied from the
     * package, plus any catalog item or custom line CST adds for this booking. A catalog row keeps
     * the catalog's title and unit; its price can change for this booking. A custom row is typed in.
     */
    private static function lineItemsSection(string $statePath): Section
    {
        $isInclusions = $statePath === BookingFormState::INCLUSIONS;

        return Section::make($isInclusions ? 'Inclusions' : 'Exclusions')
            ->description(($isInclusions
                ? 'Covered by the package price. Untick an item this customer doesn\'t need — the price drops by its cost.'
                : 'Not covered by the package price. Tick an item to add it to this trip — the price goes up by its cost.')
                .' Pick more items from the Include / Exclude catalog, or leave "Custom item" to type your own line for this booking.')
            ->schema([
                Repeater::make($statePath)
                    ->hiddenLabel()
                    ->table([
                        TableColumn::make('Catalog item')->width('220px'),
                        TableColumn::make('Item')->markAsRequired(),
                        TableColumn::make($isInclusions ? 'Included' : 'Add to trip')->width('100px'),
                        TableColumn::make('Unit price')->width('160px'),
                        TableColumn::make('Per')->width('190px'),
                        TableColumn::make('Price effect')->width('150px'),
                    ])
                    ->schema([
                        Hidden::make('default_included'),
                        Hidden::make('description'),
                        Select::make('include_exclude_id')
                            ->hiddenLabel()
                            ->options(fn (): array => IncludeExclude::query()->orderBy('sort_order')->pluck('title', 'id')->all())
                            ->searchable()
                            ->placeholder('Custom item')
                            ->disabled(fn (Get $get): bool => static::isPackageRow($get))
                            ->live()
                            ->afterStateUpdated(function (Set $set, $state): void {
                                $item = filled($state) ? IncludeExclude::query()->find($state) : null;

                                if ($item !== null) {
                                    $set('title', $item->title);
                                    $set('description', $item->description);
                                    $set('unit_price', Money::toDecimal($item->unit_price));
                                    $set('pricing_unit', $item->pricing_unit?->value);
                                }
                            }),
                        TextInput::make('title')
                            ->hiddenLabel()
                            ->placeholder('Describe the item')
                            ->required()
                            ->maxLength(255)
                            ->readOnly(fn (Get $get): bool => filled($get('include_exclude_id'))),
                        Toggle::make('selected')
                            ->hiddenLabel()
                            ->default($isInclusions)
                            ->live(),
                        TextInput::make('unit_price')
                            ->hiddenLabel()
                            ->numeric()->step(0.01)->minValue(0)->default(0)
                            ->prefix(fn (): string => BookingFormState::currency())
                            ->live(onBlur: true),
                        Select::make('pricing_unit')
                            ->hiddenLabel()
                            ->options(PricingUnit::class)
                            ->default(PricingUnit::PerPerson->value)
                            ->selectablePlaceholder(false)
                            ->disabled(fn (Get $get): bool => filled($get('include_exclude_id')))
                            ->live(),
                        TextEntry::make('price_effect')
                            ->hiddenLabel()
                            ->state(function (Get $get): string {
                                $delta = BookingFormState::rowDelta([
                                    'selected' => $get('selected'),
                                    'default_included' => $get('default_included'),
                                    'unit_price' => $get('unit_price'),
                                    'pricing_unit' => $get('pricing_unit'),
                                ], (int) $get('../../pax_count'), (int) $get('../../duration_days'));

                                return match (true) {
                                    $delta > 0 => '+ '.Money::format($delta, BookingFormState::currency()),
                                    $delta < 0 => '− '.Money::format(-$delta, BookingFormState::currency()),
                                    default => 'In package price',
                                };
                            })
                            ->color(fn (string $state): string => str_starts_with($state, '+') ? 'warning' : (str_starts_with($state, '−') ? 'success' : 'gray'))
                            ->badge(),
                    ])
                    ->addActionLabel($isInclusions ? 'Add inclusion' : 'Add exclusion')
                    ->afterStateHydrated(function (Repeater $component, ?Booking $record) use ($statePath): void {
                        $component->state(BookingFormState::stateForBooking($record)[$statePath]);
                    })
                    ->dehydrated(false)
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->columnSpanFull(),
            ])
            ->collapsible()
            ->columnSpanFull();
    }
}
