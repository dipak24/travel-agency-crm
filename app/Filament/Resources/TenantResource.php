<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\SendsAccountLinks;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Resources\TenantResource\Pages;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Rules\UniquePhoneNumber;
use App\Services\Auth\AccountSetupLinks;
use App\Services\Auth\TenantImpersonation;
use App\Support\AgencySubdomain;
use App\Support\CorsOrigin;
use App\Support\Currencies;
use App\Support\StatusColor;
use BackedEnum;
use Closure;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use UnitEnum;

class TenantResource extends Resource
{
    use SendsAccountLinks;

    protected static ?string $model = Tenant::class;

    protected static ?string $navigationLabel = 'Tenants';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static UnitEnum|string|null $navigationGroup = 'Platform';

    protected static ?int $navigationSort = -1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Company')
                    ->columnSpanFull()
                    ->description('The customer this login and site are for. Its plans, invoices and transactions are on the company itself.')
                    ->schema([
                        Select::make('company_id')->label('Company')
                            ->options(fn (?Tenant $record): array => $record === null
                                ? static::companiesWithoutTenant()
                                : [$record->company_id => $record->company->name])
                            ->searchable()
                            ->required()
                            ->disabledOn('edit')
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                foreach (static::detailsFrom($get('company_id')) as $field => $value) {
                                    $set($field, $value);
                                }
                            })
                            ->info('Only companies without a tenant are listed. A deleted tenant still counts: restore it instead.'),
                        Placeholder::make('current_plan')->label('CRM plan')
                            ->visible(fn (Get $get, ?Tenant $record): bool => $record !== null || static::companyHasCrmPlan($get('company_id')))
                            ->content(fn (Get $get): string => Company::query()->withTrashed()->find($get('company_id'))?->currentCrmSubscription()?->plan->label() ?? 'None — add one on the company page'),
                        Select::make('plan_id')->label('CRM plan')
                            ->options(fn (): array => SubscriptionPlan::query()->crm()->where('is_active', true)->orderBy('name')->get()
                                ->mapWithKeys(fn (SubscriptionPlan $plan): array => [$plan->id => $plan->label()])->all())
                            ->searchable()
                            ->required()
                            ->visible(fn (Get $get, ?Tenant $record): bool => $record === null && ! static::companyHasCrmPlan($get('company_id')))
                            ->info('Decides which features this tenant has. Added to the company, where you can change it later.'),
                        DateTimePicker::make('trial_ends_at')->label('Trial ends at')
                            // An ended trial must not stop the rest of the tenant from being edited.
                            ->minDate(fn (?Tenant $record): ?Carbon => $record === null ? now() : null)
                            ->info('Must be a future date and time.'),
                    ])
                    ->columns(2),
                Section::make('Access')
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('dashboard_enabled')->label('Dashboard access')->default(true)->live()
                            ->info('Off: nobody can sign in to the staff dashboard, including you through Impersonate.'),
                        Toggle::make('public_site_enabled')->label('Public site')->default(true)
                            ->info('Off: the booking pages and website API stop answering. On: the agency still has to publish its website in its own settings.'),
                    ])
                    ->columns(2),
                Section::make('Platform settings')
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('slug')->label('Agency subdomain')->required()->maxLength(63)
                            ->prefix(fn (): string => parse_url((string) config('app.url'), PHP_URL_SCHEME).'://')
                            ->suffix(fn (): string => '.'.config('agency.domain'))
                            ->info('The business\'s own address: its team signs in at /tenant and its customers at /portal on it. Lowercase letters, numbers and hyphens only. Changing it breaks links they already have.')
                            ->rules(fn (?Tenant $record): array => [
                                // A valid DNS label: what an agency subdomain has to be.
                                'regex:/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/',
                                Rule::notIn(config('agency.reserved_subdomains')),
                                Rule::unique('tenants', 'slug')->ignore($record?->getKey()),
                            ])
                            ->validationMessages([
                                'regex' => 'Use lowercase letters, numbers and hyphens only, not starting or ending with a hyphen.',
                                'not_in' => 'This name is reserved by the platform. Choose another.',
                            ]),
                        Select::make('status')->options([
                            'trial' => 'Trial',
                            'active' => 'Active',
                            'suspended' => 'Suspended',
                        ])->required()->default('trial'),
                    ])
                    ->columns(2),
                Section::make('Allowed websites')
                    ->columnSpanFull()
                    ->description('Only these websites can call this agency\'s public API from a browser (contact forms, newsletter sign-ups, package listings). Its agency address and verified custom domain are always allowed.')
                    ->schema([
                        TagsInput::make('allowed_origins')
                            ->label('Website addresses')
                            ->placeholder('https://www.youragency.com')
                            ->rules([
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    foreach ((array) $value as $origin) {
                                        if (CorsOrigin::normalise(is_string($origin) ? $origin : null) === null) {
                                            $fail("'{$origin}' is not a valid website address. Use https://yourdomain.com with no path or wildcard (http://localhost:3000 is fine for testing).");

                                            return;
                                        }
                                    }
                                },
                            ])
                            ->info('The exact address of every site the agency\'s pages are served from, including www and staging. Requests from any other website are blocked.'),
                    ]),
                Section::make('Business details')
                    ->columnSpanFull()
                    ->description('The tenant\'s public-facing identity and contact details.')
                    ->schema([
                        TextInput::make('name')->label('Business name')->required()->maxLength(255),
                        TextInput::make('address')->label('Business address')->maxLength(255)->columnSpanFull(),
                        PhoneInput::make('phone', 'Phone number', uniqueRule: fn (?Tenant $record): UniquePhoneNumber => new UniquePhoneNumber(
                            Tenant::withTrashed(),
                            'phone',
                            $record?->getKey(),
                        )),
                        PhoneInput::make('mobile', 'Mobile number', uniqueRule: fn (?Tenant $record): UniquePhoneNumber => new UniquePhoneNumber(
                            Tenant::withTrashed(),
                            'mobile',
                            $record?->getKey(),
                        )),
                        Select::make('timezone')->searchable()
                            ->options(array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()))
                            ->required()->default('UTC'),
                    ])
                    ->columns(2),
                Section::make('Branding')
                    ->columnSpanFull()
                    ->description('How this business\'s own address looks — its tenant dashboard and customer portal, including their login pages: the business name above, plus the logo, favicon and colours here. Only a platform admin can set this.')
                    ->schema([
                        ColorPicker::make('primary_color')->label('Primary color')
                            ->rules(['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'])
                            ->info('Drives buttons, links, and active navigation.'),
                        ColorPicker::make('secondary_color')->label('Secondary color')
                            ->rules(['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'])
                            ->info('Available as an accent color.'),
                        // No SVG for either upload: an SVG served from the public disk can carry script.
                        FileUpload::make('logo')
                            ->image()
                            ->info('Any shape works — horizontal or vertical. The logo is shown at the exact size you upload, never cropped, so upload it at the size you want it to appear (for example 200×50 px for the header). PNG with a transparent background looks best. Max 2 MB. Left empty on a new tenant, the company\'s logo is used; without either, the business name is shown.')
                            ->disk('public')
                            ->directory('tenant-logos')
                            ->visibility('public')
                            ->imagePreviewHeight('120')
                            ->maxSize(2048)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp']),
                        FileUpload::make('favicon')
                            ->label('Favicon')
                            ->info('The small icon in the browser tab. A square PNG or ICO works best (for example 32×32 or 512×512 px). Max 512 KB.')
                            ->disk('public')
                            ->directory('tenant-favicons')
                            ->visibility('public')
                            ->imagePreviewHeight('64')
                            ->maxSize(512)
                            ->acceptedFileTypes(['image/png', 'image/x-icon', 'image/vnd.microsoft.icon']),
                    ])
                    ->columns(2),
                Section::make('Agency email addresses')
                    ->columnSpanFull()
                    ->description('Fill in at least one. They can be the same as each other and as the owner login email. Your invoices to this customer use the invoice email on the company instead.')
                    ->schema([
                        TextInput::make('contact_email')->label('Public contact email')->email()->maxLength(255)
                            ->requiredWithout('notification_email')
                            ->validationMessages(['required_without' => Tenant::EMAIL_REQUIRED_MESSAGE])
                            ->helperText('Shown to travellers on the agency\'s website, invoices and payment page. Filled in from the company, so change it if that address is private.'),
                        TextInput::make('notification_email')->label('Notification email alerts')->email()->maxLength(255)
                            ->requiredWithout('contact_email')
                            ->validationMessages(['required_without' => Tenant::EMAIL_REQUIRED_MESSAGE])
                            ->helperText('Every alert to the agency goes here: new bookings, online payments, website inquiries, customer messages and special date reminders. Empty: the public contact email is used.'),
                        Select::make('currency')->label('Agency currency')->searchable()->options(fn (?Tenant $record): array => Currencies::options($record?->currency))->required()->default(fn (): string => Currencies::defaultCode())
                            ->helperText('What the agency charges its travellers in.'),
                    ])
                    ->columns(2),
                Section::make('Agency owner login')
                    ->columnSpanFull()
                    ->description('The agency\'s main administrator: the person who signs in to its dashboard with full access ("Tenant Owner" role). This can be a different person and email from the addresses above.')
                    ->schema([
                        Placeholder::make('owner_account')->label('Owner')
                            ->visible(fn (?Tenant $record): bool => static::hasStaff($record))
                            ->content(fn (Tenant $record): string => ($owner = static::staffAccounts($record)->first()) === null ? 'No active account' : "{$owner->name} ({$owner->email})"),
                        TextInput::make('owner_name')->label('Owner name')->required()->maxLength(255)
                            ->hidden(fn (?Tenant $record): bool => static::hasStaff($record)),
                        TextInput::make('owner_email')->label('Owner login email')->email()->required()->maxLength(255)
                            ->helperText('Used to sign in, so no other account can have it. A secure link to choose a password is emailed here.')
                            ->hidden(fn (?Tenant $record): bool => static::hasStaff($record))
                            ->rules([Rule::unique('tenant_users', 'email')]),
                    ])
                    ->columns(2)
                    ->visible(fn (Get $get, ?Tenant $record): bool => (bool) $get('dashboard_enabled') || static::hasStaff($record)),
            ]);
    }

    private static function hasStaff(?Tenant $tenant): bool
    {
        return $tenant !== null && $tenant->users()->withoutGlobalScopes()->exists();
    }

    /**
     * @return array<int, string>
     */
    private static function companiesWithoutTenant(): array
    {
        return Company::query()
            ->whereDoesntHave('tenant', fn (Builder $query): Builder => $query->withTrashed())
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    private static function companyHasCrmPlan(mixed $companyId): bool
    {
        return filled($companyId) && Company::query()->find($companyId)?->currentCrmSubscription() !== null;
    }

    /**
     * The company whose page linked here (?company_id=…), if it can still get a tenant.
     */
    public static function requestedCompanyId(): ?int
    {
        $id = (int) request()->query('company_id');

        return isset(static::companiesWithoutTenant()[$id]) ? $id : null;
    }

    /**
     * The company's basic details as tenant form fields. The logo is copied on save instead (see
     * TenantOnboarding), because the two records can't share one file.
     *
     * @return array<string, ?string>
     */
    public static function detailsFrom(mixed $companyId): array
    {
        $company = blank($companyId) ? null : Company::query()->find($companyId);

        return $company === null ? [] : [
            'name' => $company->name,
            'slug' => Str::limit(Str::slug($company->name), 63, ''),
            'address' => $company->address,
            'phone_dial_code' => $company->phone_dial_code,
            'phone_number' => $company->phone_number,
            'contact_email' => $company->email,
            'currency' => $company->currency,
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['company', 'activeSubscription.plan']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // Not circular: that would crop wide and tall logos. Shown in its real shape instead.
                ImageColumn::make('logo')->label('')
                    ->imageHeight(32)
                    ->extraImgAttributes(['style' => 'width:auto'])
                    ->defaultImageUrl(fn (Tenant $record): string => 'https://ui-avatars.com/api/?name='.urlencode($record->name).'&background=random'),
                TextColumn::make('name')->label('Business name')->weight('bold')->searchable()->sortable()
                    ->description(fn (Tenant $record): string => AgencySubdomain::rootFor($record)),
                TextColumn::make('company.name')->label('Company')->searchable()->toggleable(),
                TextColumn::make('status')->badge()->sortable()
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('activeSubscription.plan.name')->label('Plan')->badge()->color('info')->placeholder('—'),
                TextColumn::make('activeSubscription.status')->label('Subscription')->badge()->placeholder('—')
                    ->color(fn (?string $state): string => StatusColor::for($state)),
                IconColumn::make('dashboard_enabled')->label('Dashboard')->boolean(),
                IconColumn::make('public_site_enabled')->label('Public site')->boolean(),
                TextColumn::make('trial_ends_at')->label('Trial ends')->date('M j, Y')->sortable()->placeholder('—')
                    ->color(fn (?Carbon $state): ?string => $state?->isPast() ? 'danger' : null),
                TextColumn::make('contact_email')->label('Public contact email')->icon('heroicon-m-envelope')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('currency')->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Created')->date('M j, Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->striped()
            ->filters([TrashedFilter::make()])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make(),
                    Action::make('suspend')
                        ->label('Suspend')
                        ->icon('heroicon-o-pause-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (Tenant $record): bool => $record->status !== 'suspended')
                        ->action(fn (Tenant $record) => $record->update(['status' => 'suspended'])),
                    Action::make('reactivate')
                        ->label('Reactivate')
                        ->icon('heroicon-o-play-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->visible(fn (Tenant $record): bool => $record->status === 'suspended')
                        ->action(fn (Tenant $record) => $record->update(['status' => 'active'])),
                    Action::make('sendStaffAccessLink')
                        ->label('Send password reset link')
                        ->icon('heroicon-o-key')
                        ->visible(fn (Tenant $record): bool => ! $record->trashed()
                            && $record->dashboard_enabled
                            && (bool) auth('super_admin')->user()?->can('update', $record))
                        ->modalDescription('The account holder is emailed a secure, single-use link to choose their own password — a setup link if they have never set one.')
                        ->form([
                            Select::make('tenant_user_id')->label('Tenant account')
                                ->options(fn (Tenant $record): array => static::staffAccounts($record)
                                    ->mapWithKeys(fn (TenantUser $user): array => [$user->id => "{$user->name} ({$user->email})"])
                                    ->all())
                                ->default(fn (Tenant $record): ?int => static::staffAccounts($record)->first()?->id)
                                ->info('Defaults to the owner (the tenant\'s first account).')
                                ->required(),
                        ])
                        ->action(function (Tenant $record, array $data): void {
                            $user = static::staffAccounts($record)->firstWhere('id', (int) $data['tenant_user_id']);

                            if ($user !== null) {
                                static::sendStaffAccessLink($user);
                            }
                        }),
                    Action::make('impersonate')
                        ->label('Impersonate')
                        ->icon('heroicon-o-finger-print')
                        ->color('warning')
                        ->visible(fn (Tenant $record): bool => ! $record->trashed()
                            && $record->status !== 'suspended'
                            && $record->dashboard_enabled
                            && (bool) auth('super_admin')->user()?->can('update', $record))
                        ->modalDescription('Opens this business\'s tenant dashboard signed in as the chosen account. The start and end are recorded in the audit log, and a banner stays on screen until you end it.')
                        ->form([
                            Select::make('tenant_user_id')->label('Sign in as')
                                ->options(fn (Tenant $record): array => static::staffAccounts($record)
                                    ->mapWithKeys(fn (TenantUser $user): array => [$user->id => "{$user->name} ({$user->email})"])
                                    ->all())
                                ->default(fn (Tenant $record): ?int => static::staffAccounts($record)->first()?->id)
                                ->info('Defaults to the owner (the tenant\'s first account).')
                                ->required(),
                        ])
                        ->action(function (Tenant $record, array $data, Action $action): void {
                            $user = static::staffAccounts($record)->firstWhere('id', (int) $data['tenant_user_id']);

                            if ($user === null) {
                                return;
                            }

                            $action->redirect(app(TenantImpersonation::class)->start(auth('super_admin')->user(), $user));
                        }),
                    DeleteAction::make(),
                    RestoreAction::make(),
                ])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ]);
    }

    public static function sendStaffAccessLink(TenantUser $user): void
    {
        static::deliverAccountLink(
            function () use ($user): bool {
                $sent = app(AccountSetupLinks::class)->sendStaffLink($user);

                if ($sent) {
                    activity('platform')
                        ->performedOn(Tenant::query()->findOrFail($user->tenant_id))
                        ->event('account_link_sent')
                        ->log("Password link sent to {$user->email}");
                }

                return $sent;
            },
            'Link sent',
            "A secure link was emailed to {$user->email}.",
        );
    }

    /**
     * The tenant's active staff, oldest first (so the owner, created at onboarding, leads). Tenant
     * scope is bypassed because the admin panel has no tenant context.
     *
     * @return Collection<int, TenantUser>
     */
    private static function staffAccounts(Tenant $tenant): Collection
    {
        return TenantUser::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenant->getKey())
            ->where('status', 'active')
            ->orderBy('id')
            ->get();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenants::route('/'),
            'create' => Pages\CreateTenant::route('/create'),
            'edit' => Pages\EditTenant::route('/{record}/edit'),
        ];
    }
}
