<?php

namespace App\Console\Commands;

use App\Models\ImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class RecoverStaleImportJobs extends Command
{
    protected $signature = 'giam:recover-stale-imports {--minutes=15 : Age in minutes before a PROCESSING job is considered stale}';

    protected $description = 'Mark stale PROCESSING bulk-import jobs as FAILED so the UI does not poll indefinitely.';

    public function handle(): int
    {
        $minutes = max(5, (int) $this->option('minutes'));
        $cutoff = now()->subMinutes($minutes);

        $staleJobs = ImportJob::where('status', 'PROCESSING')
            ->where('started_at', '<', $cutoff)
            ->get();

        $recovered = 0;
        foreach ($staleJobs as $job) {
            $job->update([
                'status' => 'FAILED',
                'last_error' => 'Import worker terminated unexpectedly or exceeded processing timeout.',
                'completed_at' => now(),
            ]);
            $recovered++;
        }

        if ($recovered > 0) {
            Log::warning('Recovered stale PROCESSING bulk-import jobs.', [
                'count' => $recovered,
                'threshold_minutes' => $minutes,
            ]);
        }

        $this->info("Recovered {$recovered} stale import job(s).");

        return self::SUCCESS;
    }
}
