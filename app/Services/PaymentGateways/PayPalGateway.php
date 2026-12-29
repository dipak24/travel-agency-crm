<?php

namespace App\Services\PaymentGateways;

use App\Contracts\PaymentGateway;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\AgencyAlert;
use App\Services\PaymentGateways\Concerns\ResolvesTenantCredentials;
use App\Support\PaymentReturnResult;
use App\Support\PlanFeatures;
use App\Support\TenantContext;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class PayPalGateway implements PaymentGateway
{
    use ResolvesTenantCredentials;

    public function key(): string
    {
        return 'paypal';
    }

    public function label(): string
    {
        return 'PayPal';
    }

    public function isEnabledFor(Invoice $invoice): bool
    {
        if (! PlanFeatures::allows(Tenant::query()->find($invoice->tenant_id), PlanFeatures::ONLINE_PAYMENTS)) {
            return false;
        }

        $settings = $this->settingsFor($invoice);

        if (! $settings?->enabled) {
            return false;
        }

        foreach (self::requiredCredentialKeys() as $field) {
            if (blank($settings->credentials[$field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    public static function requiredCredentialKeys(): array
    {
        return ['client_id', 'client_secret'];
    }

    public function startCheckout(Invoice $invoice, int $amount, string $returnUrl, int $bankCharge = 0): string
    {
        $credentials = $this->credentialsFor($invoice);

        $order = $this->api($credentials)->post('/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'custom_id' => $bankCharge > 0 ? "{$invoice->id}:{$bankCharge}" : (string) $invoice->id,
                'amount' => [
                    'currency_code' => $invoice->currency,
                    'value' => $this->toMajorUnits($amount + $bankCharge),
                ],
            ]],
            'application_context' => [
                'return_url' => $returnUrl,
                // Marked, because PayPal sends a cancel back with the same order token.
                'cancel_url' => $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'paypal_cancel=1',
            ],
        ])->throw()->json();

        $approveUrl = collect($order['links'] ?? [])->firstWhere('rel', 'approve')['href'] ?? null;

        if (! $approveUrl) {
            throw new RuntimeException('PayPal did not return an approval link.');
        }

        return $approveUrl;
    }

    public function handleReturn(Request $request, Invoice $invoice): PaymentReturnResult
    {
        if ($request->boolean('paypal_cancel')) {
            return new PaymentReturnResult('cancelled', message: 'The payment was cancelled. No money was taken.');
        }

        $orderId = $request->query('token');

        if (! is_string($orderId) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $orderId) !== 1) {
            return new PaymentReturnResult('failed', message: 'Missing PayPal order token on return.');
        }

        $credentials = $this->credentialsFor($invoice);
        $failed = fn (string $message): PaymentReturnResult => new PaymentReturnResult('failed', message: $message);
        $unconfirmed = 'PayPal could not confirm this payment. Check the invoice before trying again.';

        try {
            $order = $this->api($credentials)->get("/v2/checkout/orders/{$orderId}")->throw()->json();
            $customId = $order['purchase_units'][0]['custom_id'] ?? null;
            $ordered = $order['purchase_units'][0]['amount']['value'] ?? null;
            $paidInvoice = $this->invoiceFor($invoice, $customId);

            if ($paidInvoice === null) {
                Log::error('PayPal order was raised for an unknown invoice.', ['invoice_id' => $invoice->id, 'order_id' => $orderId, 'custom_id' => $customId]);

                return $failed('We could not match this payment to an invoice. Please contact us.');
            }

            // One capture per invoice at a time, so the balance checked is the balance paid into.
            return Cache::lock("invoice-capture:{$paidInvoice->id}", 30)->block(10, function () use ($order, $orderId, $ordered, $customId, $paidInvoice, $credentials, $failed, $unconfirmed): PaymentReturnResult {
                $capture = $order;

                // A reload of the return page finds the order already captured: record, don't take again.
                if (($order['status'] ?? null) !== 'COMPLETED') {
                    if ($ordered === null) {
                        return $failed($unconfirmed);
                    }

                    $amount = (int) round(((float) $ordered) * 100) - $this->bankChargeFrom($customId);

                    if ($amount > $paidInvoice->refresh()->balanceDue() || in_array($paidInvoice->status, ['draft', 'cancelled'], true)) {
                        return $failed('This payment is more than what is still owed on the invoice, so it was not taken.');
                    }

                    $capture = $this->api($credentials)->post("/v2/checkout/orders/{$orderId}/capture")->throw()->json();
                }

                $captureUnit = $capture['purchase_units'][0]['payments']['captures'][0] ?? null;

                if (! $captureUnit || ($capture['status'] ?? null) !== 'COMPLETED') {
                    return $failed('PayPal payment was not completed.');
                }

                // A capture PayPal is still reviewing isn't money yet; its webhook records it later.
                $captureStatus = $captureUnit['status'] ?? 'COMPLETED';

                if ($captureStatus === 'PENDING') {
                    return new PaymentReturnResult('pending', message: 'PayPal is still processing your payment — it will show on the invoice once it clears.');
                }

                if ($captureStatus !== 'COMPLETED') {
                    return $failed('PayPal payment was not completed.');
                }

                return new PaymentReturnResult('completed', $this->recordPayment(
                    $paidInvoice,
                    $captureUnit['id'],
                    (int) round(((float) $captureUnit['amount']['value']) * 100),
                    $captureUnit['amount']['currency_code'],
                    $this->bankChargeFrom($customId),
                ));
            });
        } catch (RuntimeException|HttpClientException|LockTimeoutException $e) {
            Log::warning('PayPal capture failed.', ['invoice_id' => $invoice->id, 'order_id' => $orderId, 'message' => $e->getMessage()]);

            return $failed($unconfirmed);
        }
    }

    public function handleWebhook(Request $request, Invoice $invoice): ?Payment
    {
        $credentials = $this->credentialsFor($invoice);

        if (! $this->verifySignature($request, $credentials)) {
            throw new RuntimeException('PayPal webhook signature verification failed.');
        }

        $event = $request->json()->all();

        if (($event['event_type'] ?? null) !== 'PAYMENT.CAPTURE.COMPLETED') {
            return null;
        }

        $resource = $event['resource'] ?? [];

        if (explode(':', (string) ($resource['custom_id'] ?? ''))[0] !== (string) $invoice->id) {
            Log::warning('PayPal webhook custom_id did not match the route invoice.', [
                'invoice_id' => $invoice->id,
                'custom_id' => $resource['custom_id'] ?? null,
            ]);

            return null;
        }

        return app(TenantContext::class)->wrap($invoice->tenant, fn (): Payment => $this->recordPayment(
            $invoice,
            $resource['id'],
            (int) round(((float) $resource['amount']['value']) * 100),
            $resource['amount']['currency_code'],
            $this->bankChargeFrom($resource['custom_id'] ?? null),
        ));
    }

    public function refund(Payment $payment, ?int $amount = null): Payment
    {
        $amount ??= $payment->amount;
        $invoice = $payment->invoice()->withoutGlobalScopes()->firstOrFail();
        $credentials = $this->credentialsFor($invoice);

        $refund = $this->api($credentials)->post("/v2/payments/captures/{$payment->transaction_ref}/refund", [
            'amount' => [
                'value' => $this->toMajorUnits($amount),
                'currency_code' => $payment->currency,
            ],
        ])->throw()->json();

        return $payment->invoice->payments()->create([
            'tenant_id' => $payment->tenant_id,
            'amount' => $amount,
            'currency' => $payment->currency,
            'method' => 'paypal',
            'type' => 'refund',
            'status' => 'completed',
            'transaction_ref' => $refund['id'] ?? ('refund-'.$payment->transaction_ref),
            'paid_at' => now(),
        ]);
    }

    /**
     * The invoice named in the order's custom_id (`{invoice}:{bank charge}`) within the same
     * agency, so an order raised for one invoice can't be used to mark another one paid.
     */
    private function invoiceFor(Invoice $invoice, ?string $customId): ?Invoice
    {
        $invoiceId = explode(':', (string) $customId)[0];

        if ($invoiceId === '' || $invoiceId === (string) $invoice->id) {
            return $invoice;
        }

        return ctype_digit($invoiceId)
            ? Invoice::withoutGlobalScopes()->where('tenant_id', $invoice->tenant_id)->find((int) $invoiceId)
            : null;
    }

    private function bankChargeFrom(?string $customId): int
    {
        return (int) (explode(':', (string) $customId)[1] ?? 0);
    }

    /**
     * $charged is what PayPal took, bank charge included.
     */
    private function recordPayment(Invoice $invoice, string $captureId, int $charged, string $currency, int $bankCharge): Payment
    {
        $payment = Payment::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $invoice->tenant_id, 'transaction_ref' => $captureId],
            [
                'invoice_id' => $invoice->id,
                'amount' => max(0, $charged - $bankCharge),
                'bank_charge_amount' => $bankCharge,
                'currency' => $currency,
                'method' => 'paypal',
                'type' => 'installment',
                'status' => 'completed',
                'paid_at' => now(),
            ],
        );

        if ($payment->wasRecentlyCreated) {
            app(AgencyAlert::class)->payment($payment);
        }

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function verifySignature(Request $request, array $credentials): bool
    {
        $webhookId = $credentials['webhook_id'] ?? null;

        if (! $webhookId) {
            return false;
        }

        $response = $this->api($credentials)->post('/v1/notifications/verify-webhook-signature', [
            'transmission_id' => $request->header('Paypal-Transmission-Id'),
            'transmission_time' => $request->header('Paypal-Transmission-Time'),
            'cert_url' => $request->header('Paypal-Cert-Url'),
            'auth_algo' => $request->header('Paypal-Auth-Algo'),
            'transmission_sig' => $request->header('Paypal-Transmission-Sig'),
            'webhook_id' => $webhookId,
            'webhook_event' => $request->json()->all(),
        ]);

        return $response->successful() && $response->json('verification_status') === 'SUCCESS';
    }

    private function toMajorUnits(int $minorUnits): string
    {
        return number_format($minorUnits / 100, 2, '.', '');
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function api(array $credentials): PendingRequest
    {
        $baseUrl = $this->baseUrl($credentials);

        return Http::baseUrl($baseUrl)
            ->withToken($this->accessToken($credentials, $baseUrl))
            ->acceptJson();
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function accessToken(array $credentials, string $baseUrl): string
    {
        return Http::asForm()
            ->withBasicAuth($credentials['client_id'] ?? '', $credentials['client_secret'] ?? '')
            ->baseUrl($baseUrl)
            ->post('/v1/oauth2/token', ['grant_type' => 'client_credentials'])
            ->throw()
            ->json('access_token');
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private function baseUrl(array $credentials): string
    {
        return ($credentials['mode'] ?? 'sandbox') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }
}
