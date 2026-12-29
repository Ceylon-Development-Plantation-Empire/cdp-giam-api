<?php

namespace App\Services\Sync;

use App\Models\SyncJob;
use App\Models\UserProjectAccess;
use App\Services\Audit\AuditLoggerService;
use App\Services\Integration\ProjectClientFactory;
use Exception;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Asynchronous worker service processing transactional outbox sync jobs,
 * managing downstream API requests, exponential backoff, and access status promotion.
 *
 * SyncJob lifecycle statuses:
 * - PENDING: Initial state created during local DB transaction alongside UserProjectAccess (PENDING).
 * - PROCESSING: Atomic claim state set by worker preventing concurrent duplicate execution.
 * - SUCCESS: Terminal success on downstream HTTP 2xx. Promotes UserProjectAccess to ACTIVE
 *   (for CREATE_USER and ASSIGN_ACCESS) or REVOKED (for REVOKE_ACCESS).
 * - RETRYING: Temporary failure with exponential backoff delay (1m, 2m, 5m, 15m).
 * - FAILED: Terminal failure when attempt_count >= max_attempts (5) or configuration missing.
 *
 * NOTE: Statuses 'IN_PROGRESS' and 'COMPLETED' are not part of the SyncJob schema/runtime.
 */
class ProvisioningSyncWorker
{
    public function __construct(
        protected ProjectClientFactory $clientFactory,
        protected AuditLoggerService $auditLogger
    ) {}

    /**
     * Process an individual synchronization outbox job.
     * Transitions status from PENDING/RETRYING to PROCESSING, dispatches downstream HTTP
     * request with idempotency headers, and updates status to SUCCESS, RETRYING, or FAILED.
     *
     * @param SyncJob $syncJob
     * @return bool True on success, false on failure or already claimed.
     */
    public function process(SyncJob $syncJob): bool
    {
        $project = $syncJob->project;
        $user = $syncJob->user;
        $integration = $project?->integration;

        if (! $project || ! $integration) {
            $syncJob->update([
                'status' => 'FAILED',
                'last_error' => 'Missing project or integration configuration.',
                'processed_at' => now(),
            ]);

            return false;
        }

        // Defer execution if project integration is offline or synchronization is disabled
        if (! $integration->sync_enabled || $project->status === 'disabled' || $integration->status === 'offline') {
            $syncJob->update([
                'status' => 'PENDING',
                'last_error' => "Deferred: Integration for project [{$project->code}] is inactive or offline.",
                'next_retry_at' => now()->addMinutes(30),
            ]);

            return false;
        }

        // Prevent concurrent processing race conditions via atomic transition
        $affected = SyncJob::where('id', $syncJob->id)
            ->whereIn('status', ['PENDING', 'RETRYING'])
            ->update([
                'status' => 'PROCESSING',
                'attempt_count' => DB::raw('attempt_count + 1'),
            ]);

        if ($affected === 0) {
            // Already claimed or being processed by another worker
            return false;
        }

        $syncJob->refresh();
        $newAttempt = $syncJob->attempt_count;

        $externalRef = $syncJob->payload['giam_user_id'] ?? $syncJob->payload['externalRef'] ?? $user?->id ?? $user?->employee_code ?? 'unknown';

        // Safety guard against obsolete provisioning if user access was revoked or deleted prior to execution
        $currentAccess = UserProjectAccess::where('user_id', $syncJob->user_id)
            ->where('project_id', $syncJob->project_id)
            ->first();

        if ($currentAccess && $currentAccess->status === 'REVOKED' && in_array($syncJob->operation, ['CREATE_USER', 'ASSIGN_ACCESS', 'UPDATE_USER'])) {
            $syncJob->update([
                'status' => 'SUCCESS',
                'last_error' => 'Skipped: User access to project is REVOKED.',
                'processed_at' => now(),
            ]);
            return true;
        }

        // No role in a project = no access: never provision or update a role-less access downstream.
        // Revoke/deactivate still go through so access can always be removed.
        if ($currentAccess && $currentAccess->status !== 'REVOKED'
            && in_array($syncJob->operation, ['CREATE_USER', 'ASSIGN_ACCESS', 'UPDATE_USER', 'SYNC_CREDENTIAL'])
            && ! $currentAccess->roles()->exists()) {
            $syncJob->update([
                'status' => 'SUCCESS',
                'last_error' => 'Skipped: No project role assigned (needs role).',
                'processed_at' => now(),
            ]);
            return true;
        }

        $sendsPasswords = config('projects.password_sync') && ($integration->allow_giam_passwords ?? false);

        if ($syncJob->operation === 'SYNC_CREDENTIAL' && ! $sendsPasswords) {
            $syncJob->update([
                'status' => 'SUCCESS',
                'last_error' => ($integration->allow_giam_passwords ?? false)
                    ? 'Skipped: GIAM passwords are not sent to any project.'
                    : 'Skipped: allow_giam_passwords is disabled for this project.',
                'processed_at' => now(),
            ]);
            return true;
        }

        // Jobs queued before this rule could carry only a "locked" flag (temporary password phase).
        // Projects need a real password hash, so such jobs are closed without calling the project.
        if ($syncJob->operation === 'SYNC_CREDENTIAL'
            && empty($syncJob->payload['password_verifier_encrypted'])
            && empty($syncJob->payload['password_verifier'])) {
            $syncJob->update([
                'status' => 'SUCCESS',
                'last_error' => 'Skipped: Temporary passwords are never sent to projects.',
                'processed_at' => now(),
            ]);
            return true;
        }


        // Resolve endpoint URI
        $hasNamespace = str_ends_with(rtrim($integration->api_base_url, '/'), '/api/giam/integration');
        $prefix = $hasNamespace ? '' : '/api/giam/integration';

        $endpoint = match ($syncJob->operation) {
            'CREATE_USER' => "{$prefix}/users",
            'UPDATE_USER' => "{$prefix}/users/{$externalRef}",
            'ASSIGN_ACCESS' => "{$prefix}/users/{$externalRef}/access",
            'REVOKE_ACCESS' => "{$prefix}/users/{$externalRef}",
            'DEACTIVATE_USER', 'REACTIVATE_USER' => "{$prefix}/users/{$externalRef}/status",
            'SYNC_CREDENTIAL' => "{$prefix}/users/{$externalRef}/credential",
            default => "{$prefix}/users/{$externalRef}",
        };

        // Identity operations send only the fixed minimal field set. This also cleans jobs
        // queued before the payload was minimized (they may still hold HR / personal data).
        $jobPayload = (array) $syncJob->payload;
        if (in_array($syncJob->operation, ['CREATE_USER', 'ASSIGN_ACCESS', 'UPDATE_USER'], true)) {
            $jobPayload = array_intersect_key(
                $jobPayload,
                array_flip([...DataProjectionService::IDENTITY_FIELDS, 'roles'])
            );
        }

        // Attach idempotency key to payload for downstream deduplication
        $outboundPayload = array_merge($jobPayload, [
            'idempotencyKey' => $syncJob->idempotency_key,
        ]);

        $startTime = microtime(true);
        $statusCode = null;
        $responseBody = null;
        $errorMessage = null;

        try {
            // Decrypt authenticated credential payload on-the-fly immediately before outbound TLS transmission
            if (isset($outboundPayload['password_verifier_encrypted'])) {
                try {
                    $outboundPayload['password_verifier'] = Crypt::decryptString($outboundPayload['password_verifier_encrypted']);
                    unset($outboundPayload['password_verifier_encrypted']);
                } catch (\Throwable $e) {
                    Log::critical("Decryption failed for sync_job [{$syncJob->id}]: " . $e->getMessage());
                    throw new Exception('Credential payload decryption failed: unauthenticated or corrupted cipher.');
                }
            }

            $client = $this->clientFactory->make($project, timeoutSeconds: 10)
                ->withHeaders([
                    'X-GIAM-Idempotency-Key' => $syncJob->idempotency_key,
                ]);

            $response = match ($syncJob->operation) {
                'CREATE_USER' => $client->post($endpoint, $outboundPayload),
                'UPDATE_USER' => $client->put($endpoint, $outboundPayload),
                'ASSIGN_ACCESS' => $client->patch($endpoint, $outboundPayload),
                'REVOKE_ACCESS' => $client->delete($endpoint, $outboundPayload),
                'DEACTIVATE_USER', 'REACTIVATE_USER' => $client->post($endpoint, $outboundPayload),
                'SYNC_CREDENTIAL' => $client->put($endpoint, $outboundPayload),
                default => throw new Exception("Unsupported operation [{$syncJob->operation}]"),
            };

            // The project has no account for this person (never created, or unlinked since):
            // create it. The duplicate check on create still applies.
            $createdInstead = $syncJob->operation === 'ASSIGN_ACCESS' && $response->status() === 404;
            if ($createdInstead) {
                $response = $client->post("{$prefix}/users", $outboundPayload);
            }

            $statusCode = $response->status();
            $responseBody = Str::limit($response->body(), 2000, '');

            if ($response->successful()) {
                // Sensitive credential redaction: purge verifier and encrypted ciphertext from durable outbox payload upon verified delivery
                $cleanPayload = $syncJob->payload;
                if (is_array($cleanPayload)) {
                    unset($cleanPayload['password_verifier']);
                    if (isset($cleanPayload['password_verifier_encrypted'])) {
                        $cleanPayload['password_verifier_encrypted'] = '[REDACTED_POST_SYNC]';
                    }
                }

                $syncJob->update([
                    'status' => 'SUCCESS',
                    'payload' => $cleanPayload,
                    'http_status_code' => $statusCode,
                    'response_body' => $responseBody,
                    'last_error' => null,
                    'next_retry_at' => null,
                    'processed_at' => now(),
                ]);

                // Update business state in user_project_access (preserving REVOKED status)
                $access = UserProjectAccess::where('user_id', $syncJob->user_id)
                    ->where('project_id', $syncJob->project_id)
                    ->first();

                if ($access) {
                    if (in_array($syncJob->operation, ['CREATE_USER', 'ASSIGN_ACCESS'])) {
                        if ($access->status !== 'REVOKED') {
                            $access->status = 'ACTIVE';
                            $access->save();
                        }
                    } elseif ($syncJob->operation === 'REVOKE_ACCESS') {
                        $access->status = 'REVOKED';
                        $access->save();
                    } elseif ($syncJob->operation === 'DEACTIVATE_USER') {
                        if (isset($syncJob->payload['is_active']) && ! $syncJob->payload['is_active']) {
                            $access->status = 'SUSPENDED';
                            $access->save();
                        }
                    }
                }

                // The project kept the role an account already had: record that role, not ours.
                if ($access && $response->json('roles_applied') === false) {
                    $this->adoptProjectRole($syncJob, $access, (array) $response->json('role_ids'));
                }

                // Push the user's own (bcrypt) password after CREATE_USER / ASSIGN_ACCESS when the project
                // accepts GIAM passwords. A temporary password is never sent: until the user sets their
                // own password in GIAM, the project keeps its current password for them.
                if (in_array($syncJob->operation, ['CREATE_USER', 'ASSIGN_ACCESS']) && $user
                    && $sendsPasswords
                    && ! DataProjectionService::isTemporaryPassword($user)
                    && DataProjectionService::isPushableVerifier($user->password)) {
                    $credPayload = [
                        'credential_version' => $user->credential_version ?? 1,
                        'password_verifier' => $user->password,
                    ];

                    $credFailedReason = null;
                    try {
                        $credResponse = $client->put("{$prefix}/users/{$externalRef}/credential", $credPayload);
                        if (! $credResponse->successful()) {
                            $credFailedReason = "HTTP {$credResponse->status()}: " . Str::limit($credResponse->body(), 500, '');
                        }
                    } catch (\Exception $e) {
                        $credFailedReason = $e->getMessage();
                    }

                    if ($credFailedReason !== null) {
                        Log::warning("Initial credential push failed for user {$user->id}, queuing SYNC_CREDENTIAL retry: {$credFailedReason}");
                        $retryPayload = [
                            'giam_user_id' => $user->id,
                            'externalRef' => $externalRef,
                            'username' => $user->username,
                            'credential_version' => $user->credential_version ?? 1,
                            'password_verifier_encrypted' => Crypt::encryptString($user->password),
                        ];

                        $retryJob = SyncJob::create([
                            'idempotency_key' => (string) Str::uuid(),
                            'user_id' => $user->id,
                            'project_id' => $project->id,
                            'operation' => 'SYNC_CREDENTIAL',
                            'payload' => $retryPayload,
                            'status' => 'RETRYING',
                            'attempt_count' => 1,
                            'max_attempts' => 5,
                            'last_error' => $credFailedReason,
                            'next_retry_at' => now()->addMinute(),
                        ]);
                        \App\Jobs\ExecuteSyncJob::dispatch($retryJob)->delay(now()->addMinute())->afterCommit();
                    }
                }

                $this->auditLogger->log(
                    action: 'PROVISIONING_SYNC_SUCCESS',
                    entityType: 'SyncJob',
                    entityId: (string) $syncJob->id,
                    beforeData: null,
                    afterData: [
                        'operation' => $syncJob->operation,
                        'http_status' => $statusCode,
                        'idempotency_key' => $syncJob->idempotency_key,
                        'latency_ms' => round((microtime(true) - $startTime) * 1000),
                    ],
                    status: 'SUCCESS',
                    projectId: $project->id,
                    actorUserId: null
                );

                return true;
            }

            $errorMessage = "Downstream API responded with HTTP {$statusCode}: {$responseBody}";
        } catch (Exception $e) {
            $errorMessage = $e->getMessage();
        }

        // 409 on create = the project already has this person as a local user. With a connector,
        // creating is never repeated: the account is linked, or left for an admin to link.
        if ($statusCode === 409 && $user
            && ($syncJob->operation === 'CREATE_USER' || ($createdInstead ?? false))) {
            $outcome = $this->resolveExistingProjectUser($syncJob, $project, $user, $responseBody);
            if ($outcome !== null) {
                return $outcome;
            }
        }

        // Handle Failure & Stated Exponential Backoff: 1m, 2m, 5m, 15m, then FAILED
        $isMaxAttempts = ($newAttempt >= $syncJob->max_attempts);
        $nextStatus = $isMaxAttempts ? 'FAILED' : 'RETRYING';
        $nextRetryAt = null;

        if (! $isMaxAttempts) {
            $delays = [
                1 => 60,    // 1m
                2 => 120,   // 2m
                3 => 300,   // 5m
                4 => 900,   // 15m
            ];
            $delaySeconds = $delays[$newAttempt] ?? 900;
            $nextRetryAt = now()->addSeconds($delaySeconds);
        }

        $syncJob->update([
            'status' => $nextStatus,
            'http_status_code' => $statusCode,
            'response_body' => $responseBody,
            'last_error' => $errorMessage,
            'next_retry_at' => $nextRetryAt,
            'processed_at' => $isMaxAttempts ? now() : null,
        ]);

        $this->auditLogger->log(
            action: $isMaxAttempts ? 'PROVISIONING_SYNC_PERMANENTLY_FAILED' : 'PROVISIONING_SYNC_FAILED',
            entityType: 'SyncJob',
            entityId: (string) $syncJob->id,
            beforeData: null,
            afterData: [
                'operation' => $syncJob->operation,
                'attempt' => $newAttempt,
                'max_attempts' => $syncJob->max_attempts,
                'status' => $nextStatus,
                'http_status' => $statusCode,
                'idempotency_key' => $syncJob->idempotency_key,
                'next_retry_at' => $nextRetryAt?->toIso8601String(),
            ],
            status: 'FAILED',
            projectId: $project->id,
            metadata: ['error' => $errorMessage]
        );

        return false;
    }

    /**
     * Project roles belong to the project. When it reports that it left an account's roles as
     * they were, GIAM shows that role if exactly one of them is in its catalogue.
     *
     * @param array<int, string|int> $externalRoleIds
     */
    protected function adoptProjectRole(SyncJob $syncJob, UserProjectAccess $access, array $externalRoleIds): void
    {
        $roles = \App\Models\ProjectRole::where('project_id', $syncJob->project_id)
            ->where('is_active', true)
            ->whereIn('external_role_id', array_map('strval', $externalRoleIds))
            ->get();

        if ($roles->count() === 1) {
            $role = $roles->first();
            $access->roles()->sync([$role->id => ['external_role_id' => $role->external_role_id]]);
        }

        $syncJob->update(['last_error' => 'The project kept the existing role of this account.']);
    }

    /**
     * Settle a "user already exists" answer through the project's connector.
     *
     * @return bool|null true = linked, false = an admin must link; null = no connector or the
     *                   project could not be reached, so the normal backoff applies.
     */
    protected function resolveExistingProjectUser(SyncJob $syncJob, \App\Models\Project $project, \App\Models\User $user, ?string $responseBody): ?bool
    {
        $hasConnector = \App\Models\ProjectConnectorConfig::where('project_id', $project->id)->where('is_enabled', true)->exists();
        if (! $hasConnector) {
            return null;
        }

        try {
            $result = app(\App\Services\Connectors\ProjectUserLinkService::class)->autoLink($project, $user);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if ($e->getStatusCode() >= 500) {
                Log::warning("Auto-link failed for sync_job [{$syncJob->id}]: " . $e->getMessage());

                return null;
            }
            $result = ['linked' => false, 'reason' => $e->getMessage()];
        } catch (\Throwable $e) {
            Log::warning("Auto-link failed for sync_job [{$syncJob->id}]: " . $e->getMessage());

            return null;
        }

        $linked = $result['linked'];
        $syncJob->update([
            'status' => $linked ? 'SUCCESS' : 'FAILED',
            'http_status_code' => 409,
            'response_body' => $responseBody,
            'last_error' => $linked
                ? 'Linked the existing project account; its details and role were kept.'
                : 'Needs manual linking (Link Project Users): ' . $result['reason'],
            'next_retry_at' => null,
            'processed_at' => now(),
        ]);

        $this->auditLogger->log(
            action: $linked ? 'PROJECT_USER_AUTO_LINKED' : 'PROJECT_USER_LINK_NEEDS_REVIEW',
            entityType: 'SyncJob',
            entityId: (string) $syncJob->id,
            beforeData: null,
            afterData: ['user_id' => $user->id] + $result,
            status: $linked ? 'SUCCESS' : 'FAILED',
            projectId: $project->id,
            actorUserId: null
        );

        return $linked;
    }
}
