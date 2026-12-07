<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Import\BulkImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BulkImportController extends Controller
{
    public function __construct(
        protected BulkImportService $importService
    ) {}

    /**
     * Download CSV template for any specified entity (matches Vector format).
     */
    public function downloadTemplate(string $entity, Request $request): StreamedResponse
    {
        $this->authorizeEntityPermission($entity, $request);
        $template = $this->importService->getTemplateData($entity);
        $filename = $template['filename'];

        return response()->streamDownload(function () use ($template) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM for Microsoft Excel compatibility (matches Vector)
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($handle, $template['headers']);
            fputcsv($handle, $template['sample']);
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * List recent bulk import jobs for audit and progress monitoring.
     */
    public function listJobs(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = \App\Models\ImportJob::orderBy('id', 'desc');
        if ($user && ! $user->checkPermissionTo('AUDIT_VIEW', 'web')) {
            $query->where('user_id', $user->id);
        }
        $jobs = $query->take(20)->get();

        return response()->json([
            'status' => 'success',
            'data' => $jobs,
        ]);
    }

    /**
     * Get real-time status, progress percentage, and error log for an ImportJob.
     */
    public function getJobStatus(string $uuid, Request $request): JsonResponse
    {
        $job = \App\Models\ImportJob::where('uuid', $uuid)->firstOrFail();
        $this->authorizeEntityPermission($job->entity_type, $request);
        $errorReportPath = storage_path("app/private/import_errors/{$job->uuid}.csv");
        $hasErrorReport = file_exists($errorReportPath);

        return response()->json([
            'id' => $job->uuid,
            'status' => $job->status,
            'entity_type' => $job->entity_type,
            'filename' => $job->filename,
            'total_rows' => $job->total_rows,
            'processed_rows' => $job->processed_rows,
            'successful_rows' => $job->successful_rows,
            'failed_rows' => $job->failed_rows,
            'progress_percentage' => $job->progress_percentage,
            'errors' => $job->errors ?? [],
            'has_error_report' => $hasErrorReport,
            'error_report_url' => $hasErrorReport ? url("/api/v1/bulk-import/jobs/{$job->uuid}/error-report") : null,
            'last_error' => $job->last_error,
            'started_at' => $job->started_at?->toIso8601String(),
            'completed_at' => $job->completed_at?->toIso8601String(),
        ]);
    }

    /**
     * Download the sanitized failed-row error-report CSV for an ImportJob.
     */
    public function downloadErrorReport(string $uuid, Request $request): StreamedResponse|JsonResponse
    {
        $job = \App\Models\ImportJob::where('uuid', $uuid)->firstOrFail();
        $this->authorizeEntityPermission($job->entity_type, $request);
        $errorReportPath = storage_path("app/private/import_errors/{$job->uuid}.csv");

        if (! file_exists($errorReportPath)) {
            return response()->json([
                'status' => 'error',
                'message' => 'No error report CSV is available for this import job.',
            ], 404);
        }

        $timestamp = ($job->completed_at ?? $job->created_at ?? now())->format('Ymd_His');
        $shortUuid = substr($job->uuid, 0, 8);
        $entitySlug = preg_replace('/[^a-z0-9_]+/i', '_', strtolower($job->entity_type));
        $filename = "{$entitySlug}_import_errors_{$timestamp}_{$shortUuid}.csv";

        return response()->streamDownload(function () use ($errorReportPath) {
            $stream = fopen($errorReportPath, 'r');
            if ($stream !== false) {
                fpassthru($stream);
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Return current record counts for each importable entity to guide dependency order.
     */
    public function getReadiness(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'counts' => [
                'countries' => \App\Models\OrgCountry::count(),
                'provinces' => \App\Models\OrgProvince::count(),
                'zonals' => \App\Models\OrgZone::count(),
                'regions' => \App\Models\OrgRegion::count(),
                'groups' => \App\Models\OrgGroup::count(),
                'branches' => \App\Models\OrgBranch::count(),
                'departments' => \App\Models\OrgDepartment::count(),
                'designations' => \App\Models\OrgDesignation::count(),
                'employees' => \App\Models\Employee::count(),
                'users' => \App\Models\User::count(),
            ],
        ]);
    }

    /**
     * Universal bulk import for any specified entity.
     * Supports both synchronous and asynchronous queue-backed execution with persistent job tracking.
     */
    public function import(string $entity, Request $request): JsonResponse
    {
        $this->authorizeEntityPermission($entity, $request);
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:20480',
        ]);

        $uploadedFile = $request->file('file');
        $isAsync = $request->boolean('async', false)
            || $request->header('Prefer') === 'respond-async'
            || $request->header('X-Async') === 'true';

        // Deduplicate accidental double-submissions while an identical import is still PENDING/PROCESSING
        $existingActiveJob = \App\Models\ImportJob::where('user_id', $request->user()?->id)
            ->where('entity_type', $entity)
            ->where('filename', $uploadedFile->getClientOriginalName())
            ->whereIn('status', ['PENDING', 'PROCESSING'])
            ->where('created_at', '>=', now()->subMinutes(15))
            ->latest('id')
            ->first();

        if ($existingActiveJob && $isAsync) {
            return response()->json([
                'status' => 'queued',
                'deduplicated' => true,
                'message' => 'An identical bulk import job is already queued or processing.',
                'job_id' => $existingActiveJob->uuid,
                'total_rows' => $existingActiveJob->total_rows,
                'poll_url' => url("/api/v1/bulk-import/jobs/{$existingActiveJob->uuid}"),
            ], 202);
        }

        $uuid = (string) \Illuminate\Support\Str::uuid();
        $storedDir = storage_path('app/imports');
        if (! is_dir($storedDir)) {
            mkdir($storedDir, 0755, true);
        }
        $storedPath = $storedDir . '/' . $uuid . '.csv';
        copy($uploadedFile->getRealPath(), $storedPath);

        // Fast row count
        $lineCount = 0;
        $handle = fopen($storedPath, 'r');
        if ($handle) {
            while (fgets($handle) !== false) {
                $lineCount++;
            }
            fclose($handle);
        }
        $totalRows = max(0, $lineCount - 1);

        $job = \App\Models\ImportJob::create([
            'uuid' => $uuid,
            'user_id' => $request->user()?->id,
            'entity_type' => $entity,
            'filename' => $uploadedFile->getClientOriginalName(),
            'file_path' => $storedPath,
            'status' => 'PENDING',
            'total_rows' => $totalRows,
            'processed_rows' => 0,
            'successful_rows' => 0,
            'failed_rows' => 0,
            'errors' => [],
        ]);

        if ($isAsync) {
            \App\Jobs\ProcessBulkImportJob::dispatch($job->id)
                ->onQueue('imports')
                ->afterCommit();

            return response()->json([
                'status' => 'queued',
                'message' => 'Bulk import job enqueued for background processing.',
                'job_id' => $job->uuid,
                'total_rows' => $totalRows,
                'poll_url' => url("/api/v1/bulk-import/jobs/{$job->uuid}"),
            ], 202);
        }

        // Synchronous execution fallback (100% backward compatible for tests & direct uploads)
        try {
            $job->update([
                'status' => 'PROCESSING',
                'started_at' => now(),
            ]);

            $result = $this->importService->processImportJob($job);

            $job->update([
                'status' => 'COMPLETED',
                'completed_at' => now(),
            ]);

            if (empty($result['has_error_report']) && file_exists(storage_path("app/private/import_errors/{$job->uuid}.csv"))) {
                $result['has_error_report'] = true;
                $result['error_report_url'] = url("/api/v1/bulk-import/jobs/{$job->uuid}/error-report");
            }

            return response()->json(array_merge($result, [
                'job_id' => $job->uuid,
            ]), 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $job->update([
                'status' => 'FAILED',
                'last_error' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
                'job_id' => $job->uuid,
            ], $e->getStatusCode());
        } catch (\Exception $e) {
            $job->update([
                'status' => 'FAILED',
                'last_error' => $e->getMessage(),
                'completed_at' => now(),
            ]);

            return response()->json([
                'message' => $e->getMessage(),
                'error' => $e->getMessage(),
                'job_id' => $job->uuid,
            ], 500);
        } finally {
            if (file_exists($storedPath)) {
                @unlink($storedPath);
            }
        }
    }

    /**
     * Enforce entity-specific authorization for bulk import operations and error reports.
     */
    protected function authorizeEntityPermission(string $entity, Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            abort(401, 'Unauthenticated.');
        }

        $normalized = strtolower($entity);
        $allowed = match ($normalized) {
            'users' => $user->hasPermissionTo('USER_CREATE'),
            'employees' => $user->hasPermissionTo('EMPLOYEE_CREATE'),
            // Every other entity is organization master data (branches, departments, territory, ...).
            default => $user->hasPermissionTo('MASTER_DATA_MANAGE'),
        };

        if (! $allowed) {
            abort(403, "Unauthorized to access bulk import resources for '{$entity}'.");
        }
    }
}
