<?php

namespace App\Console\Commands;

use App\Models\ImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CleanupImportErrorReports extends Command
{
    protected $signature = 'giam:cleanup-import-errors {--days=14 : Retention period in days}';

    protected $description = 'Delete expired bulk-import error-report CSV files from private storage without touching active jobs.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $dir = storage_path('app/private/import_errors');

        if (! is_dir($dir)) {
            return self::SUCCESS;
        }

        $baseRealPath = realpath($dir);
        if ($baseRealPath === false) {
            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days)->getTimestamp();
        $deleted = 0;
        $skippedActive = 0;

        try {
            $entries = scandir($baseRealPath) ?: [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $candidate = $baseRealPath . DIRECTORY_SEPARATOR . $entry;
                if (is_link($candidate) || ! is_file($candidate)) {
                    continue;
                }

                $realFile = realpath($candidate);
                if ($realFile === false || dirname($realFile) !== $baseRealPath) {
                    continue;
                }

                if (strtolower(pathinfo($realFile, PATHINFO_EXTENSION)) !== 'csv') {
                    continue;
                }

                $uuid = pathinfo($realFile, PATHINFO_FILENAME);
                $job = ImportJob::where('uuid', $uuid)->first();
                if ($job && in_array($job->status, ['PENDING', 'PROCESSING'], true)) {
                    $skippedActive++;
                    continue;
                }

                $mtime = @filemtime($realFile);
                if ($mtime !== false && $mtime < $cutoff) {
                    if (@unlink($realFile)) {
                        $deleted++;
                    }
                }
            }

            Log::info('Import error report cleanup completed.', [
                'retention_days' => $days,
                'deleted' => $deleted,
                'skipped_active' => $skippedActive,
            ]);
        } catch (\Throwable $e) {
            Log::error('Import error report cleanup failed: ' . $e->getMessage());
        }

        $this->info("Deleted {$deleted} expired error report(s); skipped {$skippedActive} active job(s).");

        return self::SUCCESS;
    }
}
