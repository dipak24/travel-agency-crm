<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\ManualPaymentType;
use App\Filament\Concerns\RequiresPlanFeature;
use App\Filament\Tenant\Resources\PaymentMethodResource\Pages;
use App\Models\TenantPaymentMethod;
use App\Support\Currencies;
use App\Support\PlanFeatures;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentMethodResource extends Resource
{
    use RequiresPlanFeature;

    protected static ?string $model = TenantPaymentMethod::class;

    protected static ?string $slug = 'payment-methods';

    protected static ?string $modelLabel = 'manual payment method';

    protected static ?string $navigationLabel = 'Manual Payments';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?int $navigationSort = 102;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('type')
                ->options(ManualPaymentType::class)
                ->required()
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                    $type = $state instanceof ManualPaymentType ? $state : ManualPaymentType::tryFrom((string) $state);

                    // Never overwrite rows staff have already typed into.
                    if ($type === null || collect($get('details') ?? [])->contains(fn (array $row): bool => filled($row['value'] ?? null))) {
                        return;
                    }

                    $set('details', array_map(fn (string $label): array => ['label' => $label, 'value' => null], $type->suggestedFields()));
                }),
            TextInput::make('title')->required()->maxLength(255)->placeholder('e.g. NPR account — Nabil Bank'),
            Select::make('currency')
                ->options(fn (?TenantPaymentMethod $record): array => Currencies::options($record?->currency))
                ->placeholder('Any currency')
                ->info('Leave empty to show this method on invoices in every currency.'),
            TextInput::make('sort_order')->label('Display order')->numeric()->minValue(0)->default(0)->required(),
            Repeater::make('details')
                ->label('Account details')
                ->schema([
                    TextInput::make('label')->required()->maxLength(100),
                    TextInput::make('value')->maxLength(255),
                ])
                ->columns(2)
                ->defaultItems(0)
                ->addActionLabel('Add detail')
                ->info('Rows left without a value are not shown to customers.')
                ->columnSpanFull(),
            Textarea::make('instructions')->limit(2000)->label('Instructions for the customer')->rows(3)->columnSpanFull(),
            Toggle::make('is_active')->label('Show to customers')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextColumn::make('type')->badge(),
                TextColumn::make('currency')->placeholder('Any'),
                IconColumn::make('is_active')->label('Shown')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->recordActions([
                ActionGroup::make([EditAction::make(), DeleteAction::make()])
                    ->label('Actions')
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->color('gray')
                    ->size('sm')
                    ->tooltip('Actions'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaymentMethods::route('/'),
            'create' => Pages\CreatePaymentMethod::route('/create'),
            'edit' => Pages\EditPaymentMethod::route('/{record}/edit'),
        ];
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::MANUAL_PAYMENTS;
    }
}
