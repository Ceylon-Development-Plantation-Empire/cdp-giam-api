<?php

namespace App\Services\Sync;

use App\Models\Project;
use App\Models\ProjectRole;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Services\Integration\ProjectClientFactory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Builds the identity payload GIAM sends to projects (sync jobs and SSO profile).
 *
 * GIAM is authentication and authorization only. Every project receives the same
 * fixed, minimal field set: no HR / personal data (NIC, DOB, phone, address, ...).
 */
class DataProjectionService
{
    /**
     * The only identity keys a project receives (plus 'roles').
     */
    public const IDENTITY_FIELDS = [
        'giam_user_id',
        'externalRef',
        'username',
        'email',
        'name',
        'employee_code',
    ];

    public function __construct(
        protected ProjectClientFactory $clientFactory
    ) {}

    /**
     * Build the minimal payload for one user in one project.
     *
     * @param User $user
     * @param Project $project
     * @param array<int> $roleIds
     * @return array<string, mixed>
     */
    public function project(
        User $user,
        Project $project,
        array $roleIds = []
    ): array {
        $payload = [
            'giam_user_id' => $user->id,
            'externalRef' => $user->employee_code ?: (string) $user->id,
            'username' => $user->username,
            'email' => $user->email,
            'name' => $user->name,
            'employee_code' => $user->employee_code,
        ];

        // Project role external reference (GIAM sends only the role; projects own permissions).
        // No 'permissions' key is sent: receivers such as Centrix leave their own permissions untouched.
        $payload['roles'] = empty($roleIds)
            ? []
            : ProjectRole::whereIn('id', $roleIds)
                ->where('project_id', $project->id)
                ->where('is_active', true) // never send a role the project has removed
                ->pluck('external_role_id')
                ->values()
                ->toArray();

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
        if (! config('projects.password_sync')) {
            return [];
        }

        // A temporary password lives only in GIAM and is never sent. A reset to a temporary
        // password must still stop the OLD password from working in projects, so projects get
        // a lock verifier instead: a bcrypt hash of a random secret that is thrown away at once.
        // Nobody can sign in to the project with it; SSO keeps working. When the user sets their
        // own password in GIAM, that password is pushed with a higher credential_version.
        $isLock = self::isTemporaryPassword($user);
        if ($isLock) {
            $passwordHash = Hash::driver('bcrypt')->make(Str::random(64));
        }

        // Projects store the hash as-is and check it with bcrypt, so only bcrypt hashes are sent.
        if (! self::isPushableVerifier($passwordHash)) {
            Log::error("Credential sync skipped for user [{$user->id}]: password hash is not bcrypt.");

            return $this->skipAllActiveProjects($user, 'SKIPPED_UNSUPPORTED_HASH');
        }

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

            if (! $project->integration->allow_giam_passwords) {
                $results[$project->code] = 'SKIPPED_CREDENTIALS_DISABLED';
                continue;
            }

            try {
                $payload = [
                    'giam_user_id' => $user->id,
                    'externalRef' => $user->employee_code ?: (string) $user->id,
                    'username' => $user->username,
                    'credential_version' => $user->credential_version,
                    'password_verifier_encrypted' => \Illuminate\Support\Facades\Crypt::encryptString($passwordHash),
                ];

                // Enqueue durable Transactional Outbox job for asynchronous downstream dispatch
                $syncJob = \App\Models\SyncJob::create([
                    'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'operation' => 'SYNC_CREDENTIAL',
                    'payload' => $payload,
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
                $results[$project->code] = $isLock ? 'QUEUED_LOCK' : 'QUEUED';
            } catch (\Exception $e) {
                Log::error("Failed to enqueue credential sync outbox job for project [{$project->code}]: {$e->getMessage()}");
                $results[$project->code] = 'FAILED';
            }
        }

        return $results;
    }

    /**
     * True while the user still has a temporary password (must change it, or it has an expiry).
     */
    public static function isTemporaryPassword(User $user): bool
    {
        return (bool) $user->must_change_password || $user->temp_password_expires_at !== null;
    }

    /**
     * Bcrypt hash in the format projects accept ($2y$/$2a$/$2b$, 60 characters).
     */
    public static function isPushableVerifier(?string $hash): bool
    {
        return $hash !== null && (bool) preg_match('/^\$2[ayb]\$[0-9]{2}\$[A-Za-z0-9.\/]{53}$/', $hash);
    }

    /**
     * @return array<string, string>
     */
    protected function skipAllActiveProjects(User $user, string $reason): array
    {
        $results = [];
        foreach (UserProjectAccess::with('project')->where('user_id', $user->id)->where('status', 'ACTIVE')->get() as $access) {
            if ($access->project) {
                $results[$access->project->code] = $reason;
            }
        }

        return $results;
    }
}
