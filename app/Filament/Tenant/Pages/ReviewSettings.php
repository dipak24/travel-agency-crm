<?php

namespace App\Filament\Tenant\Pages;

use App\Enums\ReviewPlatform;
use App\Filament\Concerns\RequiresPlanFeature;
use App\Models\TenantReviewChannel;
use App\Services\ReviewRequests;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use UnitEnum;

/**
 * Where the agency asks for reviews, and whether the request goes out on its own after a trip
 * (see App\Services\ReviewRequests). The email's wording is edited under Email Templates.
 */
class ReviewSettings extends Page
{
    use RequiresPlanFeature;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-star';

    protected static UnitEnum|string|null $navigationGroup = 'Communication';

    protected static ?string $navigationLabel = 'Reviews';

    protected static ?string $title = 'Review Requests';

    protected static ?string $slug = 'reviews';

    protected static ?int $navigationSort = 4;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            ...app(ReviewRequests::class)->settingsFor(auth('tenant')->user()->tenant),
            'channels' => TenantReviewChannel::query()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map(fn (TenantReviewChannel $channel): array => [
                    'platform' => $channel->platform->value,
                    'label' => $channel->label,
                    'url' => $channel->url,
                    'is_active' => $channel->is_active,
                ])
                ->all(),
        ]);
    }

    public static function canAccess(): bool
    {
        $user = auth('tenant')->user();

        if (! $user || ! PlanFeatures::allowsCurrentTenant(static::planFeature())) {
            return false;
        }

        app(TenantContext::class)->set($user->tenant);

        if (! Permission::query()->where('name', 'manage communications')->where('guard_name', 'tenant')->exists()) {
            return $user->hasRole('Tenant Owner');
        }

        return $user->hasPermissionTo('manage communications');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Review sites')
                ->description('Paste the "leave a review" link from each site. Customers see a button for every site shown here.')
                ->schema([
                    Repeater::make('channels')
                        ->hiddenLabel()
                        ->schema([
                            Select::make('platform')->options(ReviewPlatform::class)->required()->live(),
                            TextInput::make('label')
                                ->label('Button name')
                                ->maxLength(100)
                                ->placeholder('Optional')
                                ->required(fn (Get $get): bool => in_array($get('platform'), [ReviewPlatform::Other, ReviewPlatform::Other->value], true)),
                            TextInput::make('url')->label('Review link')->required()->rules(['url:http,https'])->maxLength(2048)->columnSpanFull(),
                            Toggle::make('is_active')->label('Show to customers')->default(true),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->addActionLabel('Add review site'),
                ]),
            Section::make('Automatic sending')
                ->description('A trip counts as completed when its booking status is set to Completed. Each booking is emailed once.')
                ->schema([
                    Toggle::make('enabled')->label('Email the review request automatically')->live(),
                    Select::make('delay_hours')
                        ->label('Send after completion')
                        ->options(ReviewRequests::DELAY_OPTIONS)
                        ->selectablePlaceholder(false)
                        ->required(),
                ]),
        ])->statePath('data')->columns(1);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $tenant = auth('tenant')->user()->tenant;

        DB::transaction(function () use ($data, $tenant): void {
            TenantReviewChannel::query()->get()->each->delete();

            foreach (array_values($data['channels'] ?? []) as $position => $channel) {
                TenantReviewChannel::query()->create([...$channel, 'sort_order' => $position]);
            }

            $tenant->update(['review_settings' => [
                'enabled' => (bool) ($data['enabled'] ?? false),
                'delay_hours' => (int) $data['delay_hours'],
            ]]);
        });

        Notification::make()->success()->title('Review settings saved')->send();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label('Save')->submit('save')])->key('form-actions'),
                ]),
        ]);
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::REVIEWS;
    }
}
