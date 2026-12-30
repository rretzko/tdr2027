<?php

use App\Console\Commands\CompleteReplacementTransfers;
use App\Console\Commands\ExpireAbandonedPaymentTransactions;
use App\Console\Commands\NotifyExpiringTeacherAccessWindows;
use App\Console\Commands\SendDirectorWeeklyUpdateEmails;
use App\Console\Commands\SendDuePlatformInvoices;
use App\Console\Commands\SendMondayMorningScorecardEmails;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// vapor.yml enables the scheduler in production only (staging: false) — see
// ExpireAbandonedPaymentTransactions's own docblock for why this exists.
Schedule::command(ExpireAbandonedPaymentTransactions::class)->hourly();
Schedule::command(NotifyExpiringTeacherAccessWindows::class)->daily();

// A replaced teacher's students move ReplacementTransferNotice::WAITING_DAYS
// after they're emailed, unless they object. Hourly so a transfer lands
// within the hour of its stated date.
Schedule::command(CompleteReplacementTransfers::class)->hourly()->withoutOverlapping();

// Platform invoices go out 24h after Close Audition. A pending row + this
// poll replaces a delayed job, since SQS on Vapor caps delay at 15 minutes
// (docs/plans/close-audition-invoice.md).
Schedule::command(SendDuePlatformInvoices::class)->everyFifteenMinutes()->withoutOverlapping();

// Storage timezone is UTC (config/app.php); this fires at 7:30am America/New_York
// wall-clock time every Monday regardless of DST, per config/app.php's
// display_timezone convention.
Schedule::command(SendMondayMorningScorecardEmails::class)
    ->weeklyOn(1, '7:30')
    ->timezone('America/New_York');

// Same America/New_York wall-clock convention as the Monday scorecard above.
Schedule::command(SendDirectorWeeklyUpdateEmails::class)
    ->weeklyOn(3, '8:00')
    ->timezone('America/New_York');
