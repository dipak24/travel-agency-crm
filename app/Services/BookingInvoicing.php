<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Invoice;
use App\Models\TenantUser;
use App\Support\BookingQuote;
use App\Support\Money;
use App\Support\StatusColor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a booking's price breakdown into invoices, so what is billed always adds up to the
 * booking total. Charges (base price, added items, add-ons, surcharges) become invoice lines;
 * reductions (group discount, removed inclusions, negative adjustments) and anything already
 * invoiced for the booking (e.g. an online deposit) go into the invoice's discount.
 */
class BookingInvoicing
{
    /** Marks invoice lines generated from a booking's price. */
    public const SOURCE = 'booking';

    /**
     * A draft invoice for whatever of the booking total hasn't been invoiced yet. A booking has
     * one such draft at a time; asking again returns it, rebuilt from the current price.
     */
    public function createDraft(Booking $booking, ?TenantUser $issuedBy = null, string $status = 'draft'): Invoice
    {
        $quote = app(BookingPricing::class)->recalculate($booking);

        if ($status === 'draft' && ($draft = $this->draftFor($booking)) !== null) {
            return $draft->refresh();
        }

        $alreadyInvoiced = $this->alreadyInvoiced($booking);

        return DB::transaction(function () use ($booking, $quote, $issuedBy, $status, $alreadyInvoiced): Invoice {
            $invoice = Invoice::query()->create([
                'booking_id' => $booking->getKey(),
                'customer_id' => $booking->customer_id,
                'amount' => 0,
                'tax' => 0,
                'discount' => 0,
                'total' => 0,
                'currency' => $booking->tenant?->currency ?? 'USD',
                'status' => 'draft',
                'due_date' => $booking->start_date,
                'issued_by' => $issuedBy?->getKey(),
            ]);

            $this->fill($invoice, $quote, $alreadyInvoiced, keepWhenEmpty: true);

            if ($status !== 'draft') {
                $invoice->update(['status' => $status]);
            }

            return $invoice;
        });
    }

    /**
     * Rebuilds the booking's draft invoice after its price changed. Issued and paid invoices are
     * never touched: any difference shows as not yet invoiced. Lines staff typed are kept.
     */
    public function syncDrafts(Booking $booking, BookingQuote $quote): void
    {
        $draft = $this->draftFor($booking);

        if ($draft === null) {
            return;
        }

        DB::transaction(fn () => $this->fill($draft, $quote, $this->alreadyInvoiced($booking, $draft)));
    }

    /**
     * What of the booking total no invoice covers yet; negative when more has been invoiced than
     * the booking now costs.
     */
    public function uninvoiced(Booking $booking): int
    {
        return (int) $booking->total_amount - $this->alreadyInvoiced($booking);
    }

    /**
     * What is owed and paid on a booking: its total plus any invoice tax (or, when it has no price, its invoice totals), less the payments on its
     * invoices (gift voucher credit included).
     *
     * @return array{due: int, paid: int, voucher: int, balance: int, status: string}
     */
    public function paymentSummary(Booking $booking): array
    {
        $invoices = $booking->invoices()->where('status', '!=', 'cancelled')->get();
        // A booking with no price of its own owes what has been invoiced on it.
        $due = $booking->total_amount > 0
            ? (int) $booking->total_amount + (int) $invoices->sum('tax')
            : (int) $invoices->sum('total');
        $paid = (int) $invoices->sum(fn (Invoice $invoice): int => $invoice->paidAmount());

        return [
            'due' => $due,
            'paid' => $paid,
            'voucher' => (int) $invoices->sum(fn (Invoice $invoice): int => $invoice->giftVoucherAppliedAmount()),
            'balance' => $due - $paid,
            'status' => match (true) {
                $paid <= 0 => 'Unpaid',
                $paid < $due => 'Partially paid',
                default => 'Paid',
            },
        ];
    }

    public static function paymentStatusColor(string $status): string
    {
        return StatusColor::for(Str::snake(Str::lower($status)));
    }

    public function draftFor(Booking $booking): ?Invoice
    {
        return $booking->invoices()
            ->where('status', 'draft')
            ->whereHas('items', fn ($query) => $query->where('source', self::SOURCE))
            ->latest('id')
            ->first();
    }

    /**
     * Writes the booking's lines and totals onto a draft invoice. A draft left with nothing to
     * bill and no typed line is cancelled, unless it was just asked for.
     */
    private function fill(Invoice $invoice, BookingQuote $quote, int $alreadyInvoiced, bool $keepWhenEmpty = false): void
    {
        $invoice->items()->where('source', self::SOURCE)->delete();

        $typed = (int) $invoice->items()->sum('total');
        $due = max(0, $quote->total - $alreadyInvoiced);
        $charges = $due > 0 || $keepWhenEmpty
            ? array_values(array_filter($quote->lines, fn (array $line): bool => $line['amount'] > 0))
            : [];
        $charged = array_sum(array_column($charges, 'amount'));
        $discount = max(0, $charged - $due);

        foreach ($charges as $line) {
            $invoice->items()->create([
                'source' => self::SOURCE,
                'description' => $line['label'].(filled($line['detail']) ? " ({$line['detail']})" : ''),
                'qty' => 1,
                'unit_price' => $line['amount'],
                'total' => $line['amount'],
            ]);
        }

        if ($charges !== [] && $alreadyInvoiced > 0) {
            $invoice->items()->create([
                'source' => self::SOURCE,
                'description' => 'Less: already invoiced for this booking ('.Money::format($alreadyInvoiced, $invoice->currency).')',
                'qty' => 1,
                'unit_price' => 0,
                'total' => 0,
            ]);
        }

        $invoice->update([
            'amount' => $charged + $typed,
            'discount' => $discount,
            'total' => max(0, $charged + $typed + (int) $invoice->tax - $discount),
            ...($charges === [] && $typed === 0 && ! $keepWhenEmpty ? ['status' => 'cancelled'] : []),
        ]);
    }

    /**
     * The deposit a traveller pays to secure an online booking: an issued invoice for the given
     * share of the booking total, due now. With 100% it is the full invoice instead.
     */
    public function createDeposit(Booking $booking, int $percent): Invoice
    {
        if ($percent >= 100) {
            return $this->createDraft($booking, status: 'issued');
        }

        $quote = app(BookingPricing::class)->recalculate($booking);
        $deposit = (int) round($quote->total * max(1, $percent) / 100);

        return DB::transaction(function () use ($booking, $deposit, $percent, $quote): Invoice {
            $currency = $booking->tenant?->currency ?? 'USD';

            $invoice = Invoice::query()->create([
                'booking_id' => $booking->getKey(),
                'customer_id' => $booking->customer_id,
                'amount' => $deposit,
                'tax' => 0,
                'discount' => 0,
                'total' => $deposit,
                'currency' => $currency,
                'status' => 'issued',
                'due_date' => today(),
            ]);

            $invoice->items()->create([
                'source' => self::SOURCE,
                'description' => "Deposit ({$percent}%) to confirm {$booking->trip_name} — trip total ".Money::format($quote->total, $currency),
                'qty' => 1,
                'unit_price' => $deposit,
                'total' => $deposit,
            ]);

            return $invoice;
        });
    }

    /**
     * Pre-tax value of the booking's invoices that still stand.
     */
    private function alreadyInvoiced(Booking $booking, ?Invoice $except = null): int
    {
        return (int) $booking->invoices()
            ->where('status', '!=', 'cancelled')
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->get(['total', 'tax'])
            ->sum(fn (Invoice $invoice): int => (int) $invoice->total - (int) $invoice->tax);
    }
}
