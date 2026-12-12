<?php

namespace App\Services;

use App\Models\GiftVoucher;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use LogicException;

class InvoiceGiftVoucherRedemption
{
    /**
     * A gift voucher is applied as payment credit, not a discount (per the
     * architecture doc's discount resolution order) — so redeeming one just
     * creates a completed Payment, which the Payment model's own `saved`
     * hook already folds into the invoice's status via recalculateStatus().
     * `value` is treated as the voucher's *remaining* balance: it decreases
     * on each partial redemption rather than a separate ledger table.
     */
    public function redeem(Invoice $invoice, string $code): Payment
    {
        if ($invoice->isGiftVoucherPurchase()) {
            throw new LogicException('A gift voucher cannot be paid for with another gift voucher.');
        }

        $code = strtoupper(trim($code));

        // The invoice and voucher rows stay locked until both balances are written, so two
        // redemptions can't pay the same amount twice.
        return DB::transaction(function () use ($invoice, $code): Payment {
            Invoice::query()->withoutGlobalScopes()->whereKey($invoice->getKey())->lockForUpdate()->first();
            $invoice->booking()->lockForUpdate()->first();

            return $this->apply($invoice, $code);
        });
    }

    private function apply(Invoice $invoice, string $code): Payment
    {
        $voucher = GiftVoucher::query()->where('code', $code)->lockForUpdate()->first();

        if (! $voucher) {
            throw new LogicException('That gift voucher is not valid or has already been fully redeemed.');
        }

        if (($reason = $voucher->rejectionReason()) !== null) {
            throw new LogicException($reason);
        }

        if ($voucher->issued_to !== null && $voucher->issued_to !== $invoice->customer_id) {
            throw new LogicException('That gift voucher was issued to a different customer.');
        }

        if ($voucher->currency !== null && $invoice->currency !== null && $voucher->currency !== $invoice->currency) {
            throw new LogicException("That gift voucher is in {$voucher->currency} and can't pay a {$invoice->currency} invoice.");
        }

        $transactionRef = "GV-{$voucher->code}-{$invoice->id}";

        if (Payment::query()->where('transaction_ref', $transactionRef)->exists()) {
            throw new LogicException('That gift voucher has already been redeemed on this invoice.');
        }

        if ($invoice->hasGiftVoucher()) {
            throw new LogicException('A gift card has already been used. Only one can be used.');
        }

        $amount = min($voucher->value, $invoice->balanceDue());

        if ($amount <= 0) {
            throw new LogicException('This invoice has no outstanding balance to apply the voucher to.');
        }

        $payment = $invoice->payments()->create([
            'amount' => $amount,
            // Fall back to the schema default: an Invoice created via
            // `create([...])` without an explicit `currency` keeps a
            // stale null in memory for any column the DB default filled
            // in, until the model is refreshed.
            'currency' => $invoice->currency ?? 'USD',
            'method' => 'gift_voucher',
            'type' => 'installment',
            'status' => 'completed',
            'transaction_ref' => $transactionRef,
            'paid_at' => now(),
        ]);

        $remaining = $voucher->value - $amount;

        $voucher->update([
            'value' => $remaining,
            'status' => $remaining > 0 ? 'partially_redeemed' : 'redeemed',
        ]);

        return $payment;
    }
}
