<?php

namespace App\Jobs;

use App\Models\ImportJob;
use App\Services\Import\BulkImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessBulkImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600; // 10 minutes max (< database_imports retry_after=660)
    public int $tries = 2;     // Bounded retry for transient DB/lock errors
    public array $backoff = [15, 60];

    public function __construct(
        public int $importJobId
    ) {
        $this->onQueue('imports');
        if (config('queue.default') === 'database') {
            $this->onConnection('database_imports');
        }
    }

    public function handle(BulkImportService $importService): void
    {
        $job = ImportJob::find($this->importJobId);
        if (! $job) {
            Log::error("ProcessBulkImportJob: ImportJob [{$this->importJobId}] not found.");
            return;
        }

        if (! in_array($job->status, ['PENDING', 'PROCESSING'], true)) {
            Log::info("ProcessBulkImportJob: ImportJob [{$this->importJobId}] already in terminal state [{$job->status}].");
            return;
        }

        $job->update([
            'status' => 'PROCESSING',
            'started_at' => now(),
            'last_error' => null,
        ]);

        try {
            $importService->processImportJob($job);

            $job->refresh();
            $job->update([
                'status' => 'COMPLETED',
                'completed_at' => now(),
            ]);

            // File safely processed to completion: clean up temporary file
            if (! empty($job->file_path) && file_exists($job->file_path)) {
                @unlink($job->file_path);
            }
        } catch (\Throwable $e) {
            Log::error("ProcessBulkImportJob failed for job [{$job->id}]: " . $e->getMessage(), [
                'exception' => $e,
            ]);

            $job->update([
                'status' => 'FAILED',
                'last_error' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            // CRITICAL RECOVERY INVARIANT:
            // Do NOT delete the temporary source file on failure!
            // Retain file on disk so administrators can review error reports and safely recover/retry.
        }
    }
}
