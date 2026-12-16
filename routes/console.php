<?php

use App\Console\Commands\CheckDueMaintenanceCommand;
use App\Console\Commands\SendOverdueMaintenanceTaskNotifications;
use App\Console\Commands\SyncGoogleWorkOrderReplies;
use App\Console\Commands\SyncInspections;
use App\Jobs\ProcessDueDateChecks;
use App\Models\Activity;
use App\Models\AimsInspectionLog;
use App\Models\MaintenanceInspectionLog;
use App\Models\RfidRawLog;
use App\Models\RfidScannerStatusLog;
use App\Services\Inspections\InspectionSyncRunner;
use App\Support\InspectionSyncSettings;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::job(new ProcessDueDateChecks)
//     ->everyMinute()         // runs every minute, job itself filters by clt_schedule_time
//     ->withoutOverlapping()
//     ->onFailure(function () {
//         Log::error('[DueDateChecks] Job failed');
//     });

// Schedule::command(SendOverdueMaintenanceTaskNotifications::class)
//     ->daily()
//     ->withoutOverlapping();

Schedule::command(SyncGoogleWorkOrderReplies::class)
    ->everyMinute()
    ->withoutOverlapping();

// Maintenance inspections: every inspection in the AppSheet sheet, open or closed, is added or updated every minute
// (technician results, submit, verifier decision). EMS reads the sheet; nothing calls into EMS (no inbound ports).
Schedule::command(SyncInspections::class, ['--only' => InspectionSyncRunner::MAINTENANCE])
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

// Inspections created or cancelled in EMS are sent to AppSheet at once by a queued job; this retries the ones that
// failed (AppSheet or network down) or whose job was lost. Does nothing until APPSHEET_PUSH_ENABLED=true.
Schedule::command('inspections:push-pending')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->onOneServer();

// EMS users and their roles are sent to the AppSheet users / roles / user_role tabs when they change; the whole list is
// also compared every APPSHEET_MEMBERS_SYNC_MINUTES (1 to 60, default 2), which takes roles from people deleted or
// deactivated in EMS and repairs failed sends. Does nothing until APPSHEET_PUSH_ENABLED=true.
Schedule::command('appsheet:push-members')
    ->cron('*/'.config('services.appsheet.members_sync_minutes').' * * * *')
    ->withoutOverlapping(10)
    ->onOneServer();

// Lessees are sent to the AppSheet lessees tab when they change; this also picks up lessees added in AppSheet and
// repairs failed sends. APPSHEET_LESSEES_SYNC_MINUTES sets how often (1 to 60, default 2). Does nothing until
// APPSHEET_PUSH_ENABLED=true.
Schedule::command('lessees:sync')
    ->cron('*/'.config('services.appsheet.lessees_sync_minutes').' * * * *')
    ->withoutOverlapping(10)
    ->onOneServer();

// Closed AIMS inspections are copied once a day, at the time set on its sync manager page (default 01:15).
Schedule::command(SyncInspections::class, ['--only' => InspectionSyncRunner::AIMS])
    ->dailyAt(InspectionSyncSettings::time(InspectionSyncRunner::AIMS))
    ->withoutOverlapping();

// Keep the "equipments" tab of the AppSheet spreadsheet the same as the equipment in EMS.
// Off until EQUIPMENT_SHEET_SYNC_ENABLED=true; EQUIPMENT_SHEET_SYNC_MINUTES sets how often it checks (1 to 60, default 1).
// --if-changed: nothing is sent to Google while EMS is unchanged, except one full comparison every
// EQUIPMENT_SHEET_REPAIR_MINUTES (default 60), which puts right anything edited by hand in the sheet.
Schedule::command('equipments:sync-sheet', ['--execute', '--if-changed'])
    ->cron('*/'.config('services.google.equipment_sheet.every_minutes').' * * * *')
    ->when(fn (): bool => (bool) config('services.google.equipment_sheet.enabled'))
    ->withoutOverlapping()
    ->onOneServer();

// Log retention: once a day, delete log rows older than config('log_retention.days') days (default 30).
// Only these tables are pruned (the activity log, which also holds the inspection sync history,
// the maintenance and AIMS inspection logs, and the raw RFID reader log and scanner status history, which keep their own
// rfid.raw_log_retention_days and rfid.scanner_log_retention_days). Naming the models keeps any other model that later becomes
// prunable out of this run.
Schedule::command('model:prune', [
    '--model' => [Activity::class, MaintenanceInspectionLog::class, AimsInspectionLog::class, RfidRawLog::class, RfidScannerStatusLog::class],
    '--chunk' => config('log_retention.chunk'),
])
    ->dailyAt(config('log_retention.run_at'))
    ->withoutOverlapping()
    ->name('log-retention');

Schedule::command(CheckDueMaintenanceCommand::class)
    ->daily()
    ->at('08:00');

// Tell IT when the RFID reader server stops getting scans to EMS (only sends when RFID_ALERTS_ENABLED is on).
Schedule::command('rfid:check-health')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Tell IT when a gate scanner is reported inactive, or the reader server stops reporting its status (reports come
// about every 5 minutes; only sends when RFID_ALERTS_ENABLED is on).
Schedule::command('rfid:check-scanners')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->onOneServer();

// Safety net for the job dispatched after every reader request: move any raw reader reads that are still waiting
// (queue worker down, job failed) into the tag logs and trips.
Schedule::command('rfid:process-raw-logs')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();
