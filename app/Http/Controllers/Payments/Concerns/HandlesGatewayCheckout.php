<?php

namespace App\Http\Controllers\Payments\Concerns;

use App\Contracts\PaymentGateway;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\InvoicePaymentOptions;
use App\Services\PaymentGateways\BankCharges;
use App\Services\PaymentGateways\HblGateway;
use App\Services\PaymentGateways\PayLaterGateway;
use App\Services\PaymentGateways\PaymentGatewayResolver;
use App\Support\Money;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Shared by the portal's (auth:customer) checkout controller and the public, signed-link checkout
 * controller — both start/confirm a gateway payment identically; only how the invoice is
 * authorized, and where the browser lands afterwards, differs between them.
 */
trait HandlesGatewayCheckout
{
    /**
     * How long a card payment the bank hasn't answered for yet holds its amount back.
     */
    private const PENDING_HOLD_MINUTES = 10;

    /**
     * The amount is always worked out here from the chosen percentage — never taken from the
     * request — and only one checkout for an invoice is started at a time.
     */
    private function startGatewayCheckout(Invoice $invoice, string $gateway, string $backTo, string $returnUrl): RedirectResponse
    {
        $lock = Cache::lock("invoice-checkout:{$invoice->id}", 30);

        if (! $lock->get()) {
            return redirect()->to($backTo)->with('payment_error', 'A payment for this invoice is already being started. Please wait a moment.');
        }

        try {
            return $this->checkout($invoice->refresh(), $gateway, $backTo, $returnUrl);
        } finally {
            $lock->release();
        }
    }

    private function checkout(Invoice $invoice, string $gateway, string $backTo, string $returnUrl): RedirectResponse
    {
        if (! $invoice->isPayable()) {
            return redirect()->to($backTo)->with('payment_error', $invoice->balanceDue() > 0
                ? 'This invoice is not open for payment.'
                : 'This invoice has no outstanding balance.');
        }

        $gatewayInstance = $this->gatewayOrAbort($gateway);

        if (! $gatewayInstance->isEnabledFor($invoice)) {
            return redirect()->to($backTo)->with('payment_error', 'That payment method is not available for this invoice.');
        }

        // Nothing is paid now, so there is no amount to choose or to hold against the bank.
        if ($gatewayInstance instanceof PayLaterGateway) {
            return redirect()->away($gatewayInstance->startCheckout($invoice, $invoice->balanceDue(), $returnUrl));
        }

        $percent = request()->query('percent');
        $amount = app(InvoicePaymentOptions::class)->amountFor($invoice, is_string($percent) ? (int) $percent : null);

        if ($amount === null) {
            return redirect()->to($backTo)->with('payment_error', 'That payment option is not available for this invoice. Please choose another.');
        }

        $held = $this->amountAwaitingBank($invoice);

        if ($held > 0 && $held + $amount > $invoice->refresh()->balanceDue()) {
            return redirect()->to($backTo)->with('payment_error', 'A card payment of '.Money::format($held, $invoice->currency).' is still being confirmed with the bank. Please wait a few minutes before paying again.');
        }

        try {
            $bankCharge = app(BankCharges::class)->quote($invoice->tenant_id, $gateway, $amount)['charge'];
            $url = $gatewayInstance->startCheckout($invoice, $amount, $returnUrl, $bankCharge);
        } catch (RuntimeException|HttpClientException $e) {
            Log::error('Payment checkout failed to start.', ['gateway' => $gateway, 'invoice_id' => $invoice->id, 'message' => $e->getMessage()]);

            return redirect()->to($backTo)->with('payment_error', 'Unable to start the payment. Please try again, or contact us.');
        }

        return redirect()->away($url);
    }

    /**
     * What recent card payments the bank hasn't settled yet would add, after asking it again.
     * That money moves at the bank, so starting a second one is the only chance to stop it.
     */
    private function amountAwaitingBank(Invoice $invoice): int
    {
        $pending = fn () => Payment::query()->withoutGlobalScopes()
            ->where('tenant_id', $invoice->tenant_id)
            ->where('invoice_id', $invoice->id)
            ->where('method', 'hbl')
            ->where('status', 'pending')
            ->where('created_at', '>=', now()->subMinutes(self::PENDING_HOLD_MINUTES));

        foreach ($pending()->pluck('transaction_ref') as $orderNo) {
            try {
                app(HblGateway::class)->syncOrder($invoice, (string) $orderNo);
            } catch (Throwable $e) {
                Log::warning('HBL payment status check failed before a new checkout.', ['invoice_id' => $invoice->id, 'order_no' => $orderNo, 'message' => $e->getMessage()]);
            }
        }

        return (int) $pending()->sum('amount');
    }

    private function gatewayOrAbort(string $gateway): PaymentGateway
    {
        try {
            return app(PaymentGatewayResolver::class)->for($gateway);
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }

    /**
     * Flashes both a plain session key (read directly by the public, non-Filament payment page —
     * see resources/views/payments/public-show.blade.php) and a Filament notification (picked up
     * automatically by the portal panel on its next render, since Notification::send() just pushes
     * onto the session under its own key) — one call covers both destinations this trait serves.
     */
    private function handleGatewayReturn(Request $request, Invoice $invoice, string $gateway, string $backTo): RedirectResponse
    {
        $result = $this->gatewayOrAbort($gateway)->handleReturn($request, $invoice);

        [$sessionKey, $message, $status] = match ($result->status) {
            'completed' => ['payment_success', 'Payment received — thank you!', 'success'],
            'pending' => ['payment_pending', $result->message ?? "We're confirming your payment now.", 'info'],
            'cancelled' => ['payment_error', $result->message ?? 'Payment was cancelled.', 'warning'],
            default => ['payment_error', $result->message ?? 'Payment could not be completed.', 'danger'],
        };

        Notification::make()->title($message)->status($status)->send();

        return redirect()->to($backTo)->with($sessionKey, $message);
    }
}
