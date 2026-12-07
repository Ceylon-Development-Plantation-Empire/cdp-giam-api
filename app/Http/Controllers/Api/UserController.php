<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Requests\User\UpdateUserStatusRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Auth\PasswordSecurityService;
use App\Services\Rbac\PermissionGrantAuthorityService;
use App\Services\User\UserCreationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(
        protected UserCreationService $userCreationService,
        protected AuditLoggerService $auditLogger,
        protected PermissionGrantAuthorityService $grantAuthorityService,
        protected PasswordSecurityService $securityService
    ) {}

    /**
     * Display a listing of users.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = User::with(['employee', 'roles', 'permissions']);

        // Deactivated (soft-deleted) accounts are listed only when asked for, so they can be reactivated
        if ($request->boolean('deactivated')) {
            $query->onlyTrashed();
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('username', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('employee_code', 'like', "%{$search}%");
            });
        }

        if ($userType = $request->input('user_type')) {
            $query->where('user_type', $userType);
        }

        // GIAM administrators hold at least one GIAM permission (through a role or directly);
        // everyone else is a project user. Same rule the portal uses to show the admin menus.
        $giamAccess = $request->input('giam_access');
        if (in_array($giamAccess, ['admin', 'project'], true)) {
            $holdsPermission = function ($q) {
                $q->whereHas('roles.permissions')->orWhereHas('permissions');
            };
            $giamAccess === 'admin'
                ? $query->where($holdsPermission)
                : $query->whereNot($holdsPermission);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->has('can_login')) {
            $query->where('can_login', $request->boolean('can_login'));
        }

        $perPage = $this->perPage($request);
        $users = $query->orderBy('created_at', 'desc')
                       ->paginate($perPage);

        return UserResource::collection($users);
    }

    /**
     * Store a newly created user.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        if ($request->input('user_type') === 'admin' && ! $this->grantAuthorityService->canManageAdminUser($request->user(), 'USER_CREATE')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Permission denied: USER_CREATE and GIAM_ROLE_MANAGE are required to create admin users.',
            ], 403);
        }

        $user = $this->userCreationService->createUser(
            $request->validated(),
            $request->user()
        );

        return (new UserResource($user))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Resolve a user by numeric ID or username without MySQL string-to-int coercion.
     */
    protected function findUser(int|string $id, array $with = [], bool $withTrashed = false): User
    {
        $query = $withTrashed ? User::withTrashed() : User::query();
        if (! empty($with)) {
            $query->with($with);
        }

        return ctype_digit((string) $id)
            ? $query->where('id', (int) $id)->firstOrFail()
            : $query->where('username', (string) $id)->firstOrFail();
    }

    /**
     * Display the specified user.
     */
    public function show(int|string $id): UserResource
    {
        return new UserResource($this->findUser($id, ['employee', 'roles', 'permissions']));
    }

    /**
     * Update the specified user.
     */
    public function update(UpdateUserRequest $request, int|string $id): UserResource
    {
        $user = $this->findUser($id);

        $this->grantAuthorityService->authorizeUserChange(
            $request->user(), $user, 'USER_UPDATE', $request->input('user_type') === 'admin'
        );

        $updated = $this->userCreationService->updateUser(
            $user,
            $request->validated(),
            $request->user()
        );

        return new UserResource($updated);
    }

    /**
     * Remove / deactivate the specified user.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $user = $this->findUser($id);
        $this->grantAuthorityService->authorizeUserChange($request->user(), $user, 'USER_DEACTIVATE');
        $this->grantAuthorityService->validateUserDeactivationLockout($user);

        $beforeData = $user->toArray();

        \Illuminate\Support\Facades\DB::transaction(function () use ($user, $request) {
            $user->update(['is_active' => false, 'can_login' => false]);
            $user->delete();
            \App\Services\Auth\SimpleJwtService::revokeAllForUser($user->id);

            // Security rule: Explicitly revoke all active project accesses and dispatch downstream outbox sync jobs
            $activeAccesses = \App\Models\UserProjectAccess::with('project.integration')
                ->where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->get();

            foreach ($activeAccesses as $access) {
                $access->update([
                    'status' => 'REVOKED',
                    'revoked_by' => $request->user()?->id,
                    'revoked_at' => now(),
                    'revocation_reason' => 'User account deactivated / soft-deleted',
                ]);

                // Create downstream outbox de-provisioning job
                $syncJob = \App\Models\SyncJob::create([
                    'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $access->project_id,
                    'operation' => 'REVOKE_ACCESS',
                    'payload' => [
                        'giam_user_id' => $user->id,
                        'externalRef' => $user->employee_code ?: (string) $user->id,
                        'username' => $user->username,
                        'revocation_reason' => 'User account deactivated / soft-deleted',
                    ],
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
            }
        });

        $this->auditLogger->log(
            action: 'USER_DEACTIVATED',
            entityType: 'User',
            entityId: (string) $user->id,
            beforeData: $beforeData,
            afterData: null,
            status: 'SUCCESS',
            actorUserId: $request->user()?->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'User deactivated successfully and project revocations queued.',
        ]);
    }

    /**
     * Update the active and login status of the specified user.
     */
    public function updateStatus(UpdateUserStatusRequest $request, int|string $id): UserResource
    {
        $user = $this->findUser($id);
        $this->grantAuthorityService->authorizeUserChange($request->user(), $user, 'USER_DEACTIVATE');

        $updated = $this->userCreationService->updateUserStatus(
            $user,
            $request->validated(),
            $request->user()
        );

        return new UserResource($updated);
    }

    /**
     * Regenerate and resend initial credentials to the user.
     */
    public function resendCredentials(Request $request, int|string $id): JsonResponse
    {
        $user = $this->findUser($id);
        $this->grantAuthorityService->authorizeUserChange($request->user(), $user, 'USER_UPDATE');

        $result = $this->userCreationService->resendCredentials($user, $request->user());

        return response()->json($result);
    }

    /**
     * Admin reset password for any user (staff or admin) with required reason and anti-escalation guard.
     */
    public function resetPassword(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $user = $this->findUser($id);
        $this->grantAuthorityService->validateTargetUserAuthority($request->user(), $user);
        $this->grantAuthorityService->validateCredentialChangeLockout($user, 'password reset');

        $result = $this->userCreationService->adminResetPassword($user, trim($validated['reason']), $request->user());

        return response()->json($result);
    }

    /**
     * Admin change username for any user (staff or admin) with required reason and anti-escalation guard.
     */
    public function updateUsername(Request $request, int|string $id): UserResource
    {
        $user = $this->findUser($id);
        $this->grantAuthorityService->validateTargetUserAuthority($request->user(), $user);

        $validated = $request->validate([
            'username' => [
                'required',
                'string',
                'min:3',
                'max:50',
                'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($user->id),
            ],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $this->grantAuthorityService->validateCredentialChangeLockout($user, 'username change');

        $updated = $this->userCreationService->adminChangeUsername(
            $user,
            trim($validated['username']),
            trim($validated['reason']),
            $request->user()
        );

        return new UserResource($updated);
    }

    /**
     * Restore a soft-deleted user account and restore active status.
     */
    public function restore(Request $request, int|string $id): JsonResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $id) {
            $query = User::withTrashed()->lockForUpdate();
            $user = ctype_digit((string) $id)
                ? $query->where('id', (int) $id)->firstOrFail()
                : $query->where('username', (string) $id)->firstOrFail();

            $this->grantAuthorityService->authorizeUserChange($request->user(), $user, 'USER_DEACTIVATE');

            if (! $user->trashed()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'User account is not soft-deleted.',
                ], 422);
            }

            $beforeData = $user->toArray();
            $user->restore();
            $user->is_active = true;
            $user->can_login = true;
            $user->must_change_password = true; // Security policy: returning employee must set new password
            $user->failed_login_attempts = 0;
            $user->lockout_until = null;
            $user->save();

            // Invalidate any pre-restoration tokens or credentials
            \App\Services\Auth\SimpleJwtService::revokeAllForUser($user->id);

            // Note: Historical project access entitlements remain REVOKED to prevent silent privilege escalation.
            // Any project access re-entitlement requires explicit assignment by an authorized administrator.

            $this->auditLogger->log(
                action: 'USER_RESTORED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: $beforeData,
                afterData: $user->fresh()->toArray(),
                status: 'SUCCESS',
                actorUserId: $request->user()?->id,
                request: $request
            );

            return response()->json([
                'status' => 'success',
                'message' => 'User account restored successfully.',
                'data' => new UserResource($user->fresh(['employee', 'roles', 'permissions'])),
            ]);
        });
    }
}
