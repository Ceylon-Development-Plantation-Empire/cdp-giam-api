<?php

namespace App\Console\Commands;

use App\Models\SyncJob;
use App\Services\Sync\ProvisioningSyncWorker;
use Illuminate\Console\Command;

class ProcessSyncJobsCommand extends Command
{
    protected $signature = 'giam:process-sync-jobs {--limit=50} {--job-id=}';

    protected $description = 'Process pending and due retrying provisioning sync jobs from the transactional outbox';

    public function handle(ProvisioningSyncWorker $worker): int
    {
        $limit = (int) $this->option('limit');
        $specificJobId = $this->option('job-id');

        $this->recoverStuckJobs();

        $query = SyncJob::with(['project.integration', 'user']);

        if ($specificJobId) {
            $query->where('id', $specificJobId);
        } else {
            $query->whereIn('status', ['PENDING', 'RETRYING'])
                ->where(function ($q) {
                    $q->whereNull('next_retry_at')
                      ->orWhere('next_retry_at', '<=', now());
                })
                ->orderBy('id', 'asc')
                ->limit($limit);
        }

        $jobs = $query->get();

        if ($jobs->isEmpty()) {
            $this->info('No pending or due sync jobs to process.');

            return self::SUCCESS;
        }

        $this->info("Processing {$jobs->count()} outbox sync job(s)...");

        $results = [];

        foreach ($jobs as $job) {
            $success = $worker->process($job);
            $job->refresh();

            $results[] = [
                'ID' => $job->id,
                'Project' => $job->project?->code ?? 'N/A',
                'User' => $job->user?->username ?? 'N/A',
                'Operation' => $job->operation,
                'Status' => $job->status,
                'HTTP Code' => $job->http_status_code ?? 'N/A',
                'Attempts' => "{$job->attempt_count}/{$job->max_attempts}",
            ];
        }

        $this->table(['ID', 'Project', 'User', 'Operation', 'Status', 'HTTP Code', 'Attempts'], $results);

        return self::SUCCESS;
    }

    /**
     * A worker that dies mid-send leaves its job in PROCESSING forever, so a revoke could never
     * reach the project. One send takes well under a minute (10s HTTP timeout, 60s job timeout),
     * so anything still PROCESSING after 10 minutes is dead and is handed back to the normal retry.
     * Re-sending is safe: every operation sets an absolute state on the project side.
     */
    protected function recoverStuckJobs(): void
    {
        $stuck = fn () => SyncJob::where('status', 'PROCESSING')
            ->where('updated_at', '<', now()->subMinutes(10));
        $note = 'Recovered: worker stopped while sending.';

        $failed = $stuck()->whereColumn('attempt_count', '>=', 'max_attempts')
            ->update(['status' => 'FAILED', 'processed_at' => now(), 'last_error' => $note]);
        $retried = $stuck()
            ->update(['status' => 'RETRYING', 'next_retry_at' => now(), 'last_error' => $note]);

        if ($failed + $retried > 0) {
            $this->warn("Recovered {$retried} stuck sync job(s) for retry, marked {$failed} as FAILED.");
        }
    }
}
