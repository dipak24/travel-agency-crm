<?php

namespace App\Filament\Tenant\Resources;

use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Tenant\Resources\BookingTravelerResource\Pages;
use App\Models\Booking;
use App\Models\BookingDocument;
use App\Models\BookingTraveler;
use App\Support\StatusColor;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class BookingTravelerResource extends Resource
{
    protected static ?string $model = BookingTraveler::class;

    protected static ?string $navigationLabel = 'Travelers';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-users';

    protected static UnitEnum|string|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('booking_id')
                ->label('Booking')
                ->relationship(
                    name: 'booking',
                    titleAttribute: 'trip_name',
                    modifyQueryUsing: fn (Builder $query): Builder => $query->latest(),
                )
                ->searchable()
                ->preload()
                ->required()
                ->rule(fn (?BookingTraveler $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    $booking = Booking::query()->find($value);

                    if ($booking !== null && $booking->travelers()->whereKeyNot($record?->getKey() ?? 0)->count() >= $booking->pax_count) {
                        $fail("This booking already has all {$booking->pax_count} of its travellers. Raise the pax count first.");
                    }
                }),
            ...static::detailsSchema(),
        ]);
    }

    /**
     * A traveller's own details, shared by this resource and the travellers on the booking form.
     * Staff may leave email/nationality blank (e.g. an infant added at the desk); the customer
     * portal requires them.
     *
     * @return array<int, Component>
     */
    public static function detailsSchema(): array
    {
        return [
            TextInput::make('name')->label('Full name')->required()->maxLength(255),
            TextInput::make('email')->email()->maxLength(255),
            PhoneInput::make('mobile', 'Mobile number'),
            DatePicker::make('dob')->label('Date of birth')->native(false)->maxDate(today()),
            PhoneInput::preselectedBy(
                CountrySelect::make('nationality_id', nationality: true)->label('Nationality'),
                fn (): array => ['mobile'],
            ),
            TextInput::make('passport_no')->label('Passport number')->maxLength(255)
                // Hidden on the model, so Filament doesn't fill it and a save would wipe it.
                ->afterStateHydrated(function (TextInput $component, ?Model $record): void {
                    if ($record instanceof BookingTraveler) {
                        $component->state($record->passport_no);
                    }
                }),
            Textarea::make('address')->limit(500)->rows(2),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['documents', 'booking']))->columns([
            TextColumn::make('name')->label('Full name')->searchable()->sortable()
                ->description(fn (BookingTraveler $record): string => collect([$record->email, $record->formattedPhone('mobile')])->filter()->implode(' · ')),
            TextColumn::make('email')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('mobile_number')->label('Mobile')->toggleable(isToggledHiddenByDefault: true)
                ->state(fn (BookingTraveler $record): ?string => $record->formattedPhone('mobile'))
                ->searchable(query: fn (Builder $query, string $search) => $query->wherePhoneLike('mobile', $search)),
            TextColumn::make('booking.trip_name')->label('Booking')->searchable(),
            TextColumn::make('nationality.nationality')->label('Nationality')->placeholder('—'),
            TextColumn::make('dob')->date(),
            TextColumn::make('document_status')->badge()->color(fn (?string $state): string => StatusColor::for($state))
                ->formatStateUsing(fn (string $state): string => BookingDocument::STATUSES[$state]),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBookingTravelers::route('/'),
            'create' => Pages\CreateBookingTraveler::route('/create'),
            'edit' => Pages\EditBookingTraveler::route('/{record}/edit'),
        ];
    }
}
