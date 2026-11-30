<?php

namespace App\Services\Sync;

use App\Models\Project;
use App\Models\ProjectPermission;
use App\Models\ProjectRole;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Services\Integration\ProjectClientFactory;
use Illuminate\Support\Facades\Log;

/**
 * Service transforming internal GIAM identity attributes into downstream project payloads
 * adhering strictly to the allowed_user_fields projection allowlist.
 */
class DataProjectionService
{
    public function __construct(
        protected ProjectClientFactory $clientFactory
    ) {}

    /**
     * Transform local user identity and access into a downstream project-specific payload
     * strictly adhering to the configured project_integrations.allowed_user_fields allowlist.
     *
     * @param User $user
     * @param Project $project
     * @param array<int> $roleIds
     * @param array<int> $permissionIds
     * @return array<string, mixed>
     */
    public function project(
        User $user,
        Project $project,
        array $roleIds = [],
        array $permissionIds = []
    ): array {
        $allowed = $project->integration?->allowed_user_fields ?? [];
        $employee = $user->employee;

        // Base standardized identity attributes
        $payload = [
            'id' => $user->id,
            'giam_user_id' => $user->id,
            'external_user_id' => (string) $user->id,
            'externalRef' => $user->employee_code ?: (string) $user->id,
            'employee_code' => $user->employee_code,
            'user_type' => $user->user_type,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
        ];

        // Project only explicitly permitted employee fields
        if ($employee) {
            foreach ($allowed as $field) {
                if (isset($employee->{$field})) {
                    $value = $employee->{$field};
                    $payload[$field] = $value instanceof \DateTimeInterface
                        ? $value->format('Y-m-d')
                        : $value;
                }
            }
        }

        // Project role and permission external references
        if (! empty($roleIds)) {
            $payload['roles'] = ProjectRole::whereIn('id', $roleIds)
                ->where('project_id', $project->id)
                ->pluck('external_role_id')
                ->values()
                ->toArray();
        } else {
            $payload['roles'] = [];
        }

        if (! empty($permissionIds)) {
            $payload['permissions'] = ProjectPermission::whereIn('id', $permissionIds)
                ->where('project_id', $project->id)
                ->pluck('external_permission_id')
                ->values()
                ->toArray();
        } else {
            $payload['permissions'] = [];
        }

        return $payload;
    }

    /**
     * Asynchronously propagate updated bcrypt credential verifier and monotonic credential_version
     * to all active assigned projects via Transactional Outbox.
     * ZERO plaintext passwords transmitted.
     *
     * @param User $user
     * @param string $passwordHash
     * @return array<string, string>
     */
    public function syncCredentialChange(User $user, string $passwordHash): array
    {
        // Increment monotonic credential version for distributed conflict resolution
        $user->credential_version = ((int) ($user->credential_version ?? 0)) + 1;
        $user->password_changed_at = now();
        $user->save();

        $activeAccesses = UserProjectAccess::with('project.integration')
            ->where('user_id', $user->id)
            ->where('status', 'ACTIVE')
            ->get();

        $results = [];

        foreach ($activeAccesses as $access) {
            $project = $access->project;
            if (! $project || ! $project->integration) {
                continue;
            }

            try {
                // Enqueue durable Transactional Outbox job for asynchronous downstream dispatch
                $syncJob = \App\Models\SyncJob::create([
                    'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'operation' => 'SYNC_CREDENTIAL',
                    'payload' => [
                        'giam_user_id' => $user->id,
                        'externalRef' => $user->employee_code ?: (string) $user->id,
                        'username' => $user->username,
                        'password_verifier_encrypted' => \Illuminate\Support\Facades\Crypt::encryptString($passwordHash),
                        'credential_version' => $user->credential_version,
                        'must_change_password' => (bool) $user->must_change_password,
                        'temp_password_expires_at' => $user->temp_password_expires_at?->toIso8601String(),
                    ],
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
                $results[$project->code] = 'QUEUED';
            } catch (\Exception $e) {
                Log::error("Failed to enqueue credential sync outbox job for project [{$project->code}]: {$e->getMessage()}");
                $results[$project->code] = 'FAILED';
            }
        }

        return $results;
    }
}
