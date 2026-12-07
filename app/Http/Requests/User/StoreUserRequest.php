<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('role') && ! $this->has('roles')) {
            $this->merge(['roles' => [$this->input('role')]]);
        }
        if ($this->has('giam_role') && ! $this->has('roles')) {
            $this->merge(['roles' => [$this->input('giam_role')]]);
        }
        if (! $this->has('user_type') && $this->filled('employee_code')) {
            $this->merge(['user_type' => 'staff']);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'user_type' => ['required', Rule::in(\App\Support\CoreValidationRules::USER_TYPES)],
            'employee_code' => [
                'required_if:user_type,staff',
                'prohibited_if:user_type,admin',
                'nullable',
                'string',
                Rule::exists('employees', 'employee_code'),
                Rule::unique('users', 'employee_code'),
            ],
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:100', 'unique:users,username'],
            'email' => ['nullable', 'required_if:user_type,admin', 'email', 'max:255', 'unique:users,email'],
            'password' => ['nullable', 'string', 'min:8'],
            'send_credentials' => ['sometimes', 'boolean'],
            'can_login' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
            // Optional project rows: each row is one project and exactly one of that project's roles.
            'project_access' => ['nullable', 'array'],
            'project_access.*.project_id' => ['required', 'integer', 'distinct', 'exists:projects,id'],
            'project_access.*.role_id' => ['required', 'integer'],
        ];
    }
    
    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'roles.required' => 'A valid GIAM internal role must be explicitly selected.',
            'roles.min' => 'A valid GIAM internal role must be explicitly selected.',
            'roles.*.exists' => 'The selected GIAM internal role is invalid or does not exist.',
            'project_access.*.project_id.required' => 'Select a project.',
            'project_access.*.project_id.distinct' => 'This project is already listed.',
            'project_access.*.role_id.required' => 'A project role is required.',
        ];
    }

    /**
     * Configure the validator instance with privilege escalation pre-check and soft-deleted collision detection.
     */
    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $actor = $this->user();
        $roles = $this->input('roles', []);
        $grantAuthorityService = app(\App\Services\Rbac\PermissionGrantAuthorityService::class);

        if (! empty($roles)) {
            $targetRoles = \App\Models\Role::whereIn('name', (array) $roles)
                ->where('guard_name', 'web')
                ->with('permissions')
                ->get();
            if ($targetRoles->isNotEmpty()) {
                $grantAuthorityService->validateRoleAssignment($actor, $targetRoles);
            }
        }

        if ($this->input('user_type') === 'admin' && ! $grantAuthorityService->canManageAdminUser($actor, 'USER_CREATE')) {
            throw new \App\Exceptions\PrivilegeEscalationException(
                'Permission denied: USER_CREATE and GIAM_ROLE_MANAGE are required to create admin users.',
                rule: 'CREATE_ADMIN_WITHOUT_ROLE_MANAGE',
                actorId: $actor?->id,
            );
        }

        $validator->after(function ($validator) {
            foreach ((array) $this->input('project_access', []) as $i => $row) {
                $projectId = $row['project_id'] ?? null;
                $roleId = $row['role_id'] ?? null;
                if ($projectId && $roleId && ! \App\Models\ProjectRole::where('id', $roleId)->where('project_id', $projectId)->exists()) {
                    $validator->errors()->add("project_access.{$i}.role_id", 'This role does not belong to the selected project.');
                }
            }

            $employeeCode = $this->input('employee_code');
            if ($employeeCode) {
                $trashed = \App\Models\User::onlyTrashed()->where('employee_code', $employeeCode)->first();
                if ($trashed) {
                    $validator->errors()->forget('employee_code');
                    $validator->errors()->add(
                        'employee_code',
                        "A soft-deleted account already exists with employee code '{$employeeCode}'. Restore the existing account (ID {$trashed->id}) to preserve identity continuity and audit history."
                    );
                }
            }
            $username = $this->input('username');
            if ($username) {
                $trashedUser = \App\Models\User::onlyTrashed()->where('username', $username)->first();
                if ($trashedUser) {
                    $validator->errors()->forget('username');
                    $validator->errors()->add(
                        'username',
                        "A soft-deleted account already exists with username '{$username}'. Restore the existing account (ID {$trashedUser->id}) to preserve identity continuity and audit history."
                    );
                }
            }
            $email = $this->input('email');
            if ($email) {
                $trashedEmail = \App\Models\User::onlyTrashed()->where('email', $email)->first();
                if ($trashedEmail) {
                    $validator->errors()->forget('email');
                    $validator->errors()->add(
                        'email',
                        "A soft-deleted account already exists with email '{$email}'. Restore the existing account (ID {$trashedEmail->id}) to preserve identity continuity and audit history."
                    );
                }
            }

            if ($this->input('user_type') === 'staff' && trim((string) $email) === '' && $employeeCode) {
                $empPhone = \App\Models\Employee::where('employee_code', $employeeCode)->value('phone_primary');
                if (trim((string) $empPhone) === '') {
                    $validator->errors()->add('email', 'Either user email or linked employee phone_primary is required for staff users.');
                }
            }

            if ($this->input('user_type') === 'admin' && $this->has('send_credentials')) {
                if (! $this->boolean('send_credentials') && ! $this->filled('password')) {
                    $validator->errors()->add('password', 'Manual password is required when temporary password email delivery is disabled.');
                } elseif ($this->boolean('send_credentials') && $this->filled('password')) {
                    $validator->errors()->add('password', 'Manual password cannot be provided when temporary password email delivery is selected.');
                }
            }
        });
    }
}
