<?php

namespace App\Filament\Portal\Pages;

use App\Filament\Concerns\RequiresPlanFeature;
use App\Models\Booking;
use App\Services\ReviewRequests;
use App\Support\PlanFeatures;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * The customer's completed trips, each with a button to the agency's review sites. Reviews are
 * written there, so nothing about them is stored or shown here.
 */
class Reviews extends Page implements HasTable
{
    use InteractsWithTable, RequiresPlanFeature;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-star';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        $customer = auth('customer')->user();

        return $customer !== null && PlanFeatures::allowsCurrentTenant(static::planFeature()) && app(ReviewRequests::class)->hasChannels((int) $customer->tenant_id);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Booking::query()->where('customer_id', auth('customer')->id())->where('status', 'completed'))
            ->columns([
                TextColumn::make('trip_name')->label('Trip')->description(fn (Booking $record): string => $record->booking_number),
                TextColumn::make('start_date')->date()->placeholder('—'),
                TextColumn::make('end_date')->date()->placeholder('—'),
            ])
            ->defaultSort('end_date', 'desc')
            ->emptyStateHeading('No completed trips yet')
            ->recordActions([
                Action::make('review')
                    ->label('Leave a review')
                    ->icon('heroicon-o-star')
                    ->url(fn (Booking $record): string => app(ReviewRequests::class)->url($record))
                    ->openUrlInNewTab(),
            ]);
    }

    protected static function planFeature(): string
    {
        return PlanFeatures::REVIEWS;
    }
}
