<?php

namespace App\Notifications;

use App\Filament\Tenant\Resources\InvoiceResource;
use App\Models\Payment;
use App\Notifications\Concerns\RendersEmailTemplate;
use App\Services\PaymentGateways\PaymentGatewayResolver;
use App\Support\AgencySubdomain;
use App\Support\TransactionalEmailTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the agency a customer paid online, for a trip or for gift vouchers. Sent through
 * App\Services\AgencyAlert.
 */
class PaymentReceived extends Notification
{
    use Queueable, RendersEmailTemplate;

    public function __construct(public Payment $payment) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->payment;
        $invoice = $payment->invoice;
        $booking = $invoice->booking;

        return $this->transactionalMail($payment->tenant_id, TransactionalEmailTypes::PAYMENT_TO_STAFF, [
            'payment_amount' => $this->formatMoney($payment->amount, $payment->currency),
            'payment_method' => app(PaymentGatewayResolver::class)->for($payment->method)->label(),
            'transaction_ref' => $payment->transaction_ref,
            'payment_for' => match (true) {
                $invoice->purpose === 'gift_voucher_purchase' => 'Gift voucher purchase',
                $booking !== null => "{$booking->trip_name} (Booking ID: {$booking->booking_number})",
                default => 'Invoice '.$invoice->invoice_no,
            },
            'invoice_no' => $invoice->invoice_no,
            'balance_due' => $this->formatMoney($invoice->balanceDue(), $invoice->currency),
            'customer_name' => $invoice->customer->full_name ?? $invoice->purchaserName() ?? '—',
            'invoice_url' => AgencySubdomain::within($payment->tenant, fn (): string => InvoiceResource::getUrl('view', ['record' => $invoice], panel: 'tenant')),
        ]);
    }
}
