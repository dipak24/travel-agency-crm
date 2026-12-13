<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\PublicLeadPage;

/**
 * How much of an invoice a customer may pay at once. The payment link, the portal, the checkout
 * itself and the staff screens all ask here, so they can never disagree.
 *
 * An invoice carries its own copy of the options (invoices.payment_options), taken from the
 * agency's Website settings when it leaves draft or a link is made, so a later change to the
 * agency default doesn't alter links already sent. Percentages are of what is still owed.
 */
class InvoicePaymentOptions
{
    public const FULL = 100;

    /**
     * @return array{partial: bool, percents: list<int>, minimum_percent: int, allow_full: bool}
     */
    public function defaultsFor(int $tenantId): array
    {
        $page = PublicLeadPage::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->first() ?? new PublicLeadPage;
        $settings = $page->bookingSettings();

        return $this->normalize([
            'partial' => $settings['partial_payments'],
            'percents' => $settings['payment_options'],
            'minimum_percent' => $settings['deposit_percent'],
            'allow_full' => $settings['allow_full_payment'],
        ]);
    }

    /**
     * @return array{partial: bool, percents: list<int>, minimum_percent: int, allow_full: bool}
     */
    public function configFor(Invoice $invoice): array
    {
        return $invoice->payment_options === null
            ? $this->defaultsFor((int) $invoice->tenant_id)
            : $this->normalize($invoice->payment_options);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{partial: bool, percents: list<int>, minimum_percent: int, allow_full: bool}
     */
    public function normalize(array $config): array
    {
        $percents = array_values(array_unique(array_filter(
            array_map('intval', (array) ($config['percents'] ?? [])),
            fn (int $percent): bool => $percent >= 1 && $percent < self::FULL,
        )));
        sort($percents);

        return [
            'partial' => (bool) ($config['partial'] ?? true),
            'percents' => $percents,
            'minimum_percent' => max(1, min(self::FULL, (int) ($config['minimum_percent'] ?? 1))),
            'allow_full' => (bool) ($config['allow_full'] ?? true),
        ];
    }

    /**
     * Keeps the options the invoice is being paid with, once it can be paid.
     */
    public function freeze(Invoice $invoice): void
    {
        if ($invoice->payment_options === null && ! in_array($invoice->status, ['draft', 'cancelled'], true)) {
            $invoice->update(['payment_options' => $this->defaultsFor((int) $invoice->tenant_id)]);
        }
    }

    /**
     * The percentages on offer: the minimum, every option above it, and the full amount. Without
     * partial payments (and for gift voucher purchases) only the full amount. Switching the full
     * amount off only holds until something is paid, or the invoice could never be cleared.
     *
     * @return list<int>
     */
    public function percentsFor(Invoice $invoice): array
    {
        $config = $this->configFor($invoice);
        $minimum = $config['minimum_percent'];

        if ($invoice->isGiftVoucherPurchase() || ! $config['partial'] || $minimum >= self::FULL) {
            return [self::FULL];
        }

        $partials = [$minimum, ...array_filter($config['percents'], fn (int $percent): bool => $percent > $minimum)];

        return $config['allow_full'] || $invoice->paidAmount() > 0 ? [...$partials, self::FULL] : $partials;
    }

    /**
     * @return list<array{percent: int, amount: int}>
     */
    public function choicesFor(Invoice $invoice): array
    {
        $balance = $invoice->balanceDue();

        if ($balance <= 0) {
            return [];
        }

        return array_map(
            fn (int $percent): array => ['percent' => $percent, 'amount' => $this->share($balance, $percent)],
            $this->percentsFor($invoice),
        );
    }

    /**
     * What choosing this percentage pays now, or null when it isn't offered. No percentage means
     * the full balance.
     */
    public function amountFor(Invoice $invoice, ?int $percent): ?int
    {
        $percent ??= self::FULL;

        foreach ($this->choicesFor($invoice) as $choice) {
            if ($choice['percent'] === $percent) {
                return $choice['amount'];
            }
        }

        return null;
    }

    /**
     * The invoice tax already inside a payment of this amount. It is shown, never added on top.
     */
    public function taxPortion(Invoice $invoice, int $amount): int
    {
        return $invoice->total > 0 ? (int) round($invoice->tax * $amount / $invoice->total) : 0;
    }

    public static function label(int $percent): string
    {
        return $percent >= self::FULL ? 'Pay full amount' : "Pay {$percent}%";
    }

    private function share(int $balance, int $percent): int
    {
        return $percent >= self::FULL ? $balance : max(1, (int) round($balance * $percent / 100));
    }
}
