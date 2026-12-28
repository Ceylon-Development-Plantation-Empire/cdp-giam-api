<?php

namespace App\Services\Access;

use App\Exceptions\OptimisticLockException;
use App\Models\Project;
use App\Models\ProjectRole;
use App\Models\SyncJob;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Services\Audit\AuditLoggerService;
use App\Services\Sync\DataProjectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Service governing user project access assignment, multi-project isolation,
 * optimistic concurrency versioning, and transactional outbox sync creation.
 *
 * Outbox workflow:
 * 1. Local DB transaction:
 *    - UserProjectAccess created/updated with status = 'PENDING'
 *    - SyncJob created with status = 'PENDING', operation = 'CREATE_USER'|'ASSIGN_ACCESS'|'REVOKE_ACCESS'
 * 2. Commit transaction.
 * 3. Asynchronous queue job `\App\Jobs\ExecuteSyncJob` dispatched `afterCommit`.
 * 4. ProvisioningSyncWorker processes job:
 *    - Claims job atomically: SyncJob status becomes 'PROCESSING'.
 *    - Sends downstream HTTP request with idempotency key headers.
 *    - On HTTP 2xx: SyncJob status becomes 'SUCCESS'; UserProjectAccess becomes 'ACTIVE' (for grants)
 *      or stays 'REVOKED' (for revocations).
 *    - On failure: SyncJob status becomes 'RETRYING' (exponential backoff) or 'FAILED' (at max attempts).
 */
class ProjectAccessAssignmentService
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected DataProjectionService $dataProjectionService
    ) {}

    /**
     * Assign or re-grant project access with exactly one validated project role.
     * GIAM stores only the role mapping; projects own and enforce permissions.
     * Writes UserProjectAccess in PENDING status, registers transactional outbox SyncJob (PENDING),
     * and dispatches \App\Jobs\ExecuteSyncJob after transaction commit.
     *
     * @param User $user
     * @param int $projectId
     * @param array<int> $roleIds
     * @param User $actor
     * @param int|null $expectedVersion
     * @return UserProjectAccess
     * @throws HttpException
     * @throws OptimisticLockException
     */
    public function assignAccess(
        User $user,
        int $projectId,
        array $roleIds,
        User $actor,
        ?int $expectedVersion = null
    ): UserProjectAccess {
        // 1. Business Validation: User and employee must have active records
        if (! $user->is_active || ! $user->can_login) {
            throw new HttpException(422, 'Cannot assign project access to an inactive or login-disabled user account.');
        }

        if ($user->employee && ! $user->employee->is_active) {
            throw new HttpException(422, 'Cannot assign project access to an inactive employee record.');
        }

        // 2. Business Validation: Project must be active and sync-enabled
        $project = Project::with('integration')->findOrFail($projectId);
        if ($project->status !== 'active') {
            throw new HttpException(422, "Cannot assign access: Project [{$project->code}] is {$project->status}.");
        }

        if (! $project->integration || ! $project->integration->sync_enabled) {
            throw new HttpException(422, "Cannot assign access: Project [{$project->code}] synchronization is disabled.");
        }

        // 3. Authoritative Backend Validation: exactly one role per project access (no role = no access).
        //    The role must exist, be active, and belong to the specified project.
        if (empty(array_filter($roleIds, fn ($id) => $id !== null && $id !== ''))) {
            throw new HttpException(422, 'A project role is required. Every project access must have exactly one role.');
        }
        $uniqueRoleIds = array_values(array_unique($roleIds));
        if (count($uniqueRoleIds) > 1) {
            throw new HttpException(422, 'Only one role may be assigned per project access.');
        }
        $roles = ProjectRole::whereIn('id', $uniqueRoleIds)->get();

        if ($roles->count() !== count($uniqueRoleIds)) {
            throw new HttpException(422, 'One or more selected roles do not exist in the catalog.');
        }

        foreach ($roles as $role) {
            if ((int) $role->project_id !== (int) $project->id) {
                throw new HttpException(
                    422,
                    "Cross-project isolation violation: Role [{$role->name}] (ID: {$role->id}) does not belong to project [{$project->code}]."
                );
            }

            if (self::isProtectedRole($role)) {
                throw new HttpException(422, "GIAM does not assign the [{$role->name}] role. Assign it inside the project.");
            }

            if (! $role->is_active) {
                throw new HttpException(
                    422,
                    "Cannot assign inactive role [{$role->name}] (ID: {$role->id}) for project [{$project->code}]."
                );
            }
        }

        // 4. Server-Side Data Projection via unified DataProjectionService
        $projectedPayload = $this->dataProjectionService->project(
            user: $user,
            project: $project,
            roleIds: $roleIds
        );

        // 5. Transactional Atomicity: Mutate access and write outbox sync_jobs in ONE transaction
        return DB::transaction(function () use (
            $user,
            $project,
            $roleIds,
            $actor,
            $expectedVersion,
            $projectedPayload
        ) {
            $existing = UserProjectAccess::where('user_id', $user->id)
                ->where('project_id', $project->id)
                ->first();

            $isNew = ($existing === null);
            $wasRevoked = false;
            $previousStatus = null;

            if ($existing) {
                // Optimistic concurrency check
                if ($expectedVersion !== null && (int) $existing->version !== (int) $expectedVersion) {
                    throw new OptimisticLockException(
                        "Concurrency conflict on project access ID {$existing->id}: expected version {$expectedVersion}, but found {$existing->version}."
                    );
                }

                $wasRevoked = ($existing->status === 'REVOKED');
                $previousStatus = $existing->status;

                $existing->status = 'PENDING'; // Reset status to PENDING for outbox sync
                $existing->assigned_by = $actor->id;
                $existing->assigned_at = now();
                $existing->revoked_by = null;
                $existing->revoked_at = null;
                $existing->revocation_reason = null;
                $existing->setExpectedVersion($expectedVersion);
                $existing->save();

                $access = $existing;
            } else {
                $access = UserProjectAccess::create([
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'status' => 'PENDING',
                    'assigned_by' => $actor->id,
                    'assigned_at' => now(),
                    'version' => 1,
                ]);
            }

            // Sync assigned roles with external_role_id pivot
            $roles = ProjectRole::whereIn('id', $roleIds)->get();
            $syncRoles = [];
            foreach ($roles as $role) {
                $syncRoles[$role->id] = [
                    'external_role_id' => $role->external_role_id,
                    'assigned_at' => now(),
                ];
            }
            $access->roles()->sync($syncRoles);

            // Write transactional outbox sync_jobs record
            $syncJob = SyncJob::create([
                'idempotency_key' => (string) Str::uuid(),
                'user_id' => $user->id,
                'project_id' => $project->id,
                'operation' => $isNew ? 'CREATE_USER' : 'ASSIGN_ACCESS',
                'payload' => $projectedPayload,
                'status' => 'PENDING',
                'attempt_count' => 0,
                'max_attempts' => 5,
            ]);

            // Dispatch fast asynchronous queue job (processes immediately once transaction commits)
            \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();

            // Audit log
            $auditAction = $isNew
                ? 'PROJECT_ACCESS_GRANTED'
                : ($wasRevoked ? 'PROJECT_ACCESS_REGRANTED' : 'PROJECT_ACCESS_UPDATED');

            $this->auditLogger->log(
                action: $auditAction,
                entityType: 'UserProjectAccess',
                entityId: (string) $access->id,
                beforeData: $isNew ? null : ['version' => $existing->version - 1, 'previous_status' => $previousStatus],
                afterData: [
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'roles_count' => count($roleIds),
                    'status' => 'PENDING',
                    'version' => $access->version,
                ],
                status: 'SUCCESS',
                projectId: $project->id,
                actorUserId: $actor->id
            );

            return $access->load(['project', 'roles']);
        });
    }

    /**
     * Revoke project access, set status to REVOKED, and dispatch de-provisioning outbox sync job.
     * Writes transactional outbox SyncJob (operation REVOKE_ACCESS, status PENDING) and
     * dispatches \App\Jobs\ExecuteSyncJob after transaction commit.
     *
     * @param User $user
     * @param int $projectId
     * @param User $actor
     * @param string|null $reason
     * @param int|null $expectedVersion
     * @return UserProjectAccess
     * @throws OptimisticLockException
     */
    public static function isProtectedRole(\App\Models\ProjectRole $role): bool
    {
        $plain = fn (?string $value) => preg_replace('/[^a-z0-9]/', '', strtolower((string) $value));
        $protected = (array) config('projects.protected_roles', []);

        return in_array($plain($role->name), $protected, true) || in_array($plain($role->code), $protected, true);
    }

    public function revokeAccess(
        User $user,
        int $projectId,
        User $actor,
        ?string $reason = null,
        ?int $expectedVersion = null,
        bool $removeFromProject = false
    ): UserProjectAccess {
        $access = UserProjectAccess::where('user_id', $user->id)
            ->where('project_id', $projectId)
            ->firstOrFail();

        return DB::transaction(function () use ($user, $projectId, $access, $actor, $reason, $expectedVersion, $removeFromProject) {
            // Optimistic concurrency check
            if ($expectedVersion !== null && (int) $access->version !== (int) $expectedVersion) {
                throw new OptimisticLockException(
                    "Concurrency conflict on project access ID {$access->id}: expected version {$expectedVersion}, but found {$access->version}."
                );
            }

            $beforeData = $access->toArray();

            $access->status = 'REVOKED';
            $access->revoked_by = $actor->id;
            $access->revoked_at = now();
            $access->revocation_reason = $reason;
            $access->setExpectedVersion($expectedVersion);
            $access->save();

            // Revoking stops SSO from GIAM only. The account in the project, its roles and its own
            // login stay as they are unless removal inside the project was explicitly asked for.
            if ($removeFromProject) {
                $syncJob = SyncJob::create([
                    'idempotency_key' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $projectId,
                    'operation' => 'REVOKE_ACCESS',
                    'payload' => [
                        'giam_user_id' => $user->id,
                        'externalRef' => (string) $user->id,
                        'username' => $user->username,
                        'revocation_reason' => $reason,
                    ],
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
            }

            // Audit log
            $this->auditLogger->log(
                action: 'PROJECT_ACCESS_REVOKED',
                entityType: 'UserProjectAccess',
                entityId: (string) $access->id,
                beforeData: $beforeData,
                afterData: $access->fresh()->toArray(),
                status: 'SUCCESS',
                projectId: $projectId,
                actorUserId: $actor->id
            );

            return $access->load(['project', 'roles']);
        });
    }
}
