<?php
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Services\SaleOrderAndSaleBillSyncService;
use App\Jobs\Pcm\CutoverNotices;
use App\Jobs\Pcm\SendApprovedToFusion;
use App\Jobs\Pcm\SendPendingEmails;
use App\Jobs\Pcm\SendSlaReminders;
use App\Jobs\Pcm\SyncFusionBalances;

/*
|--------------------------------------------------------------------------
| Demo Command
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


/*
|--------------------------------------------------------------------------
| MASTER SYNC
|--------------------------------------------------------------------------
*/

// Branch Master
Schedule::command('sync:branch-master')
    ->dailyAt('06:55')
    ->withoutOverlapping();

// Item Master
// every 15 minutes: only items created or changed since the last run (one small API call)
Schedule::command('sync:item-master')
    ->name('item-master-incremental')
    ->everyFifteenMinutes()
    ->unlessBetween('02:15', '02:45')   // the full run (below) has the table to itself
    ->withoutOverlapping(60);

// full run, only once in a while. Pick ONE of the two:
Schedule::command('sync:item-master --full')                  // weekly, Sunday night
    ->name('item-master-full')
    ->weeklyOn(0, '02:20')
    ->withoutOverlapping(120);

// Scheme Master
Schedule::command('sync:reg-offer')
    ->dailyAt('07:10')
    ->withoutOverlapping();


/*
|--------------------------------------------------------------------------
| POS BRANCH STOCK AUTO SYNC (CRITICAL)
|--------------------------------------------------------------------------
| Syncs stock from WMS → MySQL (branch_stock)
*/

Schedule::command('sync:pos-branch-stock')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->runInBackground();


// Schedule::call(function () {

//     app(SaleOrderAndSaleBillSyncService::class)
//         ->syncPending(20);

// })
// ->name('sale-order-bill-sync')
// ->everyMinute()
// ->withoutOverlapping();
/*
|--------------------------------------------------------------------------
| FAILED SYNC REPORT
|--------------------------------------------------------------------------
*/

Schedule::command('pos:send-failed-sync-report')
    ->everyFifteenMinutes();


/*
|--------------------------------------------------------------------------
| CASHIER BRANCH OTP (MONTHLY)
|--------------------------------------------------------------------------
| Saari active branches ke liye current month ke OTPs. Idempotent hai:
| jis branch ka month already bana hai wahan skip ho jata hai.
*/

Schedule::command('otp:generate-monthly')
    ->hourly()
    ->withoutOverlapping();
    
/*
|--------------------------------------------------------------------------
| SALE BILL ERP SYNC (CRITICAL)
|--------------------------------------------------------------------------
| Syncs sale bills from sl_head → ERP via API
*/

// Normal ERP Sync
Schedule::command('sale-bill:sync --batch=10')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// Auto Recovery
Schedule::command('sale-bill:tender-mismatch-payload --push --auto-receipt')
    ->everyTwoMinutes()
    ->withoutOverlapping(15)
    ->runInBackground();


/*
|--------------------------------------------------------------------------
| PCM (PETTY CASH)
|--------------------------------------------------------------------------
*/

// I1 + I3: posting status and store balances from Fusion, every morning.
Schedule::job(new SyncFusionBalances)
    ->dailyAt(config('pcm.schedule.balance_sync'))
    ->withoutOverlapping();

// I2 + I4: send portal-approved lines and balance returns to Fusion.
Schedule::job(new SendApprovedToFusion)
    ->everyThirtyMinutes()
    ->withoutOverlapping();

// SLA reminders and escalation to seniors.
Schedule::job(new SendSlaReminders)
    ->dailyAt(config('pcm.schedule.sla_reminder'));

// Month-end cut-over notices and next-period calendar.
Schedule::job(new CutoverNotices)
    ->dailyAt(config('pcm.schedule.cutover_notice'));

// Email out PCM notifications.
Schedule::job(new SendPendingEmails)
    ->everyFiveMinutes()
    ->withoutOverlapping();