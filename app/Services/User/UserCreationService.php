<?php

namespace App\Services\User;

use App\Mail\NewAccountCredentialsMail;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\ProjectAccessAssignmentService;
use App\Services\Audit\AuditLoggerService;
use App\Services\Auth\PasswordSecurityService;
use App\Services\Integration\ProjectClientFactory;
use App\Services\Rbac\PermissionGrantAuthorityService;
use App\Services\Sync\DataProjectionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Service governing employee lifecycle, principal provisioning, internal Spatie RBAC assignment,
 * privilege escalation prevention, and transient credential delivery.
 */
class UserCreationService
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected ProjectAccessAssignmentService $projectAccessService,
        protected ProjectClientFactory $clientFactory,
        protected PasswordSecurityService $securityService,
        protected DataProjectionService $dataProjectionService,
        protected PermissionGrantAuthorityService $grantAuthorityService
    ) {}

    /**
     * Create an employee master record and optionally provision a linked GIAM Principal account.
     *
     * @param array<string, mixed> $data
     * @param User|null $actor
     * @return Employee
     * @throws HttpException
     */
    public function createEmployee(array $data, ?User $actor = null): Employee
    {
        $createdUser = null;
        $createdUserPassword = null;

        $employee = DB::transaction(function () use ($data, $actor, &$createdUser, &$createdUserPassword) {
            $employeeData = collect($data)->except([
                'create_user_account',
                'username',
                'password',
                'user_type',
                'can_login',
                'roles',
                'project_access',
                'requested_project_name',
                'nature_of_role',
            ])->toArray();

            $employee = Employee::create($employeeData);

            // Atomically create ProjectAccessRequest if provided by HR
            if (! empty($data['requested_project_name']) && ! empty($data['nature_of_role'])) {
                $submitterId = $actor ? $actor->id : \App\Models\User::first()?->id;
                if (! $submitterId) {
                    throw new \RuntimeException('Cannot submit project access request without an authenticated user.');
                }

                \App\Models\ProjectAccessRequest::create([
                    'employee_id' => $employee->id,
                    'requested_project_name' => trim($data['requested_project_name']),
                    'nature_of_role' => trim($data['nature_of_role']),
                    'status' => 'PENDING',
                    'submitted_by_user_id' => $submitterId,
                ]);
            }

            $this->auditLogger->log(
                action: 'EMPLOYEE_CREATED',
                entityType: 'Employee',
                entityId: $employee->employee_code,
                beforeData: null,
                afterData: $employee->toArray(),
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // If requested, provision linked login account
            if (! empty($data['create_user_account'])) {
                if (! $actor || ! $actor->hasPermissionTo('USER_CREATE', 'web')) {
                    throw new HttpException(403, 'Forbidden: You do not have permission to create user login accounts.');
                }

                $userType = $data['user_type'] ?? 'staff';
                // Same rules as the Add User page: admin accounts need role-management authority
                $this->assertMayCreateUserType($userType, $actor);
                $roles = $this->grantableRoles($data['roles'] ?? [], $actor);

                if (! empty($data['password'])) {
                    $this->securityService->enforcePasswordPolicy((string) $data['password']);
                }
                $rawPassword = $data['password'] ?? (! empty($employee->email)
                    ? $this->securityService->generateTemporaryPassword()
                    : $this->securityService->generateSmsTemporaryPassword());

                $user = User::create([
                    'employee_id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'name' => $employee->full_name,
                    'username' => $data['username'] ?? strtolower($employee->employee_code),
                    'email' => $employee->email,
                    'password' => Hash::make($rawPassword),
                    'user_type' => $userType,
                    'is_active' => $employee->is_active ?? true,
                    'can_login' => $data['can_login'] ?? true,
                    'must_change_password' => true,
                    'temp_password_expires_at' => now()->addHours((int) config('auth.temp_password_expiry_hours', 72)),
                    'password_changed_at' => now(),
                ]);

                $user->syncRoles($roles);

                $createdUser = $user;
                $createdUserPassword = $rawPassword;

                $this->auditLogger->log(
                    action: 'USER_CREATED',
                    entityType: 'User',
                    entityId: (string) $user->id,
                    beforeData: null,
                    afterData: $user->toArray(),
                    status: 'SUCCESS',
                    actorUserId: $actor?->id
                );

                // Phase B: Persist Project Access Assignments if provided
                if (! empty($data['project_access']) && is_array($data['project_access'])) {
                    if ($actor && ! $actor->hasPermissionTo('ACCESS_ASSIGN', 'web')) {
                        throw new HttpException(403, 'Forbidden: You do not have permission to assign project access.');
                    }

                    foreach ($data['project_access'] as $projectId => $assignments) {
                        // Every listed project needs exactly one role; assignAccess rejects a missing role (422).
                        $this->projectAccessService->assignAccess(
                            user: $user,
                            projectId: (int) $projectId,
                            roleIds: $assignments['roles'] ?? [],
                            actor: $actor ?? $user
                        );
                    }
                }
            }

            return $employee->load('user');
        });

        // After DB transaction commits: Deliver temporary password via email (preferred) or SMS
        if ($createdUser && $createdUserPassword) {
            if ($createdUser->must_change_password) {
                $this->securityService->deliverTemporaryPassword($createdUser, $createdUserPassword, false, $actor);
            } elseif (! empty($createdUser->email)) {
                $this->sendNewAccountEmailSafe($createdUser, $createdUserPassword, $actor);
            }
        }

        return $employee;
    }

    /**
     * Update an employee record, synchronize linked user attributes, and trigger downstream project syncs.
     *
     * @param Employee $employee
     * @param array<string, mixed> $data
     * @param User|null $actor
     * @return Employee
     * @throws \App\Exceptions\OptimisticLockException
     * @throws HttpException
     */
    public function updateEmployee(Employee $employee, array $data, ?User $actor = null): Employee
    {
        return DB::transaction(function () use ($employee, $data, $actor) {
            $employee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $beforeData = $employee->toArray();

            // Check version explicitly before update to ensure lock
            if (isset($data['version']) && (int) $data['version'] !== (int) $employee->version) {
                throw new \App\Exceptions\OptimisticLockException(
                    "Concurrency conflict on employees ID {$employee->id}: expected version {$data['version']}, but found {$employee->version}."
                );
            }

            // employee_code cannot be changed through edit/update
            if (isset($data['employee_code']) && $data['employee_code'] !== $employee->employee_code) {
                throw new HttpException(422, 'The employee code is immutable and cannot be changed.');
            }

            // Edits here are copied onto the linked login account, so guard that account like the user page does
            $linkedUser = $employee->user;
            if ($linkedUser) {
                $this->grantAuthorityService->authorizeUserChange($actor, $linkedUser, 'USER_UPDATE');
            }

            $updateData = collect($data)->except(['employee_code', 'version'])->toArray();
            $employee->fill($updateData);
            $employee->save();

            // Synchronize common fields to linked user if one exists
            if ($linkedUser) {
                $userUpdates = [];
                if (isset($data['full_name']) && $data['full_name'] !== $linkedUser->name) {
                    $userUpdates['name'] = $data['full_name'];
                }
                if (isset($data['email']) && $data['email'] !== $linkedUser->email) {
                    // Check uniqueness against other users
                    $conflict = User::where('email', $data['email'])
                        ->where('id', '!=', $linkedUser->id)
                        ->exists();
                    if ($conflict) {
                        throw new HttpException(422, 'The official email is already taken by another GIAM user account.');
                    }
                    $userUpdates['email'] = $data['email'];
                }
                if (isset($data['is_active'])) {
                    $userUpdates['is_active'] = (bool) $data['is_active'];
                }
                if (! empty($userUpdates)) {
                    $linkedUser->update($userUpdates);
                }
            }

            $this->auditLogger->log(
                action: 'EMPLOYEE_UPDATED',
                entityType: 'Employee',
                entityId: $employee->employee_code,
                beforeData: $beforeData,
                afterData: $employee->fresh()->toArray(),
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // Trigger downstream update sync for active project accesses
            $userToSync = $linkedUser ?? ($employee->fresh()->user);
            if ($userToSync) {
                $this->syncActiveProjects($userToSync);
            }

            return $employee->fresh(['user', 'province', 'zone', 'region', 'branch', 'department', 'designation']);
        });
    }

    /**
     * Create a standalone GIAM Principal user account for an existing employee.
     *
     * @param array<string, mixed> $data
     * @param User|null $actor
     * @return User
     * @throws HttpException
     */
    public function createUser(array $data, ?User $actor = null): User
    {
        $userType = $data['user_type'] ?? 'staff';
        $this->assertMayCreateUserType($userType, $actor);

        $rawPassword = $data['password'] ?? null;
        if ($userType === 'admin' && array_key_exists('send_credentials', $data)) {
            $sendCredentials = (bool) $data['send_credentials'];
            if (! $sendCredentials && empty($rawPassword)) {
                throw new HttpException(422, 'Manual password is required when temporary password email delivery is disabled.');
            }
            if ($sendCredentials && ! empty($rawPassword)) {
                throw new HttpException(422, 'Manual password cannot be provided when temporary password email delivery is selected.');
            }
        }

        $isTemporaryPassword = false;
        if (empty($rawPassword)) {
            $rawPassword = empty($data['email'])
                ? $this->securityService->generateSmsTemporaryPassword()
                : $this->securityService->generateTemporaryPassword();
            $isTemporaryPassword = true;
        } else {
            $this->securityService->enforcePasswordPolicy((string) $rawPassword);
        }

        $user = DB::transaction(function () use ($data, $actor, $rawPassword, $isTemporaryPassword, $userType) {
            $roles = $this->grantableRoles($data['roles'] ?? [], $actor);

            $employeeCode = $userType === 'admin' ? null : ($data['employee_code'] ?? null);
            $employeeId = $employeeCode ? Employee::where('employee_code', $employeeCode)->value('id') : null;

            $user = User::create([
                'employee_id' => $employeeId,
                'employee_code' => $employeeCode,
                'name' => $data['name'],
                'username' => $data['username'],
                'email' => ! empty($data['email']) ? $data['email'] : null,
                'password' => Hash::make($rawPassword),
                'user_type' => $userType,
                'is_active' => $data['is_active'] ?? true,
                'can_login' => $data['can_login'] ?? true,
                'must_change_password' => true,
                'temp_password_expires_at' => $isTemporaryPassword ? now()->addHours((int) config('auth.temp_password_expiry_hours', 72)) : null,
                'password_changed_at' => now(),
            ]);

            $user->syncRoles($roles);

            $this->auditLogger->log(
                action: 'USER_CREATED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: array_merge($user->toArray(), [
                    'user_type' => $user->user_type,
                ]),
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // Project rows (project + one role each) are saved in the same transaction:
            // if any row fails, the account is not created either.
            $projectRows = $data['project_access'] ?? [];
            if (! empty($projectRows)) {
                if (! $actor || ! $actor->hasPermissionTo('ACCESS_ASSIGN', 'web')) {
                    throw new HttpException(403, 'Forbidden: You do not have permission to assign project access.');
                }
                foreach ($projectRows as $row) {
                    $this->projectAccessService->assignAccess(
                        user: $user,
                        projectId: (int) $row['project_id'],
                        roleIds: [(int) $row['role_id']],
                        actor: $actor
                    );
                }
            }

            return $user->load(['employee', 'roles', 'permissions']);
        });

        // After commit: Deliver temporary password via email (preferred) or SMS only when GIAM generated it.
        if ($isTemporaryPassword && $rawPassword) {
            $this->securityService->deliverTemporaryPassword($user, $rawPassword, false, $actor);
        }

        return $user;
    }

    /**
     * Admin accounts may only be created by someone who can also manage GIAM roles.
     */
    protected function assertMayCreateUserType(string $userType, ?User $actor): void
    {
        if ($userType === 'admin' && ! $this->grantAuthorityService->canManageAdminUser($actor, 'USER_CREATE')) {
            throw new \App\Exceptions\PrivilegeEscalationException(
                'Permission denied: USER_CREATE and GIAM_ROLE_MANAGE are required to create admin users.',
                rule: 'CREATE_ADMIN_WITHOUT_ROLE_MANAGE',
                actorId: $actor?->id,
            );
        }
    }

    /**
     * The chosen GIAM role names, checked to exist and to be within the actor's authority.
     *
     * @param array<int, string> $roles
     * @return array<int, string>
     */
    protected function grantableRoles(array $roles, ?User $actor): array
    {
        if (empty($roles)) {
            throw new HttpException(422, 'A valid GIAM internal role must be explicitly selected.');
        }

        $targetRoles = Role::whereIn('name', $roles)->where('guard_name', 'web')->with('permissions')->get();
        if ($targetRoles->count() !== count($roles)) {
            throw new HttpException(422, 'One or more selected GIAM internal roles are invalid or do not exist.');
        }

        $this->grantAuthorityService->validateRoleAssignment($actor, $targetRoles);

        return $roles;
    }

    protected function sendNewAccountEmailSafe(User $user, string $rawPassword, ?User $actor = null): bool
    {
        $loginUrl = rtrim((string) config('app.frontend_url'), '/') . '/login';

        try {
            $defaultMailer = config('mail.default');

            if ($defaultMailer === 'smtp' && empty(config('mail.mailers.smtp.username'))) {
                // Outlook delivery blocked by missing configuration
                $user->credential_delivery = [
                    'status' => 'skipped',
                    'message' => 'Credentials email delivery skipped: SMTP credentials not configured.',
                ];
                return false;
            }

            Mail::to($user->email)->send(new NewAccountCredentialsMail($user, $rawPassword, $loginUrl));

            $this->auditLogger->log(
                action: 'MAIL_SUBMITTED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'recipient_email' => $user->email,
                    'mail_type' => 'NEW_ACCOUNT_CREDENTIALS',
                    'transport' => $defaultMailer,
                    'delivery_status' => 'SUBMITTED_TO_TRANSPORT',
                    'disclaimer' => 'Accepted by mail transport; inbox delivery subject to recipient mail server heuristics.',
                ],
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            $user->credential_delivery = [
                'status' => 'submitted',
                'message' => 'Credentials email successfully submitted to mail transport.',
            ];

            return true;
        } catch (\Throwable $e) {
            $this->auditLogger->log(
                action: 'MAIL_FAILED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'recipient_email' => $user->email,
                    'mail_type' => 'NEW_ACCOUNT_CREDENTIALS',
                    'error_type' => get_class($e),
                ],
                status: 'WARNING',
                actorUserId: $actor?->id
            );

            \Illuminate\Support\Facades\Log::warning("New account credentials mail failed for user ID {$user->id}: " . $e->getMessage());

            $user->credential_delivery = [
                'status' => 'failed',
                'message' => 'Account created, but credentials email delivery failed. You may resend credentials.',
            ];

            return false;
        }
    }

    /**
     * Resend/regenerate temporary credentials for a user safely.
     * Generates a new temporary password, updates password hash, forces password change,
     * invalidates old temporary password, syncs credential verifier to active projects,
     * and dispatches credentials email.
     *
     * @param User $user
     * @param User|null $actor
     * @param bool $asReset False when these are the account's first credentials (e.g. after a bulk upload),
     *                      so the message reads as a new account rather than a reset.
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function resendCredentials(User $user, ?User $actor = null, bool $asReset = true): array
    {
        if (! $user->is_active || ! $user->can_login) {
            throw new HttpException(422, 'Cannot resend credentials for an inactive or disabled user.');
        }

        // Generate a fresh cryptographically secure temporary password (SMS-safe if no email)
        $newTempPassword = empty($user->email)
            ? $this->securityService->generateSmsTemporaryPassword()
            : $this->securityService->generateTemporaryPassword();

        // Atomically update password hash, force password change, invalidate previous credentials
        DB::transaction(function () use ($user, $newTempPassword, $actor) {
            $user->password = Hash::make($newTempPassword);
            $user->must_change_password = true;
            $user->temp_password_expires_at = now()->addHours((int) config('auth.temp_password_expiry_hours', 72));
            $user->password_changed_at = now();
            $user->failed_login_attempts = 0;
            $user->lockout_until = null;
            $user->save();

            $this->auditLogger->log(
                action: 'USER_CREDENTIALS_REGENERATED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'user_id' => $user->id,
                    'username' => $user->username,
                    'email' => $user->email,
                    'must_change_password' => true,
                    'temp_password_expires_at' => $user->temp_password_expires_at?->toIso8601String(),
                ],
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // Sign the user out everywhere (JWTs, web sessions, remember-me)
            app(\App\Services\Auth\SessionRevocationService::class)->revokeAll($user, 'CREDENTIALS_REGENERATED', $actor);
        });

        // External side effects outside DB transaction boundary
        // 1. Synchronize credential change to Centrix / active projects
        $this->dataProjectionService->syncCredentialChange($user, $user->password);

        // 2. Dispatch credentials via email (preferred) or SMS fallback
        $channel = $this->securityService->deliverTemporaryPassword($user, $newTempPassword, $asReset, $actor);
        $delivery = $user->credential_delivery ?? ['status' => 'submitted', 'channel' => $channel];
        $delivered = ($delivery['status'] ?? null) === 'submitted';
        $this->recordCredentialDelivery($user, $delivered);

        return [
            'status' => 'success',
            'message' => $delivery['message'] ?? ($delivered
                ? "New temporary credentials generated and dispatched via {$channel}."
                : 'New temporary credentials generated, but delivery encountered an issue.'),
            'channel' => $channel,
            'mail_submitted' => $channel === 'email' && $delivered,
            'credential_delivery' => $delivery,
        ];
    }

    /**
     * Update GIAM Principal attributes, internal roles, and synchronize with downstream projects.
     *
     * @param User $user
     * @param array<string, mixed> $data
     * @param User|null $actor
     * @return User
     * @throws \App\Exceptions\OptimisticLockException
     * @throws HttpException
     */
    public function updateUser(User $user, array $data, ?User $actor = null): User
    {
        $targetUserType = $data['user_type'] ?? $user->user_type;
        $this->grantAuthorityService->authorizeUserChange($actor, $user, 'USER_UPDATE', $targetUserType === 'admin');

        return DB::transaction(function () use ($user, $data, $actor, $targetUserType) {
            // Pessimistic row lock to serialize concurrent updates and activations
            $user = User::where('id', $user->id)->lockForUpdate()->firstOrFail();
            $beforeData = $user->toArray();

            // Optimistic lock check
            if (isset($data['version']) && (int) $data['version'] !== (int) $user->version) {
                throw new \App\Exceptions\OptimisticLockException(
                    "Concurrency conflict on users ID {$user->id}: expected version {$data['version']}, but found {$user->version}."
                );
            }

            $userTypeChanged = isset($data['user_type']) && $data['user_type'] !== $user->user_type;
            $oldUserType = $user->user_type;
            $oldEmployeeCode = $user->employee_code;

            if ($userTypeChanged) {
                if ($oldUserType === 'staff' && $targetUserType === 'admin') {
                    // Staff to Admin: Clear employee_code and employee_id. NEVER delete or modify the employee row.
                    $user->employee_code = null;
                    $user->employee_id = null;
                    $user->user_type = 'admin';

                    $this->auditLogger->log(
                        action: 'USER_TYPE_CHANGED',
                        entityType: 'User',
                        entityId: (string) $user->id,
                        beforeData: [
                            'user_type' => 'staff',
                            'employee_code' => $oldEmployeeCode,
                        ],
                        afterData: [
                            'user_type' => 'admin',
                            'employee_code' => null,
                        ],
                        status: 'SUCCESS',
                        actorUserId: $actor?->id
                    );
                } elseif ($oldUserType === 'admin' && $targetUserType === 'staff') {
                    // Admin to Staff: Needs an existing, unlinked employee_code.
                    $newEmployeeCode = $data['employee_code'] ?? null;
                    if (! $newEmployeeCode) {
                        throw new HttpException(422, 'An employee code is required to convert an admin user to staff.');
                    }

                    $employee = Employee::where('employee_code', $newEmployeeCode)->first();
                    if (! $employee) {
                        throw new HttpException(422, 'The selected employee code is invalid.');
                    }

                    $alreadyLinked = User::where('employee_code', $newEmployeeCode)->where('id', '!=', $user->id)->exists();
                    if ($alreadyLinked) {
                        throw new HttpException(422, 'The employee code has already been taken.');
                    }

                    $user->employee_code = $newEmployeeCode;
                    $user->employee_id = $employee->id;
                    $user->user_type = 'staff';

                    $this->auditLogger->log(
                        action: 'USER_TYPE_CHANGED',
                        entityType: 'User',
                        entityId: (string) $user->id,
                        beforeData: [
                            'user_type' => 'admin',
                            'employee_code' => null,
                        ],
                        afterData: [
                            'user_type' => 'staff',
                            'employee_code' => $newEmployeeCode,
                        ],
                        status: 'SUCCESS',
                        actorUserId: $actor?->id
                    );
                }
            } else {
                // Not changing user type
                if ($user->user_type === 'staff') {
                    // Staff employee_code is immutable
                    if (isset($data['employee_code']) && $data['employee_code'] !== $user->employee_code) {
                        throw new HttpException(422, 'The employee code is immutable and cannot be changed.');
                    }
                } elseif ($user->user_type === 'admin') {
                    // Admin employee_code must be null
                    if (! empty($data['employee_code'])) {
                        throw new HttpException(422, 'Admin users cannot have an employee code.');
                    }
                }
            }

            // Privilege escalation and self-lockout validation
            if (isset($data['roles'])) {
                $targetRoles = Role::whereIn('name', $data['roles'])->where('guard_name', 'web')->with('permissions')->get();
                if ($targetRoles->count() !== count($data['roles'])) {
                    throw new HttpException(422, 'One or more selected GIAM internal roles are invalid or do not exist.');
                }

                $this->grantAuthorityService->validateRoleAssignment($actor, $targetRoles, $user);
                $this->grantAuthorityService->validateUserRoleSelfLockout($actor, $user, $targetRoles);

                $user->syncRoles($data['roles']);
            }

            $emailChanged = isset($data['email']) && strtolower(trim((string) $data['email'])) !== strtolower(trim((string) $user->email));

            $fillable = collect($data)->except(['roles', 'version', 'employee_code', 'user_type'])->toArray();
            if (array_key_exists('password', $fillable) && $fillable['password'] === null) {
                unset($fillable['password']);
            }
            if (isset($fillable['password'])) {
                $this->securityService->enforcePasswordPolicy((string) $fillable['password']);
                $fillable['password'] = Hash::make($fillable['password']);
                $fillable['password_changed_at'] = now();
            }
            $user->fill($fillable);
            $user->save();

            // Sync name/email back to employee only if user is a staff user with linked employee and was not converted to admin
            if ($user->user_type === 'staff' && ! $userTypeChanged) {
                $employee = $user->employee;
                if ($employee) {
                    $empUpdates = [];
                    if (isset($data['name']) && $data['name'] !== $employee->full_name) {
                        $empUpdates['full_name'] = $data['name'];
                    }
                    if (isset($data['email']) && $data['email'] !== $employee->email) {
                        $empUpdates['email'] = $data['email'];
                    }
                    if (! empty($empUpdates)) {
                        $employee->update($empUpdates);
                    }
                }
            }

            $this->auditLogger->log(
                action: 'USER_UPDATED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: $beforeData,
                afterData: $user->fresh()->toArray(),
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // A new password signs the user out everywhere; a role change re-issues JWTs only
            if (isset($fillable['password'])) {
                app(\App\Services\Auth\SessionRevocationService::class)->revokeAll($user, 'PASSWORD_SET_BY_ADMIN', $actor);
            } elseif (isset($data['roles'])) {
                \App\Services\Auth\SimpleJwtService::revokeAllForUser($user->id);
            }

            // Trigger downstream update sync for active project accesses
            $freshUser = $user->fresh();
            $this->syncActiveProjects($freshUser);
            if (isset($fillable['password'])) {
                $this->dataProjectionService->syncCredentialChange($freshUser, $freshUser->password);
            }

            return $user->fresh(['employee', 'roles', 'permissions']);
        });
    }

    /**
     * Dispatch UPDATE_USER outbox sync jobs for all currently ACTIVE user project accesses.
     * Registers SyncJob (operation UPDATE_USER, status PENDING) and dispatches
     * \App\Jobs\ExecuteSyncJob after transaction commit.
     *
     * @param User $user
     * @return void
     */
    public function syncActiveProjects(User $user): void
    {
        $activeAccesses = \App\Models\UserProjectAccess::with(['project.integration', 'roles'])
            ->where('user_id', $user->id)
            ->where('status', 'ACTIVE')
            ->get();

        foreach ($activeAccesses as $access) {
            $project = $access->project;
            if (! $project || ! $project->integration) {
                continue;
            }

            $projectedPayload = $this->dataProjectionService->project(
                user: $user,
                project: $project,
                roleIds: $access->roles->pluck('id')->toArray()
            );

            $syncJob = \App\Models\SyncJob::create([
                'idempotency_key' => (string) Str::uuid(),
                'user_id' => $user->id,
                'project_id' => $project->id,
                'operation' => 'UPDATE_USER',
                'payload' => $projectedPayload,
                'status' => 'PENDING',
                'attempt_count' => 0,
                'max_attempts' => 5,
            ]);

            \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
        }
    }

    /**
     * Update active/login status of a user and propagate to downstream projects.
     *
     * @param User $user
     * @param array<string, mixed> $data
     * @param User|null $actor
     * @return User
     * @throws \App\Exceptions\OptimisticLockException
     */
    public function updateUserStatus(User $user, array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($user, $data, $actor) {
            $beforeData = $user->toArray();

            // Optimistic lock check
            if (isset($data['version']) && (int) $data['version'] !== (int) $user->version) {
                throw new \App\Exceptions\OptimisticLockException(
                    "Concurrency conflict on users ID {$user->id}: expected version {$data['version']}, but found {$user->version}."
                );
            }

            if (array_key_exists('is_active', $data)) {
                $user->is_active = (bool) $data['is_active'];
            }
            if (array_key_exists('can_login', $data)) {
                $user->can_login = (bool) $data['can_login'];
            }
            $this->grantAuthorityService->authorizeUserChange($actor, $user, 'USER_DEACTIVATE');
            if (! $user->is_active || ! $user->can_login) {
                $this->grantAuthorityService->validateUserDeactivationLockout($user);
            }
            $user->save();

            $action = (! $user->is_active || ! $user->can_login) ? 'USER_DEACTIVATED' : 'USER_UPDATED';

            if (! $user->is_active || ! $user->can_login) {
                \App\Services\Auth\SimpleJwtService::revokeAllForUser($user->id);
            }

            $this->auditLogger->log(
                action: $action,
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: $beforeData,
                afterData: $user->fresh()->toArray(),
                status: 'SUCCESS',
                actorUserId: $actor?->id
            );

            // Asynchronously propagate status change to connected downstream projects via Transactional Outbox
            $activeAccesses = \App\Models\UserProjectAccess::with('project.integration')
                ->where('user_id', $user->id)
                ->whereIn('status', ['ACTIVE', 'SUSPENDED'])
                ->get();

            $isDeactivation = (! $user->is_active || ! $user->can_login);
            $wasDisabled = ! ($beforeData['is_active'] ?? true) || ! ($beforeData['can_login'] ?? true);
            // Enabled again: projects must flip their own active flag via the status endpoint.
            $isReactivation = ! $isDeactivation && $wasDisabled;

            foreach ($activeAccesses as $access) {
                $project = $access->project;
                if (! $project || ! $project->integration) {
                    continue;
                }

                // If user is deactivated, mark access record as SUSPENDED
                if ($isDeactivation && $access->status === 'ACTIVE') {
                    $access->status = 'SUSPENDED';
                    $access->save();
                } elseif (! $isDeactivation && $access->status === 'SUSPENDED') {
                    $access->status = 'ACTIVE';
                    $access->save();
                }

                $payload = ($isDeactivation || $isReactivation)
                    ? [
                        'giam_user_id' => $user->id,
                        'externalRef' => $user->employee_code ?: (string) $user->id,
                        'username' => $user->username,
                        'is_active' => (bool) $user->is_active,
                        'can_login' => (bool) $user->can_login,
                    ]
                    : $this->dataProjectionService->project(
                        $user,
                        $project,
                        $access->roles()->pluck('project_roles.id')->all()
                    );

                $syncJob = \App\Models\SyncJob::create([
                    'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'operation' => $isDeactivation ? 'DEACTIVATE_USER' : ($isReactivation ? 'REACTIVATE_USER' : 'UPDATE_USER'),
                    'payload' => $payload,
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
            }

            return $user->fresh(['employee', 'roles', 'permissions']);
        });
    }

    /**
     * Track first-credential delivery for accounts created by a bulk upload (credentials_status set).
     * Written directly so it does not bump the optimistic-lock version or re-run observers.
     */
    protected function recordCredentialDelivery(User $user, bool $delivered): void
    {
        if ($user->credentials_status === null || $user->credentials_status === 'SENT') {
            return;
        }

        $values = $delivered
            ? ['credentials_status' => 'SENT', 'credentials_sent_at' => now()]
            : ['credentials_status' => 'FAILED'];
        User::whereKey($user->id)->update($values);
        $user->forceFill($values)->syncOriginal();
    }

    /**
     * Admin-initiated password reset for any user (staff or admin):
     * generates a temp password, sets configured expiry (auth.temp_password_expiry_hours), resets 30-day voluntary change quota,
     * revokes all DB sessions & JWTs, locks password in allow_giam_passwords projects,
     * and delivers via email/SMS.
     *
     * @return array<string, mixed>
     */
    public function adminResetPassword(User $user, string $reason, User $actor): array
    {
        if (! $user->is_active || ! $user->can_login) {
            throw new HttpException(422, 'Cannot reset password for an inactive or disabled user.');
        }

        $newTempPassword = empty($user->email)
            ? $this->securityService->generateSmsTemporaryPassword()
            : $this->securityService->generateTemporaryPassword();

        DB::transaction(function () use ($user, $newTempPassword, $reason, $actor) {
            $user->password = Hash::make($newTempPassword);
            $user->must_change_password = true;
            $user->temp_password_expires_at = now()->addHours((int) config('auth.temp_password_expiry_hours', 72));
            $user->password_change_count = 0;
            $user->password_change_window_start = null;
            $user->password_changed_at = now();
            $user->failed_login_attempts = 0;
            $user->lockout_until = null;
            $user->save();

            app(\App\Services\Auth\SessionRevocationService::class)->revokeAll($user, 'PASSWORD_ADMIN_RESET', $actor);

            $this->auditLogger->log(
                action: 'USER_PASSWORD_ADMIN_RESET',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: null,
                afterData: [
                    'target_user_id' => $user->id,
                    'target_username' => $user->username,
                    'reason' => $reason,
                    'expires_at' => $user->temp_password_expires_at?->toIso8601String(),
                ],
                status: 'SUCCESS',
                actorUserId: $actor->id
            );
        });

        $this->dataProjectionService->syncCredentialChange($user, $user->password);
        $channel = $this->securityService->deliverTemporaryPassword($user, $newTempPassword, true, $actor);
        $delivery = $user->credential_delivery ?? ['status' => 'submitted', 'channel' => $channel];
        $this->recordCredentialDelivery($user, ($delivery['status'] ?? null) === 'submitted');

        return [
            'status' => 'success',
            'message' => 'Password reset completed. Temporary credentials have been dispatched.',
            'delivery' => $delivery,
            'delivered' => ($delivery['status'] ?? null) === 'submitted',
        ];
    }

    /**
     * Admin-initiated username change for any user (staff or admin):
     * updates username, revokes all DB sessions & JWTs, audits before/after/reason,
     * and queues UPDATE_USER sync to active projects.
     */
    public function adminChangeUsername(User $user, string $newUsername, string $reason, User $actor): User
    {
        if ($user->username === $newUsername) {
            throw new HttpException(422, 'New username must be different from the current username.');
        }

        return DB::transaction(function () use ($user, $newUsername, $reason, $actor) {
            $beforeUsername = $user->username;
            $user->username = $newUsername;
            $user->save();

            app(\App\Services\Auth\SessionRevocationService::class)->revokeAll($user, 'USERNAME_CHANGED', $actor);

            $this->auditLogger->log(
                action: 'USER_USERNAME_CHANGED',
                entityType: 'User',
                entityId: (string) $user->id,
                beforeData: ['username' => $beforeUsername],
                afterData: ['username' => $newUsername, 'reason' => $reason],
                status: 'SUCCESS',
                actorUserId: $actor->id
            );

            $activeAccesses = \App\Models\UserProjectAccess::with('project.integration')
                ->where('user_id', $user->id)
                ->where('status', 'ACTIVE')
                ->get();

            foreach ($activeAccesses as $access) {
                $project = $access->project;
                if (! $project || ! $project->integration) {
                    continue;
                }

                $payload = $this->dataProjectionService->project(
                    $user,
                    $project,
                    $access->roles()->pluck('project_roles.id')->all()
                );

                $syncJob = \App\Models\SyncJob::create([
                    'idempotency_key' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'project_id' => $project->id,
                    'operation' => 'UPDATE_USER',
                    'payload' => $payload,
                    'status' => 'PENDING',
                    'attempt_count' => 0,
                    'max_attempts' => 5,
                ]);

                \App\Jobs\ExecuteSyncJob::dispatch($syncJob)->afterCommit();
            }

            return $user->fresh(['employee', 'roles', 'permissions']);
        });
    }
}
