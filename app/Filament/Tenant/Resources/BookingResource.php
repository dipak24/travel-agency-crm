<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\BookingType;
use App\Filament\Forms\Components\FormTabs;
use App\Filament\Tenant\Resources\BookingResource\BookingFormState;
use App\Filament\Tenant\Resources\BookingResource\Pages;
use App\Filament\Tenant\Resources\BookingResource\Schemas\AddonsTab;
use App\Filament\Tenant\Resources\BookingResource\Schemas\BookingInformationTab;
use App\Filament\Tenant\Resources\BookingResource\Schemas\ConversationTab;
use App\Filament\Tenant\Resources\BookingResource\Schemas\DocumentsTab;
use App\Filament\Tenant\Resources\BookingResource\Schemas\IncludesExcludesTab;
use App\Filament\Tenant\Resources\BookingResource\Schemas\PaymentSummaryTab;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\FixedDeparture;
use App\Models\Package;
use App\Models\PromoCode;
use App\Models\Service;
use App\Services\BookingCancellation;
use App\Services\BookingPricing;
use App\Services\BookingSchedule;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class BookingResource extends Resource
{
    protected static ?string $model = Booking::class;

    protected static ?string $navigationLabel = 'Bookings';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-briefcase';

    protected static UnitEnum|string|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 5;

    /**
     * Bookings with a customer message nobody on the staff has read.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()
            ->whereHas('messages', fn (Builder $messages): Builder => $messages->unreadByStaff())
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            FormTabs::make('Booking')
                ->tabs([
                    FormTabs::tab('information', 'Booking Information')->schema(BookingInformationTab::components()),
                    FormTabs::tab('inclusions', 'Includes / Excludes')->schema(IncludesExcludesTab::components()),
                    FormTabs::tab('add-ons', 'Add-ons')->schema(AddonsTab::components()),
                    FormTabs::tab('documents', 'Documents')->schema(DocumentsTab::components()),
                    FormTabs::tab('conversation', 'Conversation')->schema(ConversationTab::components()),
                    FormTabs::tab('payment', 'Payment Summary')->schema(PaymentSummaryTab::components()),
                ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function renderQuote(array $state, ?Booking $record = null): HtmlString
    {
        return BookingFormState::quote($state, $record)->toHtml(BookingFormState::currency());
    }

    /**
     * Published packages, plus the one this booking already has.
     *
     * @return array<string, array<int, string>>
     */
    public static function packageOptions(?Booking $record = null): array
    {
        return Package::query()
            ->where(fn (Builder $query): Builder => $query
                ->published()
                ->when($record?->package_id, fn (Builder $q, int $id): Builder => $q->orWhere('id', $id)))
            ->orderBy('name')
            ->get()
            ->groupBy(fn (Package $package): string => $package->category?->getLabel() ?? 'Other')
            ->map(fn ($packages) => $packages->mapWithKeys(fn (Package $package): array => [$package->id => "{$package->name} ({$package->duration_days} days)"])->all())
            ->all();
    }

    /**
     * Every open, future departure of a published package, grouped by package and labelled with dates, price and seats
     * left. The booking's current departure is always listed so an existing booking still shows it.
     *
     * @return array<string, array<int, string>>
     */
    public static function departureOptions(?Booking $record = null): array
    {
        $currency = BookingFormState::currency();

        return FixedDeparture::query()
            ->with('package')
            ->where(fn (Builder $query): Builder => $query
                ->where(fn (Builder $open): Builder => $open
                    ->where('status', 'open')
                    ->whereDate('start_date', '>', BookingSchedule::today())
                    ->whereHas('package', fn (Builder $package): Builder => $package->published()))
                ->when($record?->fixed_departure_id, fn (Builder $q, int $id): Builder => $q->orWhere('id', $id)))
            ->orderBy('start_date')
            ->get()
            ->groupBy(fn (FixedDeparture $departure): string => $departure->package?->name ?? 'Package')
            ->map(fn ($departures) => $departures->mapWithKeys(fn (FixedDeparture $departure): array => [
                $departure->id => $departure->start_date->format('j M Y').' → '.$departure->end_date->format('j M Y')
                    .' · '.Money::format($departure->perPersonPrice(), $currency).' pp'
                    .' · '.$departure->remainingSlots().' seats left',
            ])->all())
            ->all();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function serviceOptions(mixed $packageId): array
    {
        $services = Service::query()->where('is_active', true)->orderBy('name')->get();
        $linked = filled($packageId)
            ? Package::query()->find($packageId)?->services()->pluck('services.id')->all() ?? []
            : [];

        $options = ['Recommended for this package' => [], 'All services' => []];

        foreach ($services as $service) {
            $group = in_array($service->id, $linked, true) ? 'Recommended for this package' : 'All services';
            $options[$group][$service->id] = $service->name;
        }

        return array_filter($options);
    }

    /**
     * Applies the booking-type rules (see BookingSchedule) and the pricing rules to form data
     * before it is saved: a package's price is never typed, and a promo code must be usable.
     *
     * @param  array<string, mixed>  $data
     * @param  bool  $refreshRates  Staff asked for today's package price.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function prepareFormData(array $data, ?Booking $existing = null, bool $refreshRates = false): array
    {
        $data = app(BookingSchedule::class)->normalize($data, 'data.', $existing);
        $package = filled($data['package_id'] ?? null) ? Package::query()->find($data['package_id']) : null;

        if ($package !== null) {
            $keepsPrice = $existing !== null && ! $refreshRates
                && $existing->package_id === $package->getKey()
                && (int) $existing->fixed_departure_id === (int) ($data['fixed_departure_id'] ?? 0);

            $data['per_person_price'] = $keepsPrice
                ? $existing->per_person_price
                : app(BookingPricing::class)->defaultPerPersonPrice($package, FixedDeparture::query()->find($data['fixed_departure_id'] ?? null));
        }

        $data['staff_discount_amount'] ??= 0;
        $data['surcharge_amount'] ??= 0;

        if ($data['staff_discount_amount'] > (int) ($data['per_person_price'] ?? 0) * (int) $data['pax_count']) {
            throw ValidationException::withMessages(['data.staff_discount_amount' => 'The discount cannot be more than the subtotal.']);
        }

        return [...$data, ...static::promoData($data['promo_code'] ?? null, $package?->getKey(), $existing)];
    }

    /**
     * @return array{promo_code: ?string, promo_discount_type: ?string, promo_discount_value: int}
     *
     * @throws ValidationException when a newly entered code can't be used for this booking.
     */
    private static function promoData(?string $code, ?int $packageId, ?Booking $existing): array
    {
        $code = Str::upper(trim((string) $code));

        if ($code !== '' && $code !== $existing?->promo_code) {
            $promo = PromoCode::query()->where('code', $code)->first();
            $reason = $promo === null ? 'That promo code is not valid.' : $promo->rejectionReason($packageId);

            if ($reason !== null) {
                throw ValidationException::withMessages(['data.promo_code' => $reason]);
            }
        }

        $terms = app(BookingPricing::class)->promoTerms($code, $existing);

        return [
            'promo_code' => $terms['code'] ?? null,
            'promo_discount_type' => $terms['type'] ?? null,
            'promo_discount_value' => $terms['value'] ?? 0,
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('booking_number')->label('Booking ID')->searchable()->sortable()->copyable(),
            TextColumn::make('trip_name')->searchable()->sortable()->weight('bold')
                ->description(fn (Booking $record): ?string => $record->booking_type?->getLabel()),
            TextColumn::make('customer.full_name')->label('Customer')
                ->description(fn (Booking $record): string => collect([$record->customer?->email, $record->customer?->formattedPhone('mobile')])->filter()->implode(' · '))
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas(
                    'customer',
                    fn (Builder $customer): Builder => $customer->where(fn (Builder $match): Builder => $match
                        ->whereLike('full_name', "%{$search}%")
                        ->orWhereLike('email', "%{$search}%")
                        ->orWhere(fn (Builder $phone) => $phone->wherePhoneLike('mobile', $search))),
                )),
            TextColumn::make('booking_type')->label('Type')->badge()->toggleable(),
            TextColumn::make('start_date')->label('Trip start')->date('M j, Y')->sortable()->placeholder('—')
                ->state(fn (Booking $record): mixed => $record->start_date ?? $record->fixedDeparture?->start_date),
            TextColumn::make('end_date')->label('Trip end')->date('M j, Y')->sortable()->placeholder('—')
                ->state(fn (Booking $record): mixed => $record->end_date ?? $record->fixedDeparture?->end_date),
            TextColumn::make('pax_count')->label('Pax'),
            TextColumn::make('total_amount')->label('Total')->currencyAmount(fn (): string => auth('tenant')->user()->tenant->currency ?? 'USD'),
            TextColumn::make('status')->badge()->sortable(),
            TextColumn::make('unread_messages_count')
                ->label('Messages')
                ->formatStateUsing(fn (int $state): string => "{$state} unread")
                ->state(fn (Booking $record): ?int => $record->unread_messages_count ?: null)
                ->badge()
                ->color('danger')
                ->icon('heroicon-m-chat-bubble-left-ellipsis'),
        ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['customer', 'fixedDeparture'])
                ->withCount(['messages as unread_messages_count' => fn (Builder $messages): Builder => $messages->unreadByStaff()]))
            ->defaultSort('created_at', 'desc')
            ->searchPlaceholder('Search Booking ID, trip, customer name, email or phone')
            ->filters([
                Filter::make('unread_messages')
                    ->label('Unread messages')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereHas('messages', fn (Builder $messages): Builder => $messages->unreadByStaff())),
                SelectFilter::make('booking_type')
                    ->label('Booking type')
                    ->options(BookingType::class),
                SelectFilter::make('fixed_departure_id')
                    ->label('Departure')
                    ->options(fn (): array => FixedDeparture::query()->with('package')->orderBy('start_date')->get()
                        ->mapWithKeys(fn (FixedDeparture $departure): array => [
                            $departure->id => ($departure->package?->name ?? 'Departure').' — '.$departure->start_date->format('j M Y'),
                        ])->all())
                    ->searchable(),
                SelectFilter::make('trip_name')
                    ->label('Trip name')
                    ->options(fn (): array => Booking::query()->orderBy('trip_name')->distinct()->pluck('trip_name', 'trip_name')->all())
                    ->searchable(),
                Filter::make('trip_date')
                    ->label('Trip date')
                    ->schema([
                        DatePicker::make('from')->label('Trip starts from'),
                        DatePicker::make('until')->label('Trip starts until'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $from): Builder => static::whereTripStart($q, '>=', $from))
                        ->when($data['until'] ?? null, fn (Builder $q, string $until): Builder => static::whereTripStart($q, '<=', $until)))
                    ->indicateUsing(fn (array $data): array => array_values(array_filter([
                        filled($data['from'] ?? null) ? 'Trip starts from '.Carbon::parse($data['from'])->toFormattedDateString() : null,
                        filled($data['until'] ?? null) ? 'Trip starts until '.Carbon::parse($data['until'])->toFormattedDateString() : null,
                    ]))),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    Action::make('cancelBooking')
                        ->label('Cancel booking')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalDescription('This releases any fixed-departure slot the booking was holding. It does not automatically cancel or refund existing invoices/payments.')
                        ->visible(fn (Booking $record): bool => app(BookingCancellation::class)->canCancel($record)
                            && (bool) auth('tenant')->user()?->can('update', $record))
                        ->action(fn (Booking $record) => app(BookingCancellation::class)->cancel($record)),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ]);
    }

    /**
     * A booking's trip start is its own start_date, or its fixed departure's when it has none.
     *
     * @param  Builder<Booking>  $query
     * @param  '>='|'<='  $operator
     * @return Builder<Booking>
     */
    private static function whereTripStart(Builder $query, string $operator, string $date): Builder
    {
        return $query->where(fn (Builder $trip): Builder => $trip
            ->whereDate('start_date', $operator, $date)
            ->orWhere(fn (Builder $viaDeparture): Builder => $viaDeparture
                ->whereNull('start_date')
                ->whereHas('fixedDeparture', fn (Builder $departure): Builder => $departure->whereDate('start_date', $operator, $date))));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookings::route('/'),
            'create' => Pages\CreateBooking::route('/create'),
            'edit' => Pages\EditBooking::route('/{record}/edit'),
        ];
    }
}
