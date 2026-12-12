<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\ContactMethod;
use App\Enums\CustomerSpecialDateType;
use App\Enums\CustomerStatus;
use App\Enums\ReminderLeadTime;
use App\Filament\Concerns\SendsAccountLinks;
use App\Filament\Forms\Components\CountrySelect;
use App\Filament\Forms\Components\CustomerNationalitySelect;
use App\Filament\Forms\Components\EmergencyContactsRepeater;
use App\Filament\Forms\Components\FormTabs;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Tenant\Resources\CustomerResource\Pages;
use App\Filament\Tenant\Resources\CustomerResource\ReviewInvitationActions;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerEmergencyContact;
use App\Models\CustomerSpecialDate;
use App\Rules\UniquePhoneNumber;
use App\Services\Auth\AccountSetupLinks;
use App\Services\Auth\CustomerEmailChange;
use App\Support\StatusColor;
use App\Support\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use UnitEnum;

class CustomerResource extends Resource
{
    use SendsAccountLinks;

    protected static ?string $model = Customer::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-users';

    protected static UnitEnum|string|null $navigationGroup = 'CRM';

    protected static ?int $navigationSort = 1;

    /**
     * Staff never set a customer's password here — customers choose their own through an emailed
     * setup/reset link (see accountActions()). A verified email is read-only too: changing it goes
     * through the "Change email" action, which only applies once the new address is confirmed.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                FormTabs::make('Customer')
                    ->vertical()
                    ->tabs([
                        FormTabs::tab('profile', 'Profile details')
                            ->icon('heroicon-o-user-circle')
                            ->schema([
                                Section::make('Profile details')
                                    ->description('Who the customer is, as it appears on bookings and invoices.')
                                    ->schema([
                                        TextInput::make('full_name')->label('Full name')->required()->maxLength(255),
                                        static::typeField(),
                                        DatePicker::make('date_of_birth')->maxDate(today()),
                                        CustomerNationalitySelect::make()->required(),
                                        CountrySelect::make('country_of_residence_id')->label('Country of residence'),
                                        TextInput::make('preferred_language')->maxLength(255),
                                    ])
                                    ->columns(2),
                            ]),
                        FormTabs::tab('contact', 'Contact')
                            ->icon('heroicon-o-phone')
                            ->schema([
                                Section::make('Contact')
                                    ->description('How the agency reaches the customer.')
                                    ->schema([
                                        static::emailField()
                                            ->disabled(fn (?Customer $record): bool => $record?->isEmailVerified() ?? false)
                                            ->info(fn (?Customer $record): ?string => $record?->isEmailVerified()
                                                ? 'Verified emails can only be changed with the "Change email" action, which asks the customer to confirm the new address.'
                                                : null),
                                        static::mobileField(),
                                        Toggle::make('whatsapp_same_as_mobile')->label('WhatsApp same as mobile')->live()->inline(false),
                                        PhoneInput::make('whatsapp', 'WhatsApp number')
                                            ->hidden(fn (Get $get): bool => (bool) $get('whatsapp_same_as_mobile')),
                                        Select::make('preferred_contact_method')->options(ContactMethod::class),
                                        Textarea::make('address')->limit(500)->rows(2)->columnSpanFull(),
                                    ])
                                    ->columns(2),
                                Section::make('Emergency contacts')
                                    ->description('Who to call if something happens during a trip. The primary contact is called first.')
                                    ->schema([
                                        EmergencyContactsRepeater::make(),
                                    ]),
                            ]),
                        FormTabs::tab('preferences', 'Travel preferences')
                            ->icon('heroicon-o-globe-asia-australia')
                            ->schema([
                                Section::make('Travel preferences')
                                    ->description('Used to tailor trip suggestions and prepare for departures.')
                                    ->schema([
                                        TagsInput::make('travel_interests')->placeholder('e.g. trekking, wildlife, culture'),
                                        TextInput::make('preferred_activity')->label('Preferred trek / activity type')->maxLength(255),
                                        Textarea::make('dietary_preferences')->limit(500)->rows(3),
                                        Textarea::make('special_requirements')->limit(500)->rows(3),
                                    ])
                                    ->columns(2),
                            ]),
                        FormTabs::tab('dates', 'Special dates')
                            ->icon('heroicon-o-gift')
                            ->schema([
                                Section::make('Special dates')
                                    ->description('Anniversaries and other occasions to remember. The birthday comes from the date of birth under Profile details.')
                                    ->schema([
                                        Repeater::make('specialDates')
                                            ->relationship()
                                            ->hiddenLabel()
                                            ->schema(static::specialDateSchema())
                                            ->columns(3)
                                            ->defaultItems(0)
                                            ->addActionLabel('Add special date'),
                                    ]),
                            ]),
                        FormTabs::tab('notes', 'Notes')
                            ->icon('heroicon-o-pencil-square')
                            ->schema([
                                Section::make('Internal notes')
                                    ->description('Only visible to agency staff.')
                                    ->schema([
                                        Textarea::make('notes')->limit(500)->hiddenLabel()->rows(6),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    /**
     * Minimal customer fields for creating a walk-in/guest customer inline
     * from another resource's form (e.g. a Select's createOptionForm on
     * BookingResource/InvoiceResource), without leaving the page.
     *
     * @return array<int, Component>
     */
    public static function quickCreateSchema(): array
    {
        return [
            TextInput::make('full_name')->label('Full name')->required()->maxLength(255),
            static::emailField(),
            CustomerNationalitySelect::make()->required(),
            static::mobileField(),
            static::typeField(),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make()
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('status')->badge(),
                        TextEntry::make('bookings_count')->label('Bookings')->state(fn (Customer $record): int => $record->bookings()->count()),
                        TextEntry::make('invoices_count')->label('Invoices')->state(fn (Customer $record): int => $record->invoices()->count()),
                        TextEntry::make('leads_count')->label('Leads')->state(fn (Customer $record): int => $record->leads()->count()),
                        TextEntry::make('created_at')->label('Customer since')->date('M j, Y'),
                    ])
                    ->columns(['default' => 2, 'md' => 5]),
                Tabs::make('Customer')
                    ->vertical()
                    ->persistTabInQueryString()
                    ->columnSpanFull()
                    ->tabs([
                        Tab::make('Profile details')
                            ->icon('heroicon-o-user-circle')
                            ->schema([
                                Section::make('Profile details')
                                    ->schema([
                                        TextEntry::make('full_name')->label('Full name'),
                                        TextEntry::make('type')->badge()->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->title()),
                                        TextEntry::make('date_of_birth')->label('Date of birth')->date('M j, Y')->placeholder('—'),
                                        TextEntry::make('nationality.nationality')->label('Nationality')->placeholder('—'),
                                        TextEntry::make('countryOfResidence.name')->label('Country of residence')->placeholder('—'),
                                        TextEntry::make('preferred_language')->placeholder('—'),
                                    ])
                                    ->columns(3),
                            ]),
                        Tab::make('Contact')
                            ->icon('heroicon-o-phone')
                            ->schema([
                                Section::make('Contact')
                                    ->schema([
                                        TextEntry::make('email')->copyable(),
                                        TextEntry::make('mobile_number')->label('Mobile')->copyable()->placeholder('—')
                                            ->state(fn (Customer $record): ?string => $record->formattedPhone('mobile')),
                                        TextEntry::make('whatsapp_number')->label('WhatsApp')->placeholder('—')
                                            ->state(fn (Customer $record): ?string => $record->formattedPhone('whatsapp')),
                                        TextEntry::make('preferred_contact_method')->label('Preferred contact')->placeholder('—'),
                                        TextEntry::make('address')->placeholder('—')->columnSpan(2),
                                    ])
                                    ->columns(3),
                                Section::make('Emergency contacts')
                                    ->schema([
                                        RepeatableEntry::make('emergencyContacts')
                                            ->hiddenLabel()
                                            ->table([
                                                TableColumn::make('Full name'),
                                                TableColumn::make('Relationship'),
                                                TableColumn::make('Mobile number'),
                                                TableColumn::make('Primary'),
                                            ])
                                            ->schema([
                                                TextEntry::make('full_name'),
                                                TextEntry::make('relationship')->placeholder('—'),
                                                TextEntry::make('mobile_number')->copyable()
                                                    ->state(fn (CustomerEmergencyContact $record): ?string => $record->formattedPhone('mobile')),
                                                IconEntry::make('is_primary')->boolean(),
                                            ])
                                            ->placeholder('No emergency contacts recorded.'),
                                    ]),
                            ]),
                        Tab::make('Travel preferences')
                            ->icon('heroicon-o-globe-asia-australia')
                            ->schema([
                                Section::make('Travel preferences')
                                    ->schema([
                                        TextEntry::make('travel_interests')->badge()->placeholder('—'),
                                        TextEntry::make('preferred_activity')->label('Preferred trek / activity')->placeholder('—'),
                                        TextEntry::make('dietary_preferences')->placeholder('—'),
                                        TextEntry::make('special_requirements')->placeholder('—'),
                                    ])
                                    ->columns(2),
                            ]),
                        Tab::make('Booking history')
                            ->icon('heroicon-o-calendar-days')
                            ->badge(fn (Customer $record): ?int => $record->bookings()->count() ?: null)
                            ->schema([
                                Section::make('Booking history')
                                    ->description('Every trip booked for this customer, most recent first.')
                                    ->schema([
                                        RepeatableEntry::make('bookings')
                                            ->hiddenLabel()
                                            ->state(fn (Customer $record): Collection => $record->bookings()
                                                ->with('fixedDeparture')
                                                ->latest('start_date')
                                                ->latest()
                                                ->get())
                                            ->table([
                                                TableColumn::make('Trip'),
                                                TableColumn::make('Dates'),
                                                TableColumn::make('Pax'),
                                                TableColumn::make('Total'),
                                                TableColumn::make('Status'),
                                            ])
                                            ->schema([
                                                TextEntry::make('trip_name')
                                                    ->weight('medium')
                                                    ->color('primary')
                                                    ->url(fn (Booking $record): ?string => auth('tenant')->user()?->can('update', $record)
                                                        ? BookingResource::getUrl('edit', ['record' => $record])
                                                        : null),
                                                TextEntry::make('start_date')
                                                    ->state(fn (Booking $record): ?string => static::bookingDates($record))
                                                    ->placeholder('—'),
                                                TextEntry::make('pax_count'),
                                                TextEntry::make('total_amount')
                                                    ->currencyAmount(fn (): string => auth('tenant')->user()->tenant->currency ?? 'USD'),
                                                TextEntry::make('status')
                                                    ->badge()
                                                    ->formatStateUsing(fn (string $state): string => str($state)->title())
                                                    ->color(fn (string $state): string => StatusColor::for($state)),
                                            ])
                                            ->placeholder('No bookings yet.'),
                                    ]),
                            ]),
                        Tab::make('Special dates')
                            ->icon('heroicon-o-gift')
                            ->schema([
                                Section::make('Special dates')
                                    ->description('The birthday comes from the date of birth under Profile details.')
                                    ->schema([
                                        RepeatableEntry::make('specialDates')
                                            ->hiddenLabel()
                                            ->table([
                                                TableColumn::make('Occasion'),
                                                TableColumn::make('Name of occasion'),
                                                TableColumn::make('Date of occasion'),
                                                TableColumn::make('Reminder'),
                                            ])
                                            ->schema([
                                                TextEntry::make('type')->badge(),
                                                TextEntry::make('label')->placeholder('—'),
                                                TextEntry::make('date')->date('M j, Y'),
                                                TextEntry::make('remind_days_before')
                                                    ->state(fn (CustomerSpecialDate $record): string => $record->remind
                                                        ? ($record->remind_days_before?->getLabel() ?? 'On')
                                                        : 'Off'),
                                            ])
                                            ->placeholder('No special dates recorded.'),
                                    ]),
                            ]),
                        Tab::make('Account & access')
                            ->icon('heroicon-o-shield-check')
                            ->schema([
                                Section::make('Account & access')
                                    ->description('Travel portal login status. Use the "More" menu to send links or change status.')
                                    ->schema([
                                        TextEntry::make('email_verified_at')->label('Email')
                                            ->state(fn (Customer $record): string => $record->isEmailVerified() ? 'Verified' : 'Pending verification')
                                            ->badge()
                                            ->color(fn (Customer $record): string => $record->isEmailVerified() ? 'success' : 'warning')
                                            ->helperText(fn (Customer $record): ?string => $record->email_verified_at?->format('M j, Y g:i A')),
                                        TextEntry::make('pending_email')->label('Pending email change')
                                            ->visible(fn (Customer $record): bool => filled($record->pending_email))
                                            ->helperText('Waiting for the customer to confirm this address.'),
                                        IconEntry::make('password')->label('Portal password set')
                                            ->state(fn (Customer $record): bool => $record->password !== null)
                                            ->boolean(),
                                        TextEntry::make('last_login_at')->label('Last login')->dateTime('M j, Y g:i A')->placeholder('Never logged in'),
                                    ])
                                    ->columns(3),
                            ]),
                        Tab::make('Notes')
                            ->icon('heroicon-o-pencil-square')
                            ->schema([
                                Section::make('Internal notes')
                                    ->description('Only visible to agency staff.')
                                    ->schema([
                                        TextEntry::make('notes')->hiddenLabel()->placeholder('No notes yet.'),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    /**
     * A booking's trip dates as one short range, falling back to its fixed departure's dates.
     */
    private static function bookingDates(Booking $booking): ?string
    {
        $start = $booking->start_date ?? $booking->fixedDeparture?->start_date;
        $end = $booking->end_date ?? $booking->fixedDeparture?->end_date;

        if ($start === null) {
            return null;
        }

        return $end === null || $start->isSameDay($end)
            ? $start->format('M j, Y')
            : $start->format('M j').' – '.$end->format('M j, Y');
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('full_name')->label('Full name')->searchable()->sortable()->weight('bold')
                ->description(fn (Customer $record): string => $record->email.' · '.($record->last_login_at
                    ? 'Last login: '.$record->last_login_at->format('M j, Y g:i A')
                    : 'Never logged in')),
            TextColumn::make('email')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('mobile_number')->label('Mobile')->placeholder('—')
                ->state(fn (Customer $record): ?string => $record->formattedPhone('mobile'))
                ->searchable(query: fn (Builder $query, string $search) => $query->wherePhoneLike('mobile', $search)),
            TextColumn::make('status')->badge()->sortable(),
            IconColumn::make('email_verified_at')->label('Email verified')
                ->state(fn (Customer $record): bool => $record->isEmailVerified())
                ->boolean()
                ->tooltip(fn (Customer $record): string => $record->isEmailVerified() ? 'Verified' : 'Pending verification'),
            ReviewInvitationActions::column(),
            TextColumn::make('nationality.nationality')->label('Nationality')->placeholder('—')->toggleable(),
            TextColumn::make('type')->badge()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('last_login_at')->label('Last login')->dateTime('M j, Y g:i A')->sortable()
                ->placeholder('Never')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['nationality', 'latestCompletedBooking.latestReviewLog']))
            ->defaultSort('full_name')
            ->filters([
                SelectFilter::make('status')->options(CustomerStatus::class),
                TernaryFilter::make('email_verified')
                    ->label('Email verification')
                    ->trueLabel('Verified')
                    ->falseLabel('Pending verification')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('email_verified_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('email_verified_at'),
                    ),
                SelectFilter::make('nationality_id')
                    ->label('Nationality')
                    ->relationship('nationality', 'nationality')
                    ->searchable()
                    ->preload(),
                ReviewInvitationActions::filter(),
            ])
            ->recordUrl(fn (Customer $record): string => static::getUrl('view', ['record' => $record]))
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                    ReviewInvitationActions::action(),
                    ...static::accountActions(),
                    static::deleteAction(),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ])
            ->toolbarActions([ReviewInvitationActions::bulkAction()]);
    }

    /**
     * Account actions shared by the list's row menu and the view page's header menu.
     *
     * @return array<int, Action>
     */
    public static function accountActions(): array
    {
        return [
            Action::make('sendAccessLink')
                ->label(fn (Customer $record): string => $record->password === null ? 'Send setup link' : 'Send password reset link')
                ->icon('heroicon-o-key')
                ->visible(fn (Customer $record): bool => $record->status->allowsPortalAccess() && static::canManage($record))
                ->requiresConfirmation()
                ->modalHeading(fn (Customer $record): string => $record->password === null ? 'Send portal setup link' : 'Send password reset link')
                ->modalDescription(fn (Customer $record): string => ($record->password === null
                    ? "Email {$record->email} a secure link to verify their email and choose their own portal password."
                    : "Email {$record->email} a secure link to choose a new portal password. Their current password keeps working until they use it.")
                    .' The link expires in '.config('auth.passwords.customers.expire').' minutes and can only be used once.')
                ->action(fn (Customer $record) => static::sendAccessLink($record)),
            Action::make('changeEmail')
                ->label('Change email')
                ->icon('heroicon-o-at-symbol')
                ->visible(fn (Customer $record): bool => static::canManage($record))
                ->modalDescription(fn (Customer $record): string => $record->isEmailVerified()
                    ? 'This email is verified, so it will not change until the customer opens the confirmation link we send to the new address.'
                    : 'This email has not been verified yet, so it is updated right away and a new setup link is sent to the new address.')
                ->form([
                    TextInput::make('email')->label('New email')->email()->required()->maxLength(255)
                        ->rules(fn (Customer $record): array => [
                            Rule::unique('customers', 'email')->where('tenant_id', $record->tenant_id)->ignore($record->getKey()),
                            Rule::notIn([$record->email]),
                        ]),
                ])
                ->action(function (Customer $record, array $data): void {
                    if ($record->isEmailVerified()) {
                        static::deliverAccountLink(
                            fn (): bool => app(CustomerEmailChange::class)->request($record, $data['email']),
                            'Confirmation sent',
                            "The email will change once the customer confirms {$data['email']}.",
                        );

                        return;
                    }

                    $record->update(['email' => $data['email']]);

                    static::deliverAccountLink(
                        fn (): bool => app(AccountSetupLinks::class)->sendCustomerLink($record),
                        'Email updated',
                        'A new setup link was sent to the new address.',
                    );
                }),
            Action::make('cancelEmailChange')
                ->label('Cancel email change')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->visible(fn (Customer $record): bool => filled($record->pending_email) && static::canManage($record))
                ->requiresConfirmation()
                ->action(function (Customer $record): void {
                    app(CustomerEmailChange::class)->cancel($record);
                    Notification::make()->title('Email change cancelled')->success()->send();
                }),
            Action::make('suspend')
                ->label('Suspend')
                ->icon('heroicon-o-pause-circle')
                ->color('danger')
                ->visible(fn (Customer $record): bool => $record->status !== CustomerStatus::Suspended && static::canManage($record))
                ->requiresConfirmation()
                ->modalDescription('A suspended customer cannot log in to the travel portal or reset their password until reactivated.')
                ->action(fn (Customer $record) => static::changeStatus($record, CustomerStatus::Suspended)),
            Action::make('deactivate')
                ->label('Mark inactive')
                ->icon('heroicon-o-archive-box')
                ->color('gray')
                ->visible(fn (Customer $record): bool => $record->status === CustomerStatus::Active && static::canManage($record))
                ->requiresConfirmation()
                ->modalDescription('An inactive customer cannot log in to the travel portal until reactivated.')
                ->action(fn (Customer $record) => static::changeStatus($record, CustomerStatus::Inactive)),
            Action::make('reactivate')
                ->label('Reactivate')
                ->icon('heroicon-o-play-circle')
                ->color('success')
                ->visible(fn (Customer $record): bool => ! $record->status->allowsPortalAccess() && static::canManage($record))
                ->requiresConfirmation()
                ->action(fn (Customer $record) => static::changeStatus(
                    $record,
                    $record->password === null ? CustomerStatus::Pending : CustomerStatus::Active,
                )),
        ];
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->before(function (Customer $record, DeleteAction $action): void {
                if ($record->bookings()->exists() || $record->invoices()->exists()) {
                    Notification::make()
                        ->danger()
                        ->title('Cannot delete this customer')
                        ->body('This customer has existing bookings or invoices. Remove those first.')
                        ->send();

                    $action->cancel();
                }
            });
    }

    /**
     * Emails the customer a setup link (never set a password) or reset link, and reports the result.
     */
    public static function sendAccessLink(Customer $record): void
    {
        static::deliverAccountLink(
            fn (): bool => app(AccountSetupLinks::class)->sendCustomerLink($record),
            'Link sent',
            "A secure link was emailed to {$record->email}.",
        );
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'view' => Pages\ViewCustomer::route('/{record}'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }

    private static function emailField(): TextInput
    {
        return TextInput::make('email')->email()->required()->maxLength(255)
            ->mutateStateForValidationUsing(fn (?string $state): ?string => Customer::normaliseEmail($state))
            ->rules(fn (?Customer $record): array => [
                Rule::unique('customers', 'email')
                    ->where('tenant_id', app(TenantContext::class)->id())
                    ->ignore($record?->getKey()),
            ]);
    }

    private static function mobileField(): Component
    {
        return PhoneInput::make('mobile', 'Mobile number', uniqueRule: fn (?Customer $record): UniquePhoneNumber => new UniquePhoneNumber(
            Customer::query(),
            'mobile',
            $record?->getKey(),
        ));
    }

    /**
     * @return array<int, Component>
     */
    private static function specialDateSchema(): array
    {
        return [
            Select::make('type')->label('Occasion')->options(CustomerSpecialDateType::class)->required()->live(),
            TextInput::make('label')->label('Name of occasion')->maxLength(255)
                ->placeholder('e.g. First trek with us')
                ->required(fn (Get $get): bool => static::specialDateType($get) === CustomerSpecialDateType::Other),
            DatePicker::make('date')->label('Date of occasion')->required()
                ->maxDate(fn (Get $get) => static::specialDateType($get)?->requiresPastDate() ? today() : null)
                ->validationMessages(['before_or_equal' => 'An anniversary date cannot be in the future.'])
                ->info('Reminders repeat every year on this day and month.'),
            Toggle::make('remind')->label('Remind our team')->live()->inline(false),
            Select::make('remind_days_before')->label('Remind this many days before')
                ->options(ReminderLeadTime::class)
                ->required()
                ->visible(fn (Get $get): bool => (bool) $get('remind')),
        ];
    }

    /** The select's state is the enum once hydrated from a record, the raw value while editing. */
    private static function specialDateType(Get $get): ?CustomerSpecialDateType
    {
        $type = $get('type');

        return $type instanceof CustomerSpecialDateType ? $type : CustomerSpecialDateType::tryFrom((string) $type);
    }

    private static function typeField(): Select
    {
        return Select::make('type')->options([
            'individual' => 'Individual',
            'agency' => 'Agency',
            'group_leader' => 'Group leader',
        ])->required()->default('individual');
    }

    private static function canManage(Customer $record): bool
    {
        return (bool) auth('tenant')->user()?->can('update', $record);
    }

    private static function changeStatus(Customer $record, CustomerStatus $status): void
    {
        $record->forceFill(['status' => $status])->save();

        Notification::make()->title("Customer marked {$status->getLabel()}")->success()->send();
    }
}
