<?php

namespace App\Filament\Resources\CompanyResource\RelationManagers;

use App\Filament\Resources\CompanyPaymentResource;
use App\Models\CompanyPayment;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Transactions';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('invoice'))
            ->columns([
                CompanyPaymentResource::invoiceColumn(),
                ...CompanyPaymentResource::detailColumns(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('view')
                    ->label('Open')
                    ->url(fn (CompanyPayment $record): string => CompanyPaymentResource::getUrl('edit', ['record' => $record])),
            ])
            ->headerActions([
                Action::make('createPayment')
                    ->label('New transaction')
                    ->url(fn (): string => CompanyPaymentResource::getUrl('create', ['company_id' => $this->getOwnerRecord()->getKey()])),
            ]);
    }
}
