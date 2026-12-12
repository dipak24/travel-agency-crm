<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\Scopes\TenantScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:mark-overdue-invoices')]
#[Description('Mark unsettled invoices past their due date as overdue')]
class MarkOverdueInvoices extends Command
{
    /**
     * Runs across every tenant; only the tenant scope is lifted, so deleted invoices stay as they are.
     */
    public function handle(): int
    {
        $count = Invoice::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('status', ['issued', 'partially_paid'])
            ->whereDate('due_date', '<', today())
            ->update(['status' => 'overdue']);

        $this->info("Marked {$count} invoice(s) overdue.");

        return self::SUCCESS;
    }
}
