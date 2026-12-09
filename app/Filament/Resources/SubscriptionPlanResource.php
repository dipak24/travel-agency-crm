<?php

namespace App\Filament\Resources;

use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Resources\SubscriptionPlanResource\Pages;
use App\Models\SubscriptionPlan;
use App\Support\PlanFeatures;
use BackedEnum;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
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
                    MoneyInput::make('price')
                        ->prefix('USD')
                        ->label('Price')
                        ->minValue(0)->required(),
                    Select::make('billing_cycle')->options([
                        'monthly' => 'Monthly',
                        'yearly' => 'Yearly',
                    ])->required()->default('monthly'),
                    Toggle::make('is_active')->label('Active')->default(true)
                        ->helperText('Inactive plans are hidden from the tenant creation/assignment selects.'),
                ])
                ->columns(1),
            Section::make('Features')
                ->description('Modules tenants on this plan can use. Switching one off hides it from their staff panel and portal.')
                ->schema(self::featureToggles())
                ->columns(2),
            Section::make('Feature limits')
                ->description('Arbitrary key/value limits enforced elsewhere (e.g. max_staff, max_bookings_per_month).')
                ->schema([
                    KeyValue::make('feature_limits')->keyPlaceholder('Feature')->valuePlaceholder('Limit')->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * @return array<Toggle>
     */
    private static function featureToggles(): array
    {
        $toggles = [];

        foreach (PlanFeatures::ALL as $key => $feature) {
            $toggles[] = Toggle::make("features.{$key}")
                ->label($feature['label'])
                ->helperText($feature['description'])
                ->default(true);
        }

        return $toggles;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->weight('bold')->searchable()->sortable(),
                TextColumn::make('price')->currencyAmount('USD')->sortable(),
                TextColumn::make('billing_cycle')->badge()->sortable(),
                ToggleColumn::make('is_active')->label('Active'),
                TextColumn::make('subscriptions_count')->label('Subscribers')->counts('subscriptions'),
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
