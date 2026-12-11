<?php

use App\Console\Commands\BillSubscriptions;
use App\Console\Commands\ExpireGiftVouchers;
use App\Console\Commands\SendBookingReminders;
use App\Console\Commands\SendReviewRequests;
use App\Console\Commands\SendScheduledCampaigns;
use App\Console\Commands\SendSpecialDateReminders;
use App\Models\Activity;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(ExpireGiftVouchers::class)->daily();
Schedule::command(BillSubscriptions::class)->dailyAt('02:00')->withoutOverlapping();
Schedule::command(SendBookingReminders::class)->dailyAt('08:00')->withoutOverlapping();
Schedule::command(SendSpecialDateReminders::class)->dailyAt('08:00')->withoutOverlapping();
Schedule::command(SendReviewRequests::class)->everyFifteenMinutes()->withoutOverlapping();
Schedule::command(SendScheduledCampaigns::class)->everyMinute()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [Activity::class]])->daily();
