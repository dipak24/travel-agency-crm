<?php

namespace App\Filament\Tenant\Resources\BookingResource\Schemas;

use App\Enums\BookingStatus;
use App\Enums\BookingType;
use App\Filament\Forms\Components\ContentEditor;
use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Forms\Components\WholeNumberInput;
use App\Filament\Tenant\Resources\BookingResource;
use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Filament\Tenant\Resources\BookingTravelerResource;
use App\Filament\Tenant\Resources\CustomerResource;
use App\Models\Booking;
use App\Models\BookingIncludeExclude;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Package;
use App\Services\BookingPricing;
use App\Services\BookingSchedule;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * The trip, the itinerary and who is travelling.
 */
class BookingInformationTab
{
    /**
     * @return array<int, Component>
     */
    public static function components(): array
    {
        return [
            static::tripSection(),
            Section::make('Itinerary')
                ->description('Copied from the package when you pick one. Change it freely for this booking — the package itself is not affected.')
                ->schema([
                    ContentEditor::make('booked_itinerary')
                        ->limit(20000)
                        ->label(''),
                ])
                ->collapsible()
                ->columnSpanFull(),
            static::travellersSection(),
        ];
    }

    /**
     * Booking type, customer, package/departure, dates and pax. Picking a package fills the trip
     * name, duration, price, itinerary, inclusion/exclusion lists and document requirements;
     * picking a departure fills its dates and price.
     */
    private static function tripSection(): Section
    {
        $isFixedGroup = fn (Get $get): bool => BookingFormState::bookingType($get('booking_type')) === BookingType::FixedGroup;

        return Section::make('Trip')
            ->schema([
                TextEntry::make('booking_number')
                    ->label('Booking ID')
                    ->state(fn (?Booking $record): ?string => $record?->booking_number)
                    ->copyable()
                    ->visible(fn (?Booking $record): bool => $record !== null)
                    ->columnSpanFull(),
                ToggleButtons::make('booking_type')
                    ->label('Booking type')
                    ->options(BookingType::class)
                    ->default(BookingType::Individual->value)
                    ->inline()
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        if (BookingFormState::bookingType($get('booking_type')) !== BookingType::FixedGroup) {
                            $set('fixed_departure_id', null);
                        }
                    })
                    ->columnSpanFull(),
                Select::make('customer_id')
                    ->relationship('customer', 'full_name')
                    ->searchable()
                    ->preload()
                    ->required()
                    ->createOptionForm(CustomerResource::quickCreateSchema())
                    ->createOptionAction(fn (Action $action) => $action
                        ->visible(fn (): bool => (bool) auth('tenant')->user()?->can('create', Customer::class))
                        ->modalHeading('Add guest customer')),
                Select::make('fixed_departure_id')
                    ->label('Fixed departure')
                    ->options(fn (?Booking $record): array => BookingResource::departureOptions($record))
                    ->searchable()
                    ->visible($isFixedGroup)
                    ->required($isFixedGroup)
                    ->info('The departure sets the package, price, days and dates.')
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, $state) => static::fillFromDeparture($get, $set, $state)),
                TextEntry::make('departure_package')
                    ->label('Package')
                    ->state(fn (Get $get): ?string => filled($get('package_id')) ? Package::query()->whereKey($get('package_id'))->value('name') : null)
                    ->placeholder('Choose a departure')
                    ->visible($isFixedGroup),
                Select::make('package_id')
                    ->label('Package')
                    ->options(fn (?Booking $record): array => BookingResource::packageOptions($record))
                    ->searchable()
                    ->hidden($isFixedGroup)
                    ->info('Optional. Choosing a package fills the details below and replaces the inclusion/exclusion lists. If the trip isn\'t in your packages, leave this empty and type its name below.')
                    ->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, $state) => static::fillFromPackage($get, $set, $state)),
                TextInput::make('trip_name')->required()->maxLength(255),
                DatePicker::make('start_date')
                    ->label('Trip start date')
                    ->required(fn (Get $get): bool => ! $isFixedGroup($get))
                    ->minDate(fn (?Booking $record): string => static::earliestDate($record?->start_date, BookingSchedule::tomorrow()))
                    ->validationMessages(['after_or_equal' => 'The trip must start in the future.'])
                    ->disabled($isFixedGroup)
                    ->dehydrated()
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set) => static::fillEndDate($get, $set)),
                WholeNumberInput::make('duration_days')
                    ->label('Days')
                    ->maxValue(365)
                    ->required()
                    ->disabled($isFixedGroup)
                    ->dehydrated()
                    ->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set) => static::fillEndDate($get, $set)),
                DatePicker::make('end_date')
                    ->label('Trip end date')
                    ->info('Start date + days.')
                    ->disabled()
                    ->dehydrated(),
                DatePicker::make('arrival_date')
                    ->label('Arrival date')
                    ->info('Optional. Must be before the trip start date.')
                    ->minDate(fn (?Booking $record): string => static::earliestDate($record?->arrival_date, BookingSchedule::today()))
                    ->maxDate(fn (Get $get): ?string => filled($get('start_date')) ? CarbonImmutable::parse($get('start_date'))->subDay()->toDateString() : null)
                    ->validationMessages([
                        'after_or_equal' => 'The arrival date cannot be in the past.',
                        'before_or_equal' => 'The arrival date must be before the trip start date.',
                    ]),
                WholeNumberInput::make('pax_count')
                    ->label('Travellers (pax)')
                    ->maxValue(BookingSchedule::MAX_PAX)->required()->default(1)
                    ->helperText(fn (Get $get): ?string => static::seatsHint($get('fixed_departure_id')))
                    ->live(onBlur: true),
                MoneyInput::make('per_person_price')
                    ->label('Price per person')
                    ->minValue(0)
                    ->default(0)
                    ->info(fn (Get $get): string => match (true) {
                        $isFixedGroup($get) => 'Set by the departure. Use a discount or surcharge for a special rate.',
                        filled($get('package_id')) => 'Set by the package. Use a discount or surcharge for a special rate.',
                        default => 'Type the rate agreed for this trip.',
                    })
                    ->readOnly(fn (Get $get): bool => $isFixedGroup($get) || filled($get('package_id')))
                    ->live(onBlur: true),
                Select::make('status')->options(BookingStatus::class)->default(BookingStatus::Pending->value)->required(),
                Textarea::make('description')->limit(2000)->rows(3)->columnSpanFull(),
            ])
            ->columns(3)
            ->columnSpanFull();
    }

    private static function travellersSection(): Section
    {
        return Section::make('Travellers')
            ->description('The people travelling, up to the pax count above.')
            // A lone traveller is the customer, added to the booking automatically.
            ->visible(fn (Get $get): bool => (int) $get('pax_count') > 1 || count($get('travelers') ?? []) > 1)
            ->schema([
                Repeater::make('travelers')
                    ->relationship('travelers')
                    ->hiddenLabel()
                    ->schema(BookingTravelerResource::detailsSchema())
                    ->columns(2)
                    ->itemLabel(fn (array $state): string => filled($state['name'] ?? null) ? $state['name'] : 'New traveller')
                    ->collapsible()
                    ->collapsed()
                    ->addActionLabel('Add traveller')
                    ->reorderable(false)
                    ->defaultItems(0)
                    ->maxItems(fn (Get $get): int => max(1, (int) $get('pax_count')))
                    ->validationMessages(['max' => 'There are more travellers here than the pax count.'])
                    ->columnSpanFull(),
            ])
            ->collapsible()
            ->columnSpanFull();
    }

    /**
     * The earlier of a saved date and the earliest one allowed for a new value, so a booking
     * already under way can still be saved (BookingSchedule rejects a newly chosen past date).
     */
    private static function earliestDate(?\DateTimeInterface $saved, string $earliest): string
    {
        return $saved === null ? $earliest : min($saved->format('Y-m-d'), $earliest);
    }

    private static function fillFromPackage(Get $get, Set $set, mixed $packageId): void
    {
        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        $set('fixed_departure_id', null);

        if ($package !== null) {
            static::applyPackage($get, $set, $package);

            return;
        }

        // The lists were copied from the package just removed; name, days and price stay editable.
        $set(BookingFormState::INCLUSIONS, []);
        $set(BookingFormState::EXCLUSIONS, []);
    }

    /**
     * Copies a package's details into the form: name, days, price, itinerary and its
     * inclusion/exclusion lists.
     */
    private static function applyPackage(Get $get, Set $set, Package $package): void
    {
        $set('trip_name', $package->name);
        $set('duration_days', $package->duration_days);
        $set('per_person_price', Money::toDecimal(app(BookingPricing::class)->defaultPerPersonPrice($package)));
        $set('booked_itinerary', $package->itineraryHtml());

        $rows = BookingFormState::rowsToState(BookingIncludeExclude::rowsFromPackage($package));
        $set(BookingFormState::INCLUSIONS, $rows[BookingFormState::INCLUSIONS]);
        $set(BookingFormState::EXCLUSIONS, $rows[BookingFormState::EXCLUSIONS]);

        static::fillEndDate($get, $set);
    }

    private static function fillFromDeparture(Get $get, Set $set, mixed $departureId): void
    {
        $departure = filled($departureId) ? FixedDeparture::query()->with('package')->find($departureId) : null;

        if ($departure === null || $departure->package === null) {
            return;
        }

        $set('package_id', $departure->package_id);
        static::applyPackage($get, $set, $departure->package);

        $set('start_date', $departure->start_date->toDateString());
        $set('end_date', $departure->end_date->toDateString());
        $set('duration_days', (int) $departure->start_date->diffInDays($departure->end_date) + 1);
        $set('per_person_price', Money::toDecimal(app(BookingPricing::class)->defaultPerPersonPrice($departure->package, $departure)));
    }

    public static function fillEndDate(Get $get, Set $set): void
    {
        $start = $get('start_date');
        $days = (int) $get('duration_days');

        if (filled($start) && $days > 0) {
            $set('end_date', CarbonImmutable::parse($start)->addDays($days - 1)->toDateString());
        }
    }

    private static function seatsHint(mixed $departureId): ?string
    {
        $departure = filled($departureId) ? FixedDeparture::query()->find($departureId) : null;

        return $departure ? "{$departure->remainingSlots()} seats left on this departure (including overbooking buffer)." : null;
    }
}
