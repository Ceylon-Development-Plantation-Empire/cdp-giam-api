<?php

use App\Jobs\CheckProjectHealthJob;
use App\Jobs\SyncProjectCatalogJob;
use App\Models\Project;
use App\Models\SsoAuthCode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// Scheduled outbox worker processing sync jobs every minute
Schedule::command('giam:process-sync-jobs')->everyMinute()->name('process-outbox-sync-jobs');

// Recurring project health check across all active registered projects
Schedule::call(function () {
    $projects = Project::where('status', '!=', 'disabled')
        ->whereHas('integration')
        ->with('integration')
        ->get();

    foreach ($projects as $project) {
        dispatch(new CheckProjectHealthJob($project));
    }
})->everyFiveMinutes()->name('check-projects-health');

// Scheduled daily synchronization job for downstream RBAC catalogs
Schedule::call(function () {
    $projects = Project::where('status', '!=', 'disabled')
        ->whereHas('integration', fn ($q) => $q->where('sync_enabled', true))
        ->with('integration')
        ->get();

    foreach ($projects as $project) {
        dispatch(new SyncProjectCatalogJob($project));
    }
})->dailyAt('01:00')->name('sync-project-catalogs-daily');

// Scheduled daily purge of expired / redeemed SSO authorization codes
Schedule::call(function () {
    SsoAuthCode::where('expires_at', '<', now()->subHours(24))
        ->orWhereNotNull('used_at')
        ->where('created_at', '<', now()->subHours(24))
        ->delete();
})->dailyAt('02:00')->name('purge-expired-sso-codes');

// Scheduled daily cleanup of expired private bulk-import error-report CSVs (14-day retention)
Schedule::command('giam:cleanup-import-errors --days=14')->dailyAt('03:00')->name('cleanup-expired-import-error-reports');

// Scheduled recovery of stale PROCESSING bulk-import jobs (worker crash / timeout)
Schedule::command('giam:recover-stale-imports --minutes=15')->everyFiveMinutes()->name('recover-stale-import-jobs');

// Queued jobs are processed by cron only: there is no long-running queue worker in this project.
// The server cron runs `schedule:run` every minute; each entry below starts a worker that processes
// everything waiting on its queue and then exits. withoutOverlapping stops a second copy while a
// long run is still going (the lock is released after 15 minutes if a run dies).

// Project sync, health checks and catalog sync (default queue)
Schedule::command('queue:work database --queue=default --stop-when-empty --tries=3 --timeout=120 --memory=256')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->name('process-default-queue');

// Bulk uploads and bulk credential delivery (imports queue), kept separate so a long import
// never delays project sync
Schedule::command('queue:work database_imports --queue=imports --stop-when-empty --tries=2 --backoff=15 --timeout=600 --memory=256')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->name('process-imports-queue');
