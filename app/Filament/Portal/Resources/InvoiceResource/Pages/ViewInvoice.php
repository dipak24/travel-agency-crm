<?php

namespace App\Filament\Portal\Resources\InvoiceResource\Pages;

use App\Filament\Portal\Resources\InvoiceResource;
use App\Models\Invoice;
use App\Services\InvoiceGiftVoucherRedemption;
use App\Services\InvoicePaymentOptions;
use App\Services\InvoicePromoRedemption;
use App\Services\PaymentGateways\BankCharges;
use App\Services\PaymentGateways\PaymentGatewayResolver;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use LogicException;

class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...$this->paymentActions(),
            Action::make('applyPromoCode')
                ->label('Enter promo code')
                ->icon('heroicon-o-tag')
                ->visible(fn (Invoice $record): bool => $record->isPayable() && ! $record->isGiftVoucherPurchase() && ! $record->hasPromoCode())
                ->form([
                    TextInput::make('code')->label('Promo code')->required()->maxLength(255),
                ])
                ->action(function (Invoice $record, array $data): void {
                    try {
                        app(InvoicePromoRedemption::class)->apply($record, $data['code']);
                    } catch (LogicException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Promo code applied')->success()->send();
                }),
            Action::make('redeemGiftVoucher')
                ->label('Redeem gift voucher')
                ->icon('heroicon-o-gift')
                ->visible(fn (Invoice $record): bool => $record->isPayable() && ! $record->isGiftVoucherPurchase() && ! $record->hasGiftVoucher())
                ->form([
                    TextInput::make('code')->label('Gift voucher code')->required()->maxLength(255),
                ])
                ->action(function (Invoice $record, array $data): void {
                    try {
                        app(InvoiceGiftVoucherRedemption::class)->redeem($record, $data['code']);
                    } catch (LogicException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Gift voucher redeemed')->success()->send();
                }),
            Action::make('downloadPdf')
                ->label('Download PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->url(fn (Invoice $record): string => route('filament.portal.invoices.pdf', ['invoice' => $record]), shouldOpenInNewTab: true),
        ];
    }

    /**
     * One "Pay via X" action per gateway this invoice's tenant has enabled — built dynamically
     * rather than hardcoded to a single gateway, so a new gateway just needs a
     * PaymentGatewayResolver entry, not a portal UI change too. When the invoice can be paid in
     * parts, the action asks how much first; checkout works the amount out again itself.
     *
     * @return array<int, Action>
     */
    private function paymentActions(): array
    {
        $resolver = app(PaymentGatewayResolver::class);
        $choices = fn (Invoice $record): array => app(InvoicePaymentOptions::class)->choicesFor($record);
        // Pay Later takes no money, so it never asks how much.
        $hasChoice = fn (Invoice $record, string $key): bool => $key !== 'pay_later' && count($choices($record)) > 1;
        $checkout = fn (Invoice $record, string $key, ?int $percent): string => route('payments.checkout', [
            'gateway' => $key,
            'invoice' => $record->id,
            ...($percent === null ? [] : ['percent' => $percent]),
        ]);

        return collect($resolver->keys())
            ->map(fn (string $key): Action => Action::make('payVia'.ucfirst($key))
                ->label(fn (Invoice $record): string => $hasChoice($record, $key)
                    ? 'Pay via '.$resolver->for($key)->label()
                    : app(BankCharges::class)->payLabel($record, $resolver->for($key), $choices($record)[0]['amount'] ?? 0))
                ->tooltip(fn (Invoice $record): ?string => app(BankCharges::class)->quote($record->tenant_id, $key, 0)['message'])
                ->icon('heroicon-o-credit-card')
                ->color('success')
                ->visible(fn (Invoice $record): bool => $record->isPayable() && $resolver->for($key)->isEnabledFor($record))
                ->url(fn (Invoice $record): ?string => $hasChoice($record, $key) ? null : $checkout($record, $key, $choices($record)[0]['percent'] ?? null))
                ->schema(fn (Invoice $record): array => $hasChoice($record, $key) ? [
                    Radio::make('percent')
                        ->label('How much would you like to pay now?')
                        ->options(collect($choices($record))->mapWithKeys(fn (array $choice): array => [
                            $choice['percent'] => InvoicePaymentOptions::label($choice['percent']).' — '
                                .app(BankCharges::class)->payLabel($record, $resolver->for($key), $choice['amount']),
                        ])->all())
                        ->default($choices($record)[count($choices($record)) - 1]['percent'])
                        ->required(),
                ] : [])
                ->action(fn (Invoice $record, array $data) => redirect()->to($checkout($record, $key, (int) $data['percent']))))
            ->all();
    }
}
