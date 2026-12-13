<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\PromoCode;
use Illuminate\Support\Facades\DB;
use LogicException;

class InvoicePromoRedemption
{
    /**
     * Promo codes always stack (per the architecture doc's discount
     * resolution order) and are recorded as a zero-amount reference line
     * item on the invoice — `invoice_items.total` is an unsigned column, so
     * it cannot carry a negative "discount" row directly. The actual
     * monetary effect is applied to `invoices.discount`/`invoices.total`,
     * which already exist for exactly this purpose. The reference line item
     * doubles as the guard against applying the same code twice to the same
     * invoice.
     */
    public function apply(Invoice $invoice, string $code): PromoCode
    {
        if ($invoice->isGiftVoucherPurchase()) {
            throw new LogicException('Promo codes cannot be used to buy a gift voucher.');
        }

        $code = strtoupper(trim($code));

        // Locked so the same discount can't be taken twice by two requests at once.
        return DB::transaction(function () use ($invoice, $code): PromoCode {
            Invoice::query()->withoutGlobalScopes()->whereKey($invoice->getKey())->lockForUpdate()->first();
            // Also the booking, so two of its invoices can't each take a code at once.
            $invoice->booking()->lockForUpdate()->first();

            return $this->redeem($invoice->refresh(), $code);
        });
    }

    private function redeem(Invoice $invoice, string $code): PromoCode
    {
        $promo = PromoCode::query()->where('code', $code)->lockForUpdate()->first();

        if (! $promo) {
            throw new LogicException('That promo code is not valid.');
        }

        if (($reason = $promo->rejectionReason($invoice->booking?->package_id)) !== null) {
            throw new LogicException($reason);
        }

        $lineDescription = Invoice::PROMO_LINE.$code;

        // On a priced booking the code belongs to the booking, so both totals stay in step.
        $booking = $invoice->booking;
        $booking = $booking !== null && $booking->total_amount > 0 ? $booking : null;

        if ($booking !== null && filled($booking->promo_code)) {
            throw new LogicException('A promo code has already been applied to this booking.');
        }

        if ($invoice->items()->where('description', $lineDescription)->exists()) {
            throw new LogicException('That promo code has already been applied to this invoice.');
        }

        if ($invoice->hasPromoCode()) {
            throw new LogicException('A promo code has already been applied. Only one can be used.');
        }

        if ($booking !== null) {
            $this->applyToBooking($invoice, $booking, $promo, $lineDescription);

            return $promo;
        }

        // Worked out on the invoice total, never on a part payment, and no more than is still owed.
        $discount = min($promo->discountOn($invoice->total), max(0, $invoice->balanceDue()));

        if ($discount <= 0) {
            throw new LogicException('This invoice has no balance left to discount.');
        }

        $invoice->items()->create([
            'description' => $lineDescription,
            'qty' => 1,
            'unit_price' => 0,
            'total' => 0,
        ]);

        $invoice->update([
            'discount' => $invoice->discount + $discount,
            'total' => max(0, $invoice->total - $discount),
        ]);

        $promo->increment('used_count');

        $invoice->recalculateStatus();

        return $promo;
    }

    /**
     * Records the code on the booking and re-prices it. A draft built from the booking rebuilds
     * itself; any other invoice has the same amount taken off, up to what is still owed on it.
     */
    private function applyToBooking(Invoice $invoice, Booking $booking, PromoCode $promo, string $lineDescription): void
    {
        DB::transaction(function () use ($invoice, $booking, $promo, $lineDescription): void {
            $rebuilt = app(BookingInvoicing::class)->draftFor($booking)?->is($invoice) ?? false;
            $before = (int) $booking->total_amount;

            $booking->forceFill([
                'promo_code' => $promo->code,
                'promo_discount_type' => $promo->discount_type,
                'promo_discount_value' => $promo->discount_value,
            ])->save();

            $discount = $before - app(BookingPricing::class)->recalculate($booking)->total;

            if ($discount <= 0) {
                throw new LogicException('This booking has no balance left to discount.');
            }

            $invoice->refresh();
            $invoice->items()->create(['description' => $lineDescription, 'qty' => 1, 'unit_price' => 0, 'total' => 0]);

            if (! $rebuilt) {
                $reduction = min($discount, max(0, $invoice->balanceDue()));
                // Its price summary is taken again, to show the code.
                $invoice->forceFill([
                    'discount' => $invoice->discount + $reduction,
                    'total' => max(0, $invoice->total - $reduction),
                    'booking_breakdown' => null,
                ])->save();
            }

            $promo->increment('used_count');

            $invoice->recalculateStatus();
        });
    }
}
