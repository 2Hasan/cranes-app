<?php

use App\Services\CallSigns;
use App\Services\LeaveLedger;
use App\Services\LeaveRequests;
use App\Services\MaintenanceAlerts;
use App\Services\TirePoints;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('alerts:maintenance-digest', function (MaintenanceAlerts $alerts) {
    $notified = $alerts->sendDailyDigest();

    $this->info("Digest sent to {$notified} user(s).");
})->purpose('Send each user a push-notification summary of maintenance and faults');

// Runs every morning in the app's timezone (APP_TIMEZONE).
Schedule::command('alerts:maintenance-digest')->dailyAt('07:00');

Artisan::command('call-signs:commit', function (CallSigns $callSigns) {
    $counted = $callSigns->commitWorked(now()->toImmutable());

    $this->info("Committed {$counted} worked shift(s).");
})->purpose('Use up the call signs of shifts that have ended');

// A worked shift is counted once it ends, so checking every quarter hour is enough.
Schedule::command('call-signs:commit')->everyFifteenMinutes();

Artisan::command('leave:mark-taken', function (LeaveRequests $leaves) {
    $changed = $leaves->markTakenDue(now()->toImmutable());

    $this->info("{$changed} leave(s) marked as taken.");
})->purpose('Mark approved leaves whose last day has passed as taken');

Schedule::command('leave:mark-taken')->dailyAt('00:30');

Artisan::command('leave:accrue-annual', function (LeaveLedger $ledger) {
    $credited = $ledger->accrueYearForAll($ledger->leaveYear(now()->toImmutable()));

    $this->info("Annual leave credited to {$credited} employee(s).");
})->purpose('Credit each active employee the annual leave of the current leave year, once');

// Early in the day, so the year's entitlement is in place before the day's leave decisions.
Schedule::command('leave:accrue-annual')->dailyAt('00:20');

Artisan::command('points:sync-tires', function (TirePoints $points) {
    $processed = $points->syncAll();

    $this->info("Checked {$processed} tire transfer(s) and return(s). Missing points were added; existing ones were not doubled.");
})->purpose('Safety net: makes sure every tire transfer and return has its points entries, once');

Schedule::command('points:sync-tires')->dailyAt('01:00');

// Daily backup of the database and private files, then pruning old ones (retention is set in config/backup.php).
Schedule::command('backup:run')->dailyAt('02:00');
Schedule::command('backup:clean')->dailyAt('02:30');
