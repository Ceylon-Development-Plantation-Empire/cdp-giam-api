<?php

namespace App\Services\Rbac;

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
            throw new HttpException(
                403,
                'Privilege escalation rejected: you cannot grant permissions beyond your own authority: ' . implode(', ', $unheld)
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
                throw new HttpException(
                    403,
                    "Privilege escalation rejected: target role [{$role->name}] contains permissions beyond your authority: " . implode(', ', $unheld)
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
            throw new HttpException(
                403,
                'Privilege escalation rejected: target user holds permissions beyond your authority: ' . implode(', ', $unheld)
            );
        }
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
