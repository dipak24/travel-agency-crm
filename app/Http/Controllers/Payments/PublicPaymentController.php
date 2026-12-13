<?php

namespace App\Http\Controllers\Payments;

use App\Contracts\PaymentGateway;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Payments\Concerns\HandlesGatewayCheckout;
use App\Models\Invoice;
use App\Models\Scopes\TenantScope;
use App\Services\InvoiceGiftVoucherRedemption;
use App\Services\InvoicePaymentLinks;
use App\Services\InvoicePaymentOptions;
use App\Services\InvoicePromoRedemption;
use App\Services\PaymentGateways\BankCharges;
use App\Services\PaymentGateways\PayLaterGateway;
use App\Services\PaymentGateways\PaymentGatewayResolver;
use App\Support\PublicSite;
use App\Support\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use LogicException;

/**
 * The public, no-login "pay this invoice" flow reachable via a signed link (see
 * App\Filament\Tenant\Resources\InvoiceResource's "Send payment link" action). `show`/`start` are
 * behind Laravel's signed-URL middleware — unguessable and tamper-proof without a login. `return`
 * can't be signed, because gateways add their own query values to it; it carries a `key` for its
 * invoice instead. Without it, anyone could walk invoice ids and be handed a signed link to each.
 * The actual money-moving step is verified server-to-server, not by trusting this hit.
 */
class PublicPaymentController extends Controller
{
    use HandlesGatewayCheckout;

    public function show(Request $request, int $invoice): View
    {
        $invoiceModel = $this->findInvoice($invoice);
        abort_if($invoiceModel->status === 'draft', 404);

        return app(TenantContext::class)->wrap($invoiceModel->tenant, function () use ($request, $invoiceModel): View {
            $invoiceModel->loadMissing(['tenant', 'customer', 'items', 'booking.package', 'booking.fixedDeparture']);
            $tenant = $invoiceModel->tenant;
            $linkExpiresAt = $request->filled('expires') ? Carbon::createFromTimestamp((int) $request->query('expires'), $tenant?->timezone ?: config('app.timezone')) : null;
            $resolver = app(PaymentGatewayResolver::class);
            $gateways = $request->boolean('pay_later') ? $resolver->enabledFor($invoiceModel) : $resolver->payNowFor($invoiceModel);
            $options = app(InvoicePaymentOptions::class);
            $choices = $invoiceModel->isPayable() ? $options->choicesFor($invoiceModel) : [];

            return view('payments.public-show', [
                'invoice' => $invoiceModel,
                'tenant' => $tenant,
                'booking' => $invoiceModel->booking,
                'logoUrl' => filled($tenant?->logo) ? Storage::disk('public')->url($tenant->logo) : null,
                'accentColor' => preg_match('/^#[0-9a-fA-F]{3,8}$/', (string) $tenant?->primary_color) ? $tenant->primary_color : '#111827',
                'payments' => $invoiceModel->payments()->whereIn('status', ['completed', 'pending'])->oldest()->oldest('id')->get(),
                'paidAmount' => $invoiceModel->paidAmount(),
                'balanceDue' => $invoiceModel->balanceDue(),
                'linkExpiresAt' => $linkExpiresAt,
                'gateways' => $gateways,
                'choices' => $choices,
                'panels' => $this->paymentPanels($invoiceModel, $choices, $gateways),
                'codeKinds' => $codeKinds = $this->codeKinds($invoiceModel),
                'codeUrl' => $choices === [] || $codeKinds === [] ? null : URL::temporarySignedRoute(
                    'public.pay.code',
                    $linkExpiresAt ?? now()->addDays(InvoicePaymentLinks::DEFAULT_DAYS),
                    ['invoice' => $invoiceModel->id, ...($request->boolean('pay_later') ? ['pay_later' => 1] : [])],
                ),
                'refundPolicy' => PublicSite::refundPolicy($tenant),
                'termsUrl' => PublicSite::termsUrl($tenant),
            ]);
        });
    }

    /**
     * The codes the customer can still enter: each kind only once.
     *
     * @return array<string, string>
     */
    private function codeKinds(Invoice $invoice): array
    {
        if ($invoice->isGiftVoucherPurchase()) {
            return [];
        }

        return [
            ...($invoice->hasPromoCode() ? [] : ['promo' => 'Promo code']),
            ...($invoice->hasGiftVoucher() ? [] : ['voucher' => 'Gift card code']),
        ];
    }

    /**
     * A promo code or gift card typed on the payment page.
     */
    public function applyCode(Request $request, int $invoice): RedirectResponse
    {
        $invoiceModel = $this->findInvoice($invoice);
        $backTo = URL::temporarySignedRoute(
            'public.pay.show',
            $request->filled('expires') ? Carbon::createFromTimestamp((int) $request->query('expires')) : now()->addDays(InvoicePaymentLinks::DEFAULT_DAYS),
            ['invoice' => $invoiceModel->id, ...($request->boolean('pay_later') ? ['pay_later' => 1] : [])],
        );

        $data = $request->validate([
            'kind' => ['required', 'in:promo,voucher'],
            'code' => ['required', 'string', 'max:50'],
        ]);

        return app(TenantContext::class)->wrap($invoiceModel->tenant, function () use ($invoiceModel, $data, $backTo): RedirectResponse {
            if (! $invoiceModel->isPayable()) {
                return redirect()->to($backTo)->with('payment_error', 'This invoice is not open for payment.');
            }

            try {
                if ($data['kind'] === 'promo') {
                    app(InvoicePromoRedemption::class)->apply($invoiceModel, $data['code']);
                } else {
                    app(InvoiceGiftVoucherRedemption::class)->redeem($invoiceModel, $data['code']);
                }
            } catch (LogicException $exception) {
                return redirect()->to($backTo)->with('payment_error', $exception->getMessage());
            }

            $message = $data['kind'] === 'promo' ? 'Promo code applied.' : 'Gift card applied.';

            // A code covering the whole balance settles the invoice, with nothing left to proceed with.
            if ($invoiceModel->refresh()->status === 'paid') {
                $message .= ' Your payment is confirmed — there is nothing more to pay.';
            }

            return redirect()->to($backTo)->with('payment_success', $message);
        });
    }

    /**
     * One ready-worked summary per percentage and payment method: the page only shows the chosen
     * one, so no amount is ever calculated in the browser. Pay Later pays nothing now, so it has a
     * single summary of the whole balance, whatever the percentage options are.
     *
     * @param  list<array{percent: int, amount: int}>  $choices
     * @param  list<PaymentGateway>  $gateways
     * @return list<array{percent: int, gateway: string, amount: int, tax: int, charge: int, chargePercent: string, message: ?string, label: ?string, url: ?string}>
     */
    private function paymentPanels(Invoice $invoice, array $choices, array $gateways): array
    {
        $charges = app(BankCharges::class);
        $options = app(InvoicePaymentOptions::class);
        $panels = [];

        foreach ($gateways === [] ? [null] : $gateways as $gateway) {
            $isPayLater = $gateway instanceof PayLaterGateway;
            $gatewayChoices = $isPayLater && $choices !== []
                ? [['percent' => InvoicePaymentOptions::FULL, 'amount' => $invoice->balanceDue()]]
                : $choices;

            foreach ($gatewayChoices as $choice) {
                $quote = $gateway === null || $isPayLater
                    ? ['charge' => 0, 'percent' => '0', 'message' => $isPayLater ? $charges->quote($invoice->tenant_id, $gateway->key(), 0)['message'] : null]
                    : $charges->quote($invoice->tenant_id, $gateway->key(), $choice['amount']);

                $panels[] = [
                    'percent' => $choice['percent'],
                    'gateway' => $gateway?->key() ?? '',
                    'amount' => $choice['amount'],
                    'tax' => $options->taxPortion($invoice, $choice['amount']),
                    'charge' => $quote['charge'],
                    'chargePercent' => $quote['percent'],
                    'message' => $quote['message'],
                    'label' => match (true) {
                        $gateway === null => null,
                        $isPayLater => 'Continue with Pay Later',
                        default => $charges->payLabel($invoice, $gateway, $choice['amount']),
                    },
                    'url' => $gateway === null ? null : URL::temporarySignedRoute('public.pay.start', now()->addMinutes(30), [
                        'gateway' => $gateway->key(),
                        'invoice' => $invoice->id,
                        ...($isPayLater ? [] : ['percent' => $choice['percent']]),
                    ]),
                ];
            }
        }

        return $panels;
    }

    public function start(Request $request, string $gateway, int $invoice): RedirectResponse
    {
        $invoiceModel = $this->findInvoice($invoice);
        $returnUrl = route('public.pay.return', [
            'gateway' => $gateway,
            'invoice' => $invoiceModel->id,
            'key' => self::returnKey($invoiceModel->id),
        ]);

        return app(TenantContext::class)->wrap(
            $invoiceModel->tenant,
            fn (): RedirectResponse => $this->startGatewayCheckout($invoiceModel, $gateway, $this->backTo($invoiceModel), $returnUrl),
        );
    }

    public function return(Request $request, string $gateway, int $invoice): RedirectResponse
    {
        $key = $request->query('key');
        abort_unless(is_string($key) && hash_equals(self::returnKey($invoice), $key), 403);

        $invoiceModel = $this->findInvoice($invoice);

        return app(TenantContext::class)->wrap(
            $invoiceModel->tenant,
            fn (): RedirectResponse => $this->handleGatewayReturn($request, $invoiceModel, $gateway, $this->backTo($invoiceModel)),
        );
    }

    public static function returnKey(int $invoiceId): string
    {
        return hash_hmac('sha256', "payment-return|{$invoiceId}", (string) config('app.key'));
    }

    private function findInvoice(int $invoiceId): Invoice
    {
        // Only the tenant scope is lifted: a deleted invoice stays unpayable.
        return Invoice::query()->withoutGlobalScope(TenantScope::class)->findOrFail($invoiceId);
    }

    /**
     * A fresh signed URL back to the public show page — never reuse the query string of the
     * request that got us here, since `show` itself requires a valid signature.
     */
    private function backTo(Invoice $invoice): string
    {
        return URL::temporarySignedRoute('public.pay.show', now()->addDays(14), ['invoice' => $invoice->id]);
    }
}
