<?php

namespace App\Console\Commands;

use App\Services\SpecialDateReminders;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:send-special-date-reminders')]
#[Description('Email agency staff about the customer special dates coming up')]
class SendSpecialDateReminders extends Command
{
    public function handle(SpecialDateReminders $reminders): int
    {
        $count = $reminders->sendDue();

        $this->info("Announced {$count} special date(s).");

        return self::SUCCESS;
    }
}
