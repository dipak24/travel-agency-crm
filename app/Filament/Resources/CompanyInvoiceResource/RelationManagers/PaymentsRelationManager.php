<?php

namespace App\Filament\Resources\CompanyInvoiceResource\RelationManagers;

use App\Filament\Resources\CompanyPaymentResource;
use App\Models\CompanyInvoice;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $modelLabel = 'payment';

    public function form(Schema $schema): Schema
    {
        return $schema->components(CompanyPaymentResource::detailFields(
            fn (): int => $this->invoice()->company_id,
            fn (): CompanyInvoice => $this->invoice(),
        ))->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('transaction_ref')
            ->columns(CompanyPaymentResource::detailColumns())
            ->defaultSort('created_at', 'desc')
            ->headerActions([
                CreateAction::make()->visible(fn (): bool => ! in_array($this->invoice()->status, ['draft', 'cancelled'], true)),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    private function invoice(): CompanyInvoice
    {
        /** @var CompanyInvoice */
        return $this->getOwnerRecord();
    }
}
