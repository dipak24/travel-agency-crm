<?php

namespace App\Filament\Tenant\Pages;

use App\Filament\Forms\Components\PhoneInput;
use App\Models\Tenant;
use App\Support\Currencies;
use App\Support\TenantContext;
use BackedEnum;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Spatie\Permission\Models\Permission;

class Settings extends Page
{
    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Settings';

    protected static ?int $navigationSort = 100;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    #[Locked]
    public ?Tenant $tenant = null;

    public function mount(): void
    {
        $this->tenant = auth('tenant')->user()->tenant;

        $this->form->fill($this->tenant->only([
            'name', 'address', 'phone_dial_code', 'phone_number', 'mobile_dial_code', 'mobile_number', 'timezone', 'logo',
            'contact_email', 'notification_email', 'currency',
        ]));
    }

    public static function canAccess(): bool
    {
        $user = auth('tenant')->user();

        if (! $user) {
            return false;
        }

        app(TenantContext::class)->set($user->tenant);

        if (! Permission::query()->where('name', 'manage settings')->where('guard_name', 'tenant')->exists()) {
            return $user->hasRole('Tenant Owner');
        }

        return $user->hasPermissionTo('manage settings');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Business details')
                ->description('Managed by the platform team — contact support to update your business name, contact details, or branding.')
                ->schema([
                    TextInput::make('name')->label('Business name')->disabled()->maxLength(255),
                    TextInput::make('address')->label('Business address')->disabled()->maxLength(255)->columnSpanFull(),
                    PhoneInput::make('phone', 'Phone number')->disabled(),
                    PhoneInput::make('mobile', 'Mobile number')->disabled(),
                    Select::make('timezone')->disabled()->searchable()
                        ->options(array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers())),
                    FileUpload::make('logo')
                        ->disabled()
                        ->image()
                        ->disk('public')
                        ->directory('tenant-logos')
                        ->visibility('public')
                        ->imagePreviewHeight('120')
                        ->maxSize(2048)
                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                        ->columnSpanFull(),
                ])
                ->columns(2),
            Section::make('Emails and currency')
                ->description('Fill in at least one email. They can be the same. These are not logins: each team member signs in with the email on their own staff account.')
                ->schema([
                    TextInput::make('contact_email')->label('Public contact email')->email()->maxLength(255)
                        ->requiredWithout('notification_email')
                        ->validationMessages(['required_without' => Tenant::EMAIL_REQUIRED_MESSAGE])
                        ->helperText('Shown to your customers on invoices and the payment page, and on your website unless you set another one in Website settings.'),
                    TextInput::make('notification_email')->label('Notification email alerts')->email()->maxLength(255)
                        ->requiredWithout('contact_email')
                        ->validationMessages(['required_without' => Tenant::EMAIL_REQUIRED_MESSAGE])
                        ->helperText('Every alert to your team goes here: new bookings, online payments, website inquiries, customer messages and special date reminders. Leave empty to use the public contact email.'),
                    Select::make('currency')->searchable()->options(fn (): array => Currencies::options($this->tenant->currency))->required(),
                ])
                ->columns(2),
        ])->statePath('data')->columns(1);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $this->tenant->update($data);

        Notification::make()->success()->title('Settings saved')->send();
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')->label('Save')->submit('save'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make($this->getFormActions())->key('form-actions'),
                ]),
        ]);
    }
}
