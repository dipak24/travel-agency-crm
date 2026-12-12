<?php

namespace App\Filament\Tenant\Resources\InvoiceResource\RelationManagers;

use App\Filament\Forms\Components\MoneyInput;
use App\Models\Payment;
use App\Services\PaymentGateways\HblGateway;
use App\Services\PaymentGateways\PaymentGatewayResolver;
use App\Support\Currencies;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Http\Client\HttpClientException;
use RuntimeException;
use Throwable;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            MoneyInput::make('amount')
                ->label('Amount')
                ->minValue(0)->required()
                ->default(fn (): int => $this->getOwnerRecord()->balanceDue()),
            Select::make('currency')->options(fn (): array => Currencies::options($this->getOwnerRecord()->currency))->required()->live()
                ->default(fn (): string => $this->getOwnerRecord()->currency),
            // Gift cards are redeemed by code ("Redeem gift card"), so their balance goes down.
            Select::make('method')->options(fn (?Payment $record): array => [
                'bank_transfer' => 'Bank transfer',
                'card' => 'Card',
                'cash' => 'Cash',
                'cheque' => 'Cheque',
                'mobile_wallet' => 'Mobile wallet',
                'paypal' => 'PayPal',
                ...($record?->method === 'gift_voucher' ? ['gift_voucher' => 'Gift voucher'] : []),
                'other' => 'Other',
            ])->required(),
            Select::make('type')->options([
                'advance' => 'Advance',
                'installment' => 'Installment',
                'final' => 'Final',
                'refund' => 'Refund',
            ])->required()->default('installment'),
            Select::make('status')->options(Payment::statusOptions())->required()->default('completed'),
            TextInput::make('transaction_ref')->label('Transaction reference')->maxLength(255),
            DateTimePicker::make('paid_at')->default(now()),
        ])->columns(1);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('transaction_ref')
            ->columns([
                TextColumn::make('amount')->currencyAmount(fn (Payment $record): string => $record->currency)->sortable(),
                TextColumn::make('bank_charge_amount')->label('Bank charge')->currencyAmount(fn (Payment $record): string => $record->currency)->toggleable(),
                TextColumn::make('type')->badge(),
                TextColumn::make('method')->badge()->color('gray'),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state): string => Payment::statusOptions()[$state] ?? $state)
                    ->color(fn (string $state): string => Payment::statusColor($state)),
                TextColumn::make('transaction_ref')->label('Reference')->placeholder('—'),
                TextColumn::make('paid_at')->dateTime('M j, Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->headerActions([CreateAction::make()])
            ->recordActions([
                Action::make('refund')
                    ->label('Refund')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Payment $record): bool => in_array($record->method, app(PaymentGatewayResolver::class)->keys(), true)
                        && $record->canBeRefunded()
                        && auth('tenant')->user()?->can('refund', $record))
                    ->action(function (Payment $record): void {
                        try {
                            app(PaymentGatewayResolver::class)->for($record->method)->refund($record);
                        } catch (RuntimeException|HttpClientException $e) {
                            Notification::make()->title('Refund failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Refund recorded')->success()->send();
                    }),
                Action::make('checkHblStatus')
                    ->label('Check status with HBL')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (Payment $record): bool => $record->method === 'hbl' && $record->status === 'pending' && filled($record->transaction_ref))
                    ->action(function (Payment $record): void {
                        try {
                            $payment = app(HblGateway::class)->syncOrder($this->getOwnerRecord(), $record->transaction_ref);
                        } catch (Throwable $e) {
                            Notification::make()->title('Could not reach HBL')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title('HBL status: '.(Payment::statusOptions()[$payment?->status] ?? 'unknown'))
                            ->success()
                            ->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
