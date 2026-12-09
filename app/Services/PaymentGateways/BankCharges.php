<?php

namespace App\Services\PaymentGateways;

use App\Contracts\PaymentGateway;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Support\Money;

/**
 * The percentage an agency adds on top of a payment taken through a provider (e.g. 4% for HBL
 * card payments), and the note it shows customers about it. The charge is paid by the customer,
 * kept apart from the amount credited to the invoice (payments.bank_charge_amount) and never
 * refunded.
 */
class BankCharges
{
    /**
     * @return array{charge: int, percent: string, message: ?string}
     */
    public function quote(int $tenantId, string $gateway, int $amount): array
    {
        $settings = TenantPaymentGateway::query()->withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('gateway', $gateway)
            ->first();

        return [
            'charge' => $settings?->bankChargeOn($amount) ?? 0,
            'percent' => $settings?->bankChargeLabel() ?? '0',
            'message' => filled($settings?->customer_message) ? $settings->customer_message : null,
        ];
    }

    /**
     * What a pay button says for this provider, charge included.
     */
    public function payLabel(Invoice $invoice, PaymentGateway $gateway, int $amount): string
    {
        $quote = $this->quote($invoice->tenant_id, $gateway->key(), $amount);

        return 'Pay '.Money::format($amount + $quote['charge'], $invoice->currency).' via '.$gateway->label()
            .($quote['charge'] > 0 ? " (includes {$quote['percent']}% bank charge ".Money::format($quote['charge'], $invoice->currency).')' : '');
    }

    /**
     * The providers the public booking pages need to say something about, before an invoice exists.
     *
     * @return list<array{label: string, percent: float, percentLabel: string, message: ?string}>
     */
    public function bookingNotes(Tenant $tenant): array
    {
        $gateways = app(PaymentGatewayResolver::class)->enabledFor(new Invoice(['tenant_id' => $tenant->getKey()]));
        $notes = [];

        foreach ($gateways as $gateway) {
            $quote = $this->quote($tenant->getKey(), $gateway->key(), 0);

            if ((float) $quote['percent'] > 0 || $quote['message'] !== null) {
                $notes[] = [
                    'label' => $gateway->label(),
                    'percent' => (float) $quote['percent'],
                    'percentLabel' => $quote['percent'],
                    'message' => $quote['message'],
                ];
            }
        }

        return $notes;
    }
}
