<?php

namespace App\Services\Rbac;

use App\Exceptions\PrivilegeEscalationException;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Centralized service governing GIAM Internal RBAC permission grantability,
 * role assignment privilege escalation boundaries, and administrative self-lockout prevention.
 *
 * All authorization and anti-escalation rules are strictly permission-based (never role-name based).
 */
class PermissionGrantAuthorityService
{
    public const CRITICAL_ADMIN_PERMISSIONS = ['GIAM_ROLE_MANAGE', 'GIAM_ROLE_VIEW'];

    /**
     * Check if an actor has authority to manage admin users (create, update, deactivate, or convert).
     * Requires both the specific user-management permission and GIAM_ROLE_MANAGE.
     */
    public function canManageAdminUser(?User $actor, string $requiredUserPermission = 'USER_CREATE'): bool
    {
        if (! $actor) {
            return false;
        }

        return $actor->checkPermissionTo($requiredUserPermission, 'web')
            && $actor->checkPermissionTo('GIAM_ROLE_MANAGE', 'web');
    }

    /**
     * Get all unique effective permission names held by the actor across all assigned roles and direct grants.
     *
     * @param User $actor
     * @return Collection<int, string>
     */
    public function getEffectivePermissions(User $actor): Collection
    {
        return $actor->getAllPermissions()->pluck('name')->unique()->values();
    }

    /**
     * Determine if an actor has grant authority for a single permission.
     */
    public function canGrantPermission(?User $actor, string $permissionName): bool
    {
        if (! $actor) {
            return false;
        }

        return $this->getEffectivePermissions($actor)->contains($permissionName);
    }

    /**
     * Determine if an actor has grant authority for a set of permissions.
     * Enforces: requested_permissions ⊆ actor_effective_permissions.
     *
     * @param User|null $actor
     * @param array<int, string> $requestedPermissionNames
     * @return bool
     */
    public function canGrantPermissions(?User $actor, array $requestedPermissionNames): bool
    {
        if (! $actor) {
            return false;
        }

        $effective = $this->getEffectivePermissions($actor)->toArray();

        return empty(array_diff($requestedPermissionNames, $effective));
    }

    /**
     * Validate that the actor has the authority to grant the requested permissions.
     * Throws 403 Forbidden if privilege escalation is detected.
     *
     * @param User|null $actor
     * @param array<int, string> $requestedPermissionNames
     * @throws HttpException
     */
    public function validatePermissionGrant(?User $actor, array $requestedPermissionNames): void
    {
        if (! $actor) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        $effective = $this->getEffectivePermissions($actor)->toArray();
        $unheld = array_diff($requestedPermissionNames, $effective);

        if (! empty($unheld)) {
            throw new PrivilegeEscalationException(
                'Privilege escalation rejected: you cannot grant permissions beyond your own authority: ' . implode(', ', $unheld),
                rule: 'GRANT_UNHELD_PERMISSIONS',
                actorId: $actor->id,
                unheldPermissions: array_values($unheld),
            );
        }
    }

    /**
     * Determine if an actor is authorized to assign a collection of canonical Role models.
     * Pure subset rule: every permission in every target role must be held by the actor.
     *
     * @param User|null $actor
     * @param Collection<int, Role> $targetRoles
     * @return bool
     */
    public function canAssignRoles(?User $actor, Collection $targetRoles): bool
    {
        if (! $actor) {
            return false;
        }

        $effective = $this->getEffectivePermissions($actor)->toArray();

        foreach ($targetRoles as $role) {
            if (! $role->relationLoaded('permissions')) {
                $role->load('permissions');
            }

            $rolePerms = $role->permissions->pluck('name')->toArray();
            if (! empty(array_diff($rolePerms, $effective))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate role assignment to prevent privilege escalation.
     * Enforces: for every target role, role_permissions ⊆ actor_effective_permissions.
     *
     * @param User|null $actor
     * @param Collection<int, Role> $targetRoles
     * @param User|null $targetUser
     * @throws HttpException
     */
    public function validateRoleAssignment(?User $actor, Collection $targetRoles, ?User $targetUser = null): void
    {
        if (! $actor) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        $effective = $this->getEffectivePermissions($actor)->toArray();

        foreach ($targetRoles as $role) {
            if (! $role->relationLoaded('permissions')) {
                $role->load('permissions');
            }

            $rolePerms = $role->permissions->pluck('name')->toArray();
            $unheld = array_diff($rolePerms, $effective);

            if (! empty($unheld)) {
                throw new PrivilegeEscalationException(
                    "Privilege escalation rejected: target role [{$role->name}] contains permissions beyond your authority: " . implode(', ', $unheld),
                    rule: 'ASSIGN_STRONGER_ROLE',
                    actorId: $actor->id,
                    targetUserId: $targetUser?->id,
                    targetRole: $role->name,
                    unheldPermissions: array_values($unheld),
                );
            }
        }
    }

    /**
     * Prevent an actor from editing, deactivating, resetting, or restoring a target user
     * who holds permissions that the actor does not possess.
     *
     * @throws HttpException
     */
    public function validateTargetUserAuthority(?User $actor, User $targetUser): void
    {
        if (! $actor) {
            throw new HttpException(401, 'Unauthenticated.');
        }

        if ($actor->id === $targetUser->id) {
            return;
        }

        $actorPerms = $this->getEffectivePermissions($actor)->toArray();
        $targetPerms = $this->getEffectivePermissions($targetUser)->toArray();
        $unheld = array_diff($targetPerms, $actorPerms);

        if (! empty($unheld)) {
            throw new PrivilegeEscalationException(
                // The caller is not told which permissions the account holds; the audit row keeps the list
                'Permission denied: this account holds permissions beyond your authority.',
                rule: 'CHANGE_STRONGER_USER',
                actorId: $actor->id,
                targetUserId: $targetUser->id,
                unheldPermissions: array_values($unheld),
            );
        }
    }

    /**
     * The one rule for "may $actor change $target's account?", shared by the user page,
     * the employee page and the bulk import.
     * Admin accounts (or accounts being made admin) also need GIAM_ROLE_MANAGE,
     * and nobody may change a user who holds permissions they do not hold.
     *
     * @throws HttpException
     */
    public function authorizeUserChange(?User $actor, User $target, string $permission, bool $makingAdmin = false): void
    {
        if (($makingAdmin || $target->user_type === 'admin') && ! $this->canManageAdminUser($actor, $permission)) {
            throw new PrivilegeEscalationException(
                "Permission denied: {$permission} and GIAM_ROLE_MANAGE are required to manage admin users.",
                rule: 'MANAGE_ADMIN_WITHOUT_ROLE_MANAGE',
                actorId: $actor?->id,
                targetUserId: $target->exists ? $target->id : null,
            );
        }

        $this->validateTargetUserAuthority($actor, $target);
    }

    /**
     * Non-throwing version of the authorizeUserChange() rules, for screens deciding whether to
     * show Edit / Deactivate / password actions on a user (each action still needs its own permission).
     * True when the actor is the target, or the target is not stronger than the actor and,
     * for admin accounts, the actor also holds GIAM_ROLE_MANAGE.
     */
    public function canChangeUser(?User $actor, User $target): bool
    {
        if (! $actor) {
            return false;
        }
        if ($actor->id === $target->id) {
            return true;
        }
        if ($target->user_type === 'admin' && ! $actor->checkPermissionTo('GIAM_ROLE_MANAGE', 'web')) {
            return false;
        }

        return $this->getEffectivePermissions($target)->diff($this->getEffectivePermissions($actor))->isEmpty();
    }

    /**
     * Prevent self-lockout and global lockout when modifying permissions of an existing role.
     * Blocks removing GIAM_ROLE_MANAGE or GIAM_ROLE_VIEW if:
     * 1. It removes the actor's own GIAM_ROLE_MANAGE capability, OR
     * 2. It would leave NO active, non-deleted user in the system with that permission.
     *
     * @param User $actor
     * @param Role $targetRole
     * @param array<int, string> $newPermissionNames
     * @throws HttpException
     */
    public function validatePermissionSelfLockout(User $actor, Role $targetRole, array $newPermissionNames): void
    {
        if ($actor->hasRole($targetRole->name) && $actor->checkPermissionTo('GIAM_ROLE_MANAGE', 'web')) {
            $otherRoles = $actor->roles()->where('id', '!=', $targetRole->id)->with('permissions')->get();
            $otherPerms = $otherRoles->flatMap(fn ($r) => $r->permissions->pluck('name'))->unique();
            $directPerms = $actor->getDirectPermissions()->pluck('name');

            $resultingPerms = $otherPerms->merge($directPerms)->merge($newPermissionNames)->unique();

            if (! $resultingPerms->contains('GIAM_ROLE_MANAGE')) {
                throw new HttpException(
                    403,
                    'Self-lockout rejected: this modification would remove your own GIAM_ROLE_MANAGE capability.'
                );
            }
        }

        if (! $targetRole->relationLoaded('permissions')) {
            $targetRole->load('permissions');
        }
        $currentRolePerms = $targetRole->permissions->pluck('name')->toArray();

        foreach (self::CRITICAL_ADMIN_PERMISSIONS as $criticalPerm) {
            if (in_array($criticalPerm, $currentRolePerms, true) && ! in_array($criticalPerm, $newPermissionNames, true)) {
                $hasOtherActiveHolder = User::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($targetRole, $criticalPerm) {
                        $q->whereHas('roles', function ($rq) use ($targetRole, $criticalPerm) {
                            $rq->where('roles.id', '!=', $targetRole->id)
                                ->whereHas('permissions', fn ($pq) => $pq->where('name', $criticalPerm));
                        })->orWhereHas('permissions', fn ($pq) => $pq->where('name', $criticalPerm));
                    })
                    ->exists();

                if (! $hasOtherActiveHolder) {
                    throw new HttpException(
                        409,
                        "Lock-out rejected: removing {$criticalPerm} from [{$targetRole->name}] would leave no active user with {$criticalPerm}."
                    );
                }
            }
        }
    }

    /**
     * Prevent self-lockout and global lockout when updating a user's roles (PUT /users/{id}).
     *
     * @param User $actor
     * @param User|null $targetUser
     * @param Collection<int, Role> $newRoles
     * @throws HttpException
     */
    public function validateUserRoleSelfLockout(User $actor, ?User $targetUser, Collection $newRoles): void
    {
        if (! $targetUser) {
            return;
        }

        foreach ($newRoles as $role) {
            if (! $role->relationLoaded('permissions')) {
                $role->load('permissions');
            }
        }

        $directPerms = $targetUser->getDirectPermissions()->pluck('name');
        $resultingPerms = $newRoles->flatMap(fn ($r) => $r->permissions->pluck('name'))->merge($directPerms)->unique();

        if ($actor->id === $targetUser->id && $actor->checkPermissionTo('GIAM_ROLE_MANAGE', 'web')) {
            if (! $resultingPerms->contains('GIAM_ROLE_MANAGE')) {
                throw new HttpException(
                    403,
                    'Self-lockout rejected: you cannot remove your own GIAM_ROLE_MANAGE capability.'
                );
            }
        }

        foreach (self::CRITICAL_ADMIN_PERMISSIONS as $criticalPerm) {
            if ($targetUser->checkPermissionTo($criticalPerm, 'web') && ! $resultingPerms->contains($criticalPerm)) {
                if (! $this->hasAnotherActivePermissionHolder($targetUser->id, $criticalPerm)) {
                    throw new HttpException(
                        409,
                        "Lock-out rejected: removing {$criticalPerm} from user [{$targetUser->username}] would leave no active user with {$criticalPerm}."
                    );
                }
            }
        }
    }

    /**
     * Prevent deactivating or deleting the last active user holding GIAM_ROLE_MANAGE or GIAM_ROLE_VIEW.
     *
     * @throws HttpException
     */
    public function validateUserDeactivationLockout(User $targetUser): void
    {
        foreach (self::CRITICAL_ADMIN_PERMISSIONS as $criticalPerm) {
            if ($targetUser->checkPermissionTo($criticalPerm, 'web') && ! $this->hasAnotherActivePermissionHolder($targetUser->id, $criticalPerm)) {
                throw new HttpException(
                    409,
                    "Lock-out rejected: deactivating user [{$targetUser->username}] would leave no active user with {$criticalPerm}."
                );
            }
        }
    }

    /**
     * Prevent an admin password reset or username change on the last active GIAM_ROLE_MANAGE holder.
     * Both actions revoke all sessions; a failed temp-password delivery or forgotten username
     * would then leave nobody able to manage GIAM roles.
     *
     * @throws HttpException
     */
    public function validateCredentialChangeLockout(User $targetUser, string $actionLabel): void
    {
        if ($targetUser->checkPermissionTo('GIAM_ROLE_MANAGE', 'web')
            && ! $this->hasAnotherActivePermissionHolder($targetUser->id, 'GIAM_ROLE_MANAGE')) {
            throw new HttpException(
                409,
                "Lock-out rejected: {$actionLabel} for user [{$targetUser->username}] is blocked because they are the last active user with GIAM_ROLE_MANAGE."
            );
        }
    }

    protected function hasAnotherActivePermissionHolder(int $excludedUserId, string $permissionName): bool
    {
        return User::query()
            ->where('id', '!=', $excludedUserId)
            ->where('is_active', true)
            ->where(function ($q) use ($permissionName) {
                $q->whereHas('roles.permissions', fn ($pq) => $pq->where('name', $permissionName))
                    ->orWhereHas('permissions', fn ($pq) => $pq->where('name', $permissionName));
            })
            ->exists();
    }
}
