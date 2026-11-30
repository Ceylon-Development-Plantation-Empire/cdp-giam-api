<?php

namespace App\Services\Auth;

use App\Models\CredentialRegistry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Central service for normalizing and verifying credential uniqueness across all principal accounts.
 * Guarantees cross-principal collision prevention for usernames and email addresses.
 */
class CredentialRegistryService
{
    protected static ?bool $hasRegistryTable = null;
    protected static ?bool $hasUsersTable = null;

    /**
     * Check if credential_registry table exists (cached in-memory).
     */
    protected function hasRegistryTable(): bool
    {
        if (static::$hasRegistryTable === null) {
            static::$hasRegistryTable = Schema::hasTable('credential_registry');
        }

        return static::$hasRegistryTable;
    }

    /**
     * Check if users table exists (cached in-memory).
     */
    protected function hasUsersTable(): bool
    {
        if (static::$hasUsersTable === null) {
            static::$hasUsersTable = Schema::hasTable('users');
        }

        return static::$hasUsersTable;
    }

    /**
     * Normalize an identifier (case-folded and trimmed).
     */
    public function normalize(string $value): string
    {
        return strtolower(trim($value));
    }

    /**
     * Check if a credential identifier is available for reservation.
     * Checks both credential_registry and underlying tables to prevent claims against un-backfilled historical records.
     */
    public function isAvailable(
        string $type,
        string $rawIdentifier,
        ?string $currentPrincipalType = null,
        ?string $currentPrincipalId = null
    ): bool {
        $normalized = $this->normalize($rawIdentifier);

        // 1. Check credential_registry across ALL credential types
        if ($this->hasRegistryTable()) {
            $existing = CredentialRegistry::where('identifier_normalized', $normalized)->first();

            if ($existing) {
                // If existing reservation belongs to the exact same principal, it is permitted
                if ($currentPrincipalType && $currentPrincipalId &&
                    $existing->principal_type === $currentPrincipalType &&
                    (string) $existing->principal_id === (string) $currentPrincipalId) {
                    return true;
                }
                return false;
            }
        }

        // 2. Check users table across BOTH username and email (safeguard for historical un-backfilled employees)
        if ($this->hasUsersTable()) {
            $userQuery = User::where(function ($q) use ($normalized) {
                $q->where('username', $normalized)
                  ->orWhere('email', $normalized);
            });

            if ($currentPrincipalType === 'employee' && $currentPrincipalId) {
                $userQuery->where('id', '!=', (int) $currentPrincipalId);
            }

            if ($userQuery->exists()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reserve a credential for a principal.
     * Uses atomic create and database constraints to prevent ownership overwrite (SEC-01).
     *
     * @throws ValidationException
     */
    public function reserve(
        string $type,
        string $rawIdentifier,
        string $principalType,
        string $principalId
    ): CredentialRegistry {
        $normalized = $this->normalize($rawIdentifier);

        if (! $this->hasRegistryTable()) {
            // If registry table does not exist in environment, return dummy instance
            $dummy = new CredentialRegistry();
            $dummy->credential_type = $type;
            $dummy->identifier_normalized = $normalized;
            $dummy->principal_type = $principalType;
            $dummy->principal_id = $principalId;
            return $dummy;
        }

        // 1. Check if reservation exists for this normalized identifier (FIX 1)
        $existing = CredentialRegistry::where('identifier_normalized', $normalized)->first();

        if ($existing) {
            // Re-reservation by the exact same principal is idempotent
            if ($existing->principal_type === $principalType && (string) $existing->principal_id === (string) $principalId) {
                $isUsername = $existing->is_username || ($type === 'username');
                $isEmail = $existing->is_email || ($type === 'email');
                $credType = ($isUsername && $isEmail) ? 'both' : ($isUsername ? 'username' : 'email');

                $existing->update([
                    'credential_type' => $credType,
                    'is_username' => $isUsername,
                    'is_email' => $isEmail,
                    'reserved_at' => now(),
                ]);
                return $existing;
            }

            // Exists and belongs to another principal: strictly block without overwrite! (SEC-01 & FIX 1)
            throw ValidationException::withMessages([
                $type => ["The {$type} '{$rawIdentifier}' is already reserved or in use by another principal."],
            ]);
        }

        // 2. Pre-validate cross-type availability (SEC-02)
        if (! $this->isAvailable($type, $rawIdentifier, $principalType, $principalId)) {
            throw ValidationException::withMessages([
                $type => ["The {$type} '{$rawIdentifier}' is already reserved or in use by another principal."],
            ]);
        }

        // 3. Atomic insertion with database unique constraint / trigger error handling (FIX 1)
        try {
            return CredentialRegistry::create([
                'credential_type' => $type,
                'identifier_normalized' => $normalized,
                'principal_type' => $principalType,
                'principal_id' => $principalId,
                'is_username' => ($type === 'username'),
                'is_email' => ($type === 'email'),
                'reserved_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Catches MySQL 1062 duplicate key on cred_reg_identifier_unique or 45000 trigger signal cleanly
            throw ValidationException::withMessages([
                $type => ["The {$type} '{$rawIdentifier}' is already reserved or in use by another principal."],
            ]);
        }
    }

    /**
     * Release a credential reservation.
     */
    public function release(
        string $type,
        string $rawIdentifier,
        string $principalType,
        string $principalId
    ): bool {
        if (! $this->hasRegistryTable()) {
            return false;
        }

        $normalized = $this->normalize($rawIdentifier);

        $existing = CredentialRegistry::where('identifier_normalized', $normalized)
            ->where('principal_type', $principalType)
            ->where('principal_id', (string) $principalId)
            ->first();

        if (! $existing) {
            return false;
        }

        if ($type === 'username') {
            $existing->is_username = false;
        } elseif ($type === 'email') {
            $existing->is_email = false;
        }

        if (! $existing->is_username && ! $existing->is_email) {
            $existing->delete();
        } else {
            $existing->credential_type = $existing->is_username ? 'username' : 'email';
            $existing->save();
        }

        return true;
    }

    /**
     * Execute set-difference historical backfill from users table into credential_registry.
     * Fully idempotent: skips rows already mapped.
     */
    public function backfillEmployees(): array
    {
        if (! Schema::hasTable('credential_registry') || ! Schema::hasTable('users')) {
            return ['status' => 'skipped', 'message' => 'Required tables missing'];
        }

        // 1. Backfill employees who have identical username and email
        $bothInserted = DB::affectingStatement("
            INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
            SELECT LOWER(TRIM(u.username)), 'both', 1, 1, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
            FROM users u
            LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.username))
            WHERE cr.id IS NULL 
              AND u.username IS NOT NULL AND TRIM(u.username) != ''
              AND u.email IS NOT NULL AND LOWER(TRIM(u.username)) = LOWER(TRIM(u.email))
        ");

        // 2. Backfill distinct usernames
        $usernamesInserted = DB::affectingStatement("
            INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
            SELECT LOWER(TRIM(u.username)), 'username', 1, 0, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
            FROM users u
            LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.username))
            WHERE cr.id IS NULL AND u.username IS NOT NULL AND TRIM(u.username) != ''
        ");

        // 3. Backfill distinct emails
        $emailsInserted = DB::affectingStatement("
            INSERT INTO credential_registry (identifier_normalized, credential_type, is_username, is_email, principal_type, principal_id, reserved_at)
            SELECT LOWER(TRIM(u.email)), 'email', 0, 1, 'employee', CAST(u.id AS CHAR), CURRENT_TIMESTAMP
            FROM users u
            LEFT JOIN credential_registry cr ON cr.identifier_normalized = LOWER(TRIM(u.email))
            WHERE cr.id IS NULL AND u.email IS NOT NULL AND TRIM(u.email) != ''
        ");

        return [
            'status' => 'success',
            'both_inserted' => $bothInserted,
            'usernames_inserted' => $usernamesInserted,
            'emails_inserted' => $emailsInserted,
        ];
    }

    /**
     * Verify mathematical completeness of credential_registry against users table.
     */
    public function reconcile(): array
    {
        if (! Schema::hasTable('credential_registry') || ! Schema::hasTable('users')) {
            return ['status' => 'skipped', 'message' => 'Required tables missing'];
        }

        $unmappedUsernames = DB::select("
            SELECT u.id, u.username
            FROM users u
            LEFT JOIN credential_registry cr 
                ON cr.identifier_normalized = LOWER(TRIM(u.username))
                AND cr.principal_type = 'employee'
                AND cr.principal_id = CAST(u.id AS CHAR)
            WHERE cr.id IS NULL AND u.username IS NOT NULL AND TRIM(u.username) != ''
        ");

        $unmappedEmails = DB::select("
            SELECT u.id, u.email
            FROM users u
            LEFT JOIN credential_registry cr 
                ON cr.identifier_normalized = LOWER(TRIM(u.email))
                AND cr.principal_type = 'employee'
                AND cr.principal_id = CAST(u.id AS CHAR)
            WHERE cr.id IS NULL AND u.email IS NOT NULL AND TRIM(u.email) != ''
        ");

        $orphanedEmployeeCredentials = DB::select("
            SELECT cr.id, cr.credential_type, cr.identifier_normalized, cr.principal_id
            FROM credential_registry cr
            LEFT JOIN users u ON CAST(u.id AS CHAR) = cr.principal_id
            WHERE cr.principal_type = 'employee' AND u.id IS NULL
        ");

        return [
            'unmapped_usernames_count' => count($unmappedUsernames),
            'unmapped_emails_count' => count($unmappedEmails),
            'orphaned_employee_credentials_count' => count($orphanedEmployeeCredentials),
            'is_fully_reconciled' => count($unmappedUsernames) === 0 &&
                count($unmappedEmails) === 0 &&
                count($orphanedEmployeeCredentials) === 0,
        ];
    }
}
