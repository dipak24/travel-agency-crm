<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Resources\SubscriptionPlanResource\Pages;
use App\Models\SubscriptionPlan;
use App\Support\Currencies;
use App\Support\PlanFeatures;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

class SubscriptionPlanResource extends Resource
{
    protected static ?string $model = SubscriptionPlan::class;

    protected static ?string $navigationLabel = 'Plans';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static UnitEnum|string|null $navigationGroup = 'Billing';

    protected static ?int $navigationSort = -2;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Plan details')
                ->schema([
                    TextInput::make('name')->required()->maxLength(255),
                    Select::make('type')->options(SubscriptionPlan::TYPES)->required()->default(SubscriptionPlan::TYPE_CRM)
                        ->live()
                        // Companies on the plan would gain or lose their tenant's features.
                        ->disabled(fn (?SubscriptionPlan $record): bool => (bool) $record?->subscriptions()->exists())
                        ->info('CRM plans control what a tenant can use. The others are only for billing.'),
                    MoneyInput::make('price')
                        ->label('Price')
                        ->minValue(0)->required(),
                    Select::make('currency')->options(fn (?SubscriptionPlan $record): array => Currencies::options($record?->currency))
                        ->required()
                        ->default(fn (): string => Currencies::defaultCode())
                        ->live()
                        ->info('Recurring invoices for this plan use this currency.'),
                    Select::make('billing_cycle')->options([
                        'monthly' => 'Monthly',
                        'yearly' => 'Yearly',
                    ])->required()->default('monthly'),
                    Toggle::make('is_active')->label('Active')->default(true)
                        ->info('Inactive plans are cannot be given to more companies.'),
                ])
                ->columns(1),
            Section::make('Features')
                ->description('Modules tenants on this plan can use. Switching one off hides it from their staff panel and portal.')
                ->visible(fn (Get $get): bool => $get('type') === SubscriptionPlan::TYPE_CRM)
                ->schema(self::featureToggles())
                ->columns(2),
        ]);
    }

    /**
     * @return array<Toggle>
     */
    private static function featureToggles(): array
    {
        $toggles = [];

        foreach (PlanFeatures::ALL as $key => $feature) {
            $parent = PlanFeatures::PARENTS[$key] ?? null;

            $toggle = Toggle::make("features.{$key}")
                ->label($feature['label'])
                ->info($feature['description'])
                ->default(true);

            if (in_array($key, PlanFeatures::PARENTS, true)) {
                $toggle->live()->afterStateUpdated(function (bool $state, Set $set) use ($key): void {
                    foreach (array_keys(PlanFeatures::PARENTS, $key, true) as $child) {
                        $set("features.{$child}", $state);
                    }
                });
            }

            if ($parent !== null) {
                // Dehydrated while disabled, so the plan saves it as off.
                $toggle->disabled(fn (Get $get): bool => ! $get("features.{$parent}"))->dehydrated();
            }

            $toggles[] = $toggle;
        }

        return $toggles;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->weight('bold')->searchable()->sortable(),
                TextColumn::make('type')->badge()->color('gray')->sortable()
                    ->formatStateUsing(fn (string $state): string => SubscriptionPlan::TYPES[$state] ?? $state),
                TextColumn::make('price')->currencyAmount(fn (SubscriptionPlan $record): string => $record->currency)->sortable(),
                TextColumn::make('billing_cycle')->badge()->sortable(),
                ToggleColumn::make('is_active')->label('Active'),
                TextColumn::make('subscriptions_count')->label('Companies')->counts('subscriptions'),
                TextColumn::make('created_at')->date('M j, Y')->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('name')
            ->striped();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSubscriptionPlans::route('/'),
            'create' => Pages\CreateSubscriptionPlan::route('/create'),
            'edit' => Pages\EditSubscriptionPlan::route('/{record}/edit'),
        ];
    }
}
