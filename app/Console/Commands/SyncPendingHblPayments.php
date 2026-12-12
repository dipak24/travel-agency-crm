<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Payment;
use App\Services\PaymentGateways\HblGateway;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('app:sync-pending-hbl-payments')]
#[Description('Ask HBL what became of card payments still waiting for an answer')]
class SyncPendingHblPayments extends Command
{
    /**
     * The customer may close the tab and the bank's notification may never arrive, so recent
     * pending attempts are checked here too. Runs across every tenant.
     */
    public function handle(HblGateway $hbl): int
    {
        $pending = Payment::query()->withoutGlobalScopes()
            ->where('method', 'hbl')
            ->where('status', 'pending')
            ->whereBetween('created_at', [now()->subDays(3), now()->subMinutes(2)])
            ->get();

        foreach ($pending as $payment) {
            $invoice = Invoice::query()->withoutGlobalScopes()->find($payment->invoice_id);

            if ($invoice === null || blank($payment->transaction_ref)) {
                continue;
            }

            try {
                $hbl->syncOrder($invoice, $payment->transaction_ref);
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info("Checked {$pending->count()} pending HBL payment(s).");

        return self::SUCCESS;
    }
}
