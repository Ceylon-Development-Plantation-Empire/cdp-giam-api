<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Signs a user out of GIAM everywhere. A GIAM login has three parts, and all three must end:
 *  1. JWT cookies / bearer tokens   -> revoked by user (SimpleJwtService::revokeAllForUser)
 *  2. Web sessions (database driver) -> rows deleted from the session table
 *  3. "Remember me" cookies         -> remember_token rotated, so old cookies no longer match
 *
 * Used whenever a password or username changes. Project sessions (e.g. a Centrix JWT) are
 * owned by the project and are not touched here.
 */
class SessionRevocationService
{
    public function __construct(protected AuditLoggerService $auditLogger) {}

    public function revokeAll(User $user, string $reason, ?User $actor = null): int
    {
        // Delete stored web sessions whenever the session table exists (not only when the current
        // process uses the database driver), so no stored session outlives the password.
        $webSessions = 0;
        $table = config('session.table', 'sessions');
        if (Schema::hasTable($table)) {
            $webSessions = DB::table($table)->where('user_id', $user->id)->delete();
        }

        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        SimpleJwtService::revokeAllForUser($user->id);

        $this->auditLogger->log(
            action: 'USER_SESSIONS_REVOKED',
            entityType: 'User',
            entityId: (string) $user->id,
            beforeData: null,
            afterData: [
                'reason' => $reason,
                'web_sessions_ended' => $webSessions,
                'jwt_revoked' => true,
                'remember_me_reset' => true,
            ],
            status: 'SUCCESS',
            actorUserId: $actor?->id ?? $user->id
        );

        return $webSessions;
    }
}
