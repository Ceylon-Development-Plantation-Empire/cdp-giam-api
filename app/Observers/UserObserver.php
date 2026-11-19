<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Auth\CredentialRegistryService;
use Illuminate\Validation\ValidationException;

/**
 * Model observer for User (employee accounts).
 *
 * Implements the Single Authoritative Writer pattern:
 * Performs read-only collision pre-validation against CredentialRegistryService
 * to provide structured HTTP 422 errors, while leaving authoritative database writes
 * to MySQL triggers on the `users` table (zero double-writing).
 */
class UserObserver
{
    public function __construct(
        protected CredentialRegistryService $registryService
    ) {}

    /**
     * Handle the User "saving" event.
     *
     * @throws ValidationException
     */
    public function saving(User $user): void
    {
        $principalId = $user->exists ? (string) $user->id : null;

        // 1. Validate username if changed or new
        if ($user->isDirty('username') && ! empty($user->username)) {
            if (! $this->registryService->isAvailable('username', $user->username, 'employee', $principalId)) {
                throw ValidationException::withMessages([
                    'username' => ["The username '{$user->username}' is already in use by another principal."],
                ]);
            }
        }

        // 2. Validate email if changed or new
        if ($user->isDirty('email') && ! empty($user->email)) {
            if (! $this->registryService->isAvailable('email', $user->email, 'employee', $principalId)) {
                throw ValidationException::withMessages([
                    'email' => ["The email '{$user->email}' is already in use by another principal."],
                ]);
            }
        }
    }
}
