<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Support\AgencySubdomain;
use App\Support\Money;
use App\Support\PlanFeatures;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Signed, expiring links to the agency's manual payment details page — for one invoice (amount
 * due and payment reference included) or general. Rooted at the agency's subdomain, like
 * InvoicePaymentLinks.
 */
class ManualPaymentLinks
{
    public function url(Tenant $tenant, ?Invoice $invoice = null, int $days = InvoicePaymentLinks::DEFAULT_DAYS): string
    {
        $parameters = ['tenant' => $tenant->getKey(), ...($invoice !== null ? ['invoice' => $invoice->getKey()] : [])];

        return AgencySubdomain::within($tenant, fn (): string => URL::temporarySignedRoute('public.payment-details', $this->expiresAt($days), $parameters));
    }

    public function expiresAt(int $days): Carbon
    {
        return app(InvoicePaymentLinks::class)->expiresAt($days);
    }

    /**
     * Whether there is anything to show: the agency has an active method (matching the invoice's
     * currency), and an invoice, when given, has been issued and still has money owing.
     */
    public function isAvailable(int $tenantId, ?Invoice $invoice = null): bool
    {
        if ($invoice !== null && (in_array($invoice->status, ['draft', 'cancelled'], true) || $invoice->balanceDue() <= 0)) {
            return false;
        }

        return PlanFeatures::allowsTenantId($tenantId, PlanFeatures::MANUAL_PAYMENTS) && TenantPaymentMethod::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->shownToCustomers($invoice?->currency)
            ->exists();
    }

    /**
     * The invoice-specific part of the message to the customer; empty for a general link.
     */
    public function summary(?Invoice $invoice): string
    {
        if ($invoice === null) {
            return '';
        }

        return 'Amount due: '.Money::format($invoice->balanceDue(), $invoice->currency)
            .". Please quote {$invoice->invoice_no} as your payment reference.";
    }

    /**
     * A ready-to-send message for chat apps.
     */
    public function shareMessage(Tenant $tenant, ?Invoice $invoice, string $url, int $days): string
    {
        $summary = $this->summary($invoice);

        return 'Hi, here are our payment details'.($summary !== '' ? ". {$summary}" : '.').' '
            .$url.' — the link is valid until '.$this->expiresAt($days)->format('j M Y').'. '
            ."Thank you, {$tenant->name}.";
    }
}
