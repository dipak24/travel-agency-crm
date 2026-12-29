<?php

namespace App\Filament\Resources\CompanyResource\RelationManagers;

use App\Filament\Resources\CompanyInvoiceResource;
use App\Models\CompanyInvoice;
use App\Support\StatusColor;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class InvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'invoices';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('invoice_no')
            ->columns([
                TextColumn::make('invoice_no')->label('Invoice'),
                TextColumn::make('status')->badge()
                    ->color(fn (string $state): string => StatusColor::for($state)),
                TextColumn::make('total')->currencyAmount(fn (CompanyInvoice $record): string => $record->currency),
                TextColumn::make('balance_due')->label('Balance due')->state(fn (CompanyInvoice $record): int => $record->balanceDue())->currencyAmount(fn (CompanyInvoice $record): string => $record->currency),
                TextColumn::make('due_date')->date('M j, Y')->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('view')
                    ->label('Open')
                    ->url(fn (CompanyInvoice $record): string => CompanyInvoiceResource::getUrl('edit', ['record' => $record])),
            ])
            ->headerActions([
                Action::make('createInvoice')
                    ->label('New invoice')
                    ->url(fn (): string => CompanyInvoiceResource::getUrl('create', ['company_id' => $this->getOwnerRecord()->getKey()])),
            ]);
    }
}
