<?php

namespace App\Services\User;

use App\Jobs\DeliverPendingCredentialsJob;
use App\Models\ImportJob;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Rbac\PermissionGrantAuthorityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * First-credential delivery for accounts created by a bulk upload.
 *
 * A bulk upload never sends credentials. Those accounts wait as PENDING until an admin
 * explicitly sends them, either to every active account or only to chosen designations.
 * Inactive or login-disabled accounts are never sent credentials: they are excluded when
 * the request is made and checked again just before each delivery.
 */
class PendingCredentialDeliveryService
{
    /** Statuses an admin may (re)send from. QUEUED is already on its way. */
    public const SENDABLE = ['PENDING', 'FAILED'];

    public const OPEN = ['PENDING', 'FAILED', 'QUEUED'];

    public const CHUNK = 25;

    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected PermissionGrantAuthorityService $grantAuthorityService
    ) {}

    /**
     * Counts per department and designation, built from the accounts actually waiting,
     * so the toggles always match the uploaded data.
     *
     * @return array<string, mixed>
     */
    public function summary(?string $importJobUuid = null): array
    {
        $importJob = $this->resolveImportJob($importJobUuid);

        $users = $this->scopedQuery($importJob)
            ->whereIn('credentials_status', self::OPEN)
            ->with(['employee.designation', 'employee.department'])
            ->get(['id', 'employee_code', 'is_active', 'can_login', 'credentials_status', 'email']);

        $departments = [];
        $noDesignation = ['eligible' => 0, 'inactive' => 0];
        $totals = ['eligible' => 0, 'inactive' => 0, 'queued' => 0, 'failed' => 0, 'by_email' => 0, 'by_sms' => 0];

        foreach ($users as $user) {
            $isEligible = $user->is_active && $user->can_login && in_array($user->credentials_status, self::SENDABLE, true);
            $isQueued = $user->credentials_status === 'QUEUED';
            if ($isQueued) {
                $totals['queued']++;
            } elseif (! $user->is_active || ! $user->can_login) {
                $totals['inactive']++;
            } else {
                $totals['eligible']++;
                $totals[empty($user->email) ? 'by_sms' : 'by_email']++;
                if ($user->credentials_status === 'FAILED') {
                    $totals['failed']++;
                }
            }

            $designation = $user->employee?->designation;
            if (! $designation) {
                if ($isEligible) {
                    $noDesignation['eligible']++;
                } elseif (! $isQueued) {
                    $noDesignation['inactive']++;
                }
                continue;
            }

            $department = $user->employee?->department ?? $designation->department;
            $deptKey = $department?->code ?? '';
            $departments[$deptKey] ??= [
                'code' => $department?->code,
                'name' => $department?->name ?? 'No department',
                'designations' => [],
            ];
            $departments[$deptKey]['designations'][$designation->code] ??= [
                'code' => $designation->code,
                'name' => $designation->name,
                'eligible' => 0,
                'inactive' => 0,
                'queued' => 0,
            ];
            $row = &$departments[$deptKey]['designations'][$designation->code];
            if ($isQueued) {
                $row['queued']++;
            } elseif ($isEligible) {
                $row['eligible']++;
            } else {
                $row['inactive']++;
            }
            unset($row);
        }

        $departments = array_values(array_map(function (array $dept) {
            $designations = array_values($dept['designations']);
            usort($designations, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            $dept['designations'] = $designations;

            return $dept;
        }, $departments));
        usort($departments, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return [
            'import_job' => $importJob ? $this->describeImportJob($importJob) : null,
            'totals' => $totals,
            'departments' => $departments,
            'no_designation' => $noDesignation,
            'import_jobs' => $this->importJobsWithOpenAccounts(),
            'temp_password_expiry_hours' => (int) config('auth.temp_password_expiry_hours', 72),
        ];
    }

    /**
     * Queue first-credential delivery.
     *
     * @param 'all'|'designations' $mode
     * @param list<string> $designationCodes
     * @return array<string, mixed>
     */
    public function send(User $actor, string $mode, array $designationCodes = [], ?string $importJobUuid = null): array
    {
        if (! in_array($mode, ['all', 'designations'], true)) {
            throw new HttpException(422, "Unknown mode '{$mode}'. Use 'all' or 'designations'.");
        }
        $designationCodes = array_values(array_unique(array_filter(array_map('strval', $designationCodes), fn ($c) => trim($c) !== '')));
        if ($mode === 'designations' && $designationCodes === []) {
            throw new HttpException(422, 'Select at least one designation.');
        }

        $importJob = $this->resolveImportJob($importJobUuid);

        $query = $this->scopedQuery($importJob)
            ->whereIn('credentials_status', self::SENDABLE)
            ->where('is_active', true)
            ->where('can_login', true);
        if ($mode === 'designations') {
            $query->whereHas('employee', fn (Builder $q) => $q->whereIn('designation_code', $designationCodes));
        }
        $candidates = $query->get();

        // Same authority rule as sending credentials to one user from the user page
        $allowedIds = [];
        $notPermitted = 0;
        foreach ($candidates as $candidate) {
            try {
                $this->grantAuthorityService->authorizeUserChange($actor, $candidate, 'USER_UPDATE');
                $allowedIds[] = $candidate->id;
            } catch (HttpException|\App\Exceptions\PrivilegeEscalationException) {
                $notPermitted++;
            }
        }

        // Claim atomically so a double click or a second admin cannot send twice
        $claimedIds = [];
        foreach (array_chunk($allowedIds, 500) as $ids) {
            DB::transaction(function () use ($ids, &$claimedIds) {
                $lockedIds = User::whereIn('id', $ids)
                    ->whereIn('credentials_status', self::SENDABLE)
                    ->where('is_active', true)
                    ->where('can_login', true)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();
                if ($lockedIds !== []) {
                    User::whereIn('id', $lockedIds)->update(['credentials_status' => 'QUEUED']);
                    array_push($claimedIds, ...$lockedIds);
                }
            });
        }

        foreach (array_chunk($claimedIds, self::CHUNK) as $ids) {
            DeliverPendingCredentialsJob::dispatch($ids, $actor->id)->afterCommit();
        }

        $this->auditLogger->log(
            action: 'BULK_CREDENTIALS_DELIVERY_REQUESTED',
            entityType: 'User',
            entityId: 'BATCH',
            beforeData: null,
            afterData: [
                'mode' => $mode,
                'designation_codes' => $mode === 'designations' ? $designationCodes : null,
                'import_job' => $importJob?->uuid,
                'queued' => count($claimedIds),
                'not_permitted' => $notPermitted,
            ],
            status: 'SUCCESS',
            actorUserId: $actor->id
        );

        return [
            'status' => 'queued',
            'queued' => count($claimedIds),
            'not_permitted' => $notPermitted,
            'message' => count($claimedIds) === 0
                ? 'No active accounts are waiting for credentials in this selection.'
                : 'Credentials for '.count($claimedIds).' active account(s) are queued and will be sent within about a minute.',
        ];
    }

    protected function scopedQuery(?ImportJob $importJob): Builder
    {
        return User::query()->when($importJob, fn (Builder $q) => $q->where('credentials_import_job_id', $importJob->id));
    }

    protected function resolveImportJob(?string $uuid): ?ImportJob
    {
        if ($uuid === null || trim($uuid) === '') {
            return null;
        }
        $job = ImportJob::where('uuid', $uuid)->first();
        if (! $job) {
            throw new HttpException(404, 'Import job not found.');
        }

        return $job;
    }

    /** @return list<array<string, mixed>> */
    protected function importJobsWithOpenAccounts(): array
    {
        $counts = User::whereIn('credentials_status', self::OPEN)
            ->whereNotNull('credentials_import_job_id')
            ->groupBy('credentials_import_job_id')
            ->selectRaw('credentials_import_job_id, COUNT(*) AS waiting')
            ->pluck('waiting', 'credentials_import_job_id');

        if ($counts->isEmpty()) {
            return [];
        }

        return ImportJob::whereIn('id', $counts->keys())
            ->orderByDesc('id')
            ->get()
            ->map(fn (ImportJob $job) => $this->describeImportJob($job) + ['waiting' => (int) $counts[$job->id]])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    protected function describeImportJob(ImportJob $job): array
    {
        return [
            'uuid' => $job->uuid,
            'filename' => $job->filename,
            'created_at' => $job->created_at?->toIso8601String(),
        ];
    }
}
