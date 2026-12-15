<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\SendsAccountLinks;
use App\Filament\Forms\Components\PhoneInput;
use App\Filament\Resources\TenantResource\Pages;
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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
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
                            ->info('Any shape works — horizontal or vertical. The logo is shown at the exact size you upload, never cropped, so upload it at the size you want it to appear (for example 200×50 px for the header). PNG with a transparent background looks best. Max 2 MB. Without a logo, the business name is shown.')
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
                Section::make('Billing details')
                    ->columnSpanFull()
                    ->description('Where invoices and billing correspondence for this tenant are sent.')
                    ->schema([
                        TextInput::make('billing_email')->label('Billing email')->email()->maxLength(255)
                            ->rules(fn (?Tenant $record): array => [
                                Rule::unique('tenants', 'billing_email')->ignore($record?->getKey()),
                            ]),
                        Select::make('currency')->searchable()->options(fn (?Tenant $record): array => Currencies::options($record?->currency))->required()->default(fn (): string => Currencies::defaultCode()),
                    ])
                    ->columns(2),
                Section::make('Owner account')
                    ->columnSpanFull()
                    ->description('The tenant\'s first account, created with the "Tenant Owner" role. The owner is emailed a secure link to choose their own password.')
                    ->schema([
                        TextInput::make('owner_name')->label('Owner name')->required()->maxLength(255),
                        TextInput::make('owner_email')->label('Owner email')->email()->required()->maxLength(255)
                            ->rules([Rule::unique('tenant_users', 'email')]),
                    ])
                    ->columns(2)
                    ->visibleOn('create'),
                Section::make('Subscription')
                    ->columnSpanFull()
                    ->schema([
                        Select::make('plan_id')->label('Subscription plan')
                            ->options(fn (): array => SubscriptionPlan::query()->where('is_active', true)->pluck('name', 'id')->all())
                            ->searchable()
                            ->required()
                            ->default(fn (?Tenant $record): ?int => $record?->activeSubscription?->plan_id),
                        DateTimePicker::make('trial_ends_at')->label('Trial ends at')
                            ->minDate(now())
                            ->info('Must be a future date and time.'),
                    ])
                    ->columns(2),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('activeSubscription.plan');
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
                TextColumn::make('status')->badge()->sortable()
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('activeSubscription.plan.name')->label('Plan')->badge()->color('info')->placeholder('—'),
                TextColumn::make('activeSubscription.status')->label('Subscription')->badge()->placeholder('—')
                    ->color(fn (?string $state): string => StatusColor::for($state)),
                TextColumn::make('trial_ends_at')->label('Trial ends')->date('M j, Y')->sortable()->placeholder('—')
                    ->color(fn (?Carbon $state): ?string => $state?->isPast() ? 'danger' : null),
                TextColumn::make('billing_email')->label('Billing email')->icon('heroicon-m-envelope')->toggleable(isToggledHiddenByDefault: true),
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

    public static function getRelations(): array
    {
        return [
            TenantResource\RelationManagers\InvoicesRelationManager::class,
        ];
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
