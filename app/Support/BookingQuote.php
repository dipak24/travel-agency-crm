<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * The priced breakdown of one booking, produced by App\Services\BookingPricing. All amounts are in
 * cents. `lines` is the ordered, human-readable breakdown shown to CST and customers.
 */
final readonly class BookingQuote
{
    /**
     * @param  array<int, array{kind: string, label: string, detail: ?string, amount: int}>  $lines
     */
    public function __construct(
        public int $perPersonPrice,
        public int $pax,
        public int $days,
        public int $baseAmount,
        public ?int $groupDiscountTierId,
        public int $groupDiscountAmount,
        public int $inclusionsAdjustment,
        public int $addonsAmount,
        public int $surchargeAmount,
        public int $staffDiscountAmount,
        public int $promoDiscountAmount,
        public int $total,
        public array $lines,
    ) {}

    /**
     * The price summary as it is shown everywhere (booking, portal, invoice and PDF).
     *
     * @return list<array{label: string, detail: ?string, value: string, strong: bool, saving: bool}>
     */
    public function rows(string $currency): array
    {
        $row = fn (string $label, string $value, ?string $detail = null, bool $strong = false, bool $saving = false): array => compact('label', 'detail', 'value', 'strong', 'saving');
        $money = fn (int $amount): string => ($amount < 0 ? '− ' : '').Money::format(abs($amount), $currency);

        $rows = [
            $row($this->lines[0]['label'].' (per person)', $money($this->perPersonPrice)),
            $row('Travellers', (string) $this->pax),
            $row('Subtotal', $money($this->baseAmount), strong: true),
        ];

        foreach (array_slice($this->lines, 1) as $line) {
            $rows[] = $row($line['label'], $money($line['amount']), $line['detail'], saving: $line['amount'] < 0);

            if ($line['kind'] === 'discount') {
                $rows[] = $row('Price after group discount', $money($this->baseAmount - $this->groupDiscountAmount));
            }
        }

        $rows[] = $row('Final amount', $money($this->total), strong: true);

        return $rows;
    }

    public function toHtml(string $currency): HtmlString
    {
        return self::rowsToHtml($this->rows($currency));
    }

    /**
     * @param  list<array{label: string, detail: ?string, value: string, strong: bool, saving: bool}>  $rows
     */
    public static function rowsToHtml(array $rows): HtmlString
    {
        $html = collect($rows)->map(fn (array $row): string => sprintf(
            '<tr class="%s"><td>%s%s</td><td class="%s">%s</td></tr>',
            $row['strong'] ? 'bk-strong' : '',
            e($row['label']),
            filled($row['detail']) ? '<div class="bk-muted">'.e($row['detail']).'</div>' : '',
            $row['saving'] ? 'bk-saving' : '',
            e($row['value']),
        ))->implode('');

        return new HtmlString('<table class="bk-quote">'.$html.'</table>');
    }

    /**
     * The booking columns this quote writes.
     *
     * @return array<string, int|null>
     */
    public function toBookingAttributes(): array
    {
        return [
            'per_person_price' => $this->perPersonPrice,
            'base_amount' => $this->baseAmount,
            'group_discount_tier_id' => $this->groupDiscountTierId,
            'group_discount_amount' => $this->groupDiscountAmount,
            'inclusions_adjustment' => $this->inclusionsAdjustment,
            'addons_amount' => $this->addonsAmount,
            'surcharge_amount' => $this->surchargeAmount,
            'staff_discount_amount' => $this->staffDiscountAmount,
            'promo_discount_amount' => $this->promoDiscountAmount,
            'total_amount' => $this->total,
        ];
    }
}
