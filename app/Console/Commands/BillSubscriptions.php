<?php

namespace App\Console\Commands;

use App\Services\SubscriptionBilling;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:bill-subscriptions')]
#[Description('Draft the recurring invoices for company plans whose next billing date has passed')]
class BillSubscriptions extends Command
{
    public function handle(SubscriptionBilling $billing): int
    {
        $count = $billing->billDue();

        $this->info("Created {$count} draft invoice(s).");

        return self::SUCCESS;
    }
}
