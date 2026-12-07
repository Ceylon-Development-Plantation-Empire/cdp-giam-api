<?php

namespace App\Exceptions;

use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Thrown when an actor tries to gain or hand out more power than they hold
 * (grant unheld permissions, assign a stronger role, change a stronger user, manage admins
 * without GIAM_ROLE_MANAGE). Always HTTP 403.
 *
 * The audit row (PRIVILEGE_ESCALATION_BLOCKED) is written by audit(), which the exception
 * handler calls when the error response is built: after any surrounding DB transaction has
 * rolled back, so the audit row is not lost with it.
 */
class PrivilegeEscalationException extends HttpException
{
    /**
     * @param string $rule Short rule name, e.g. GRANT_UNHELD_PERMISSIONS
     * @param array<int, string> $unheldPermissions
     */
    public function __construct(
        string $message,
        public readonly string $rule,
        public readonly ?int $actorId = null,
        public readonly ?int $targetUserId = null,
        public readonly ?string $targetRole = null,
        public readonly array $unheldPermissions = [],
    ) {
        parent::__construct(403, $message);
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function audit(array $extra = []): void
    {
        try {
            $target = $this->targetUserId ? User::withTrashed()->find($this->targetUserId) : null;
            $request = request();

            app(AuditLoggerService::class)->log(
                action: 'PRIVILEGE_ESCALATION_BLOCKED',
                entityType: $this->targetUserId ? 'User' : ($this->targetRole ? 'Role' : 'User'),
                entityId: (string) ($this->targetUserId ?? $this->targetRole ?? 'unknown'),
                beforeData: null,
                afterData: array_filter([
                    'rule' => $this->rule,
                    'message' => $this->getMessage(),
                    'target_user_id' => $this->targetUserId,
                    'target_username' => $target?->username,
                    'target_role' => $this->targetRole,
                    'unheld_permissions' => $this->unheldPermissions ?: null,
                    'method' => $request?->method(),
                    'path' => $request?->path(),
                ] + $extra, fn ($v) => $v !== null),
                status: 'FAILED',
                actorUserId: $this->actorId
            );
        } catch (Throwable $e) {
            // Never let audit failure change the 403 the caller gets.
            report($e);
        }
    }
}
