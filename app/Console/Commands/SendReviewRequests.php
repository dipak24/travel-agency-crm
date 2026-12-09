<?php

namespace App\Console\Commands;

use App\Services\ReviewRequests;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:send-review-requests')]
#[Description('Email review links to customers whose trips were completed, per each tenant\'s delay')]
class SendReviewRequests extends Command
{
    public function handle(ReviewRequests $requests): int
    {
        $count = $requests->sendDue();

        $this->info("Sent {$count} review request(s).");

        return self::SUCCESS;
    }
}
