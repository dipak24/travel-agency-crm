<?php

namespace App\Filament\Tenant\Resources;

use App\Enums\PricingUnit;
use App\Filament\Concerns\RequiresPlanFeature;
use App\Filament\Forms\Components\DescriptionTextarea;
use App\Filament\Forms\Components\MoneyInput;
use App\Filament\Tenant\Resources\ServiceResource\Pages;
use App\Models\Service;
use App\Support\Currencies;
use App\Support\DisplayCurrency;
use App\Support\PlanFeatures;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class ServiceResource extends Resource
{
    use RequiresPlanFeature;

    protected static ?string $model = Service::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-plus-circle';

    protected static UnitEnum|string|null $navigationGroup = 'Catalog';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('category')->maxLength(100)->placeholder('e.g. Activity, Transport, Flight'),
            DescriptionTextarea::make(),
            MoneyInput::make('price')->label('Price')->minValue(0)->required(),
            Select::make('pricing_unit')->label('Priced per')->options(PricingUnit::class)->default(PricingUnit::PerTrip->value)->required(),
            Select::make('currency')->options(fn (?Service $record): array => Currencies::options($record?->currency ?? DisplayCurrency::current()))->required()->live()->default(fn (): string => DisplayCurrency::current()),
            Toggle::make('is_active')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')->searchable()->sortable()->description(fn (Service $record): ?string => $record->category), TextColumn::make('pricing_unit')->label('Per')->badge(), TextColumn::make('price')->currencyAmount(fn (Service $record): string => $record->currency), TextColumn::make('currency'), IconColumn::make('is_active')->boolean()])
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
        return ['index' => Pages\ListServices::route('/'), 'create' => Pages\CreateService::route('/create'), 'edit' => Pages\EditService::route('/{record}/edit')];
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::SERVICES;
    }
}
