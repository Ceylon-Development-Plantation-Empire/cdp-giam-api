<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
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
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $userId = $this->route('id') ?? $this->route('user');
        if ($userId instanceof \App\Models\User) {
            $userId = $userId->id;
        }

        return [
            'version' => ['required', 'integer'], // Optimistic locking
            'username' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('users')->ignore($userId)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users')->ignore($userId)],
            'password' => ['nullable', 'string', 'min:8'],
            'user_type' => ['sometimes', 'required', Rule::in(\App\Support\CoreValidationRules::USER_TYPES)],
            'employee_code' => [
                'sometimes',
                'nullable',
                'string',
                Rule::exists('employees', 'employee_code'),
                Rule::unique('users', 'employee_code')->ignore($userId),
            ],
            'can_login' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function ($validator) {
            $userId = $this->route('id') ?? $this->route('user');
            if ($userId instanceof \App\Models\User) {
                $user = $userId;
            } else {
                $user = \App\Models\User::where('id', $userId)
                    ->orWhere('username', $userId)
                    ->first();
            }

            if (! $user) {
                return;
            }

            $newUserType = $this->input('user_type', $user->user_type);

            if ($this->has('user_type') && $this->input('user_type') !== $user->user_type) {
                // Converting user type
                if ($user->user_type === 'staff' && $newUserType === 'admin') {
                    if ($this->filled('employee_code')) {
                        $validator->errors()->add('employee_code', 'The employee code field is prohibited when user type is admin.');
                    }
                } elseif ($user->user_type === 'admin' && $newUserType === 'staff') {
                    if (! $this->filled('employee_code')) {
                        $validator->errors()->add('employee_code', 'The employee code field is required when user type is staff.');
                    }
                }
            } else {
                // Not changing user type
                if ($user->user_type === 'staff') {
                    if ($this->has('employee_code') && $this->input('employee_code') !== $user->employee_code) {
                        $validator->errors()->add('employee_code', 'The employee code is immutable and cannot be changed.');
                    }
                } elseif ($user->user_type === 'admin') {
                    if ($this->filled('employee_code')) {
                        $validator->errors()->add('employee_code', 'The employee code field is prohibited for admin users.');
                    }
                }
            }

            $employeeCode = $this->input('employee_code');
            if ($employeeCode) {
                $trashed = \App\Models\User::onlyTrashed()->where('employee_code', $employeeCode)->first();
                if ($trashed) {
                    $validator->errors()->add(
                        'employee_code',
                        "A soft-deleted account already exists with employee code '{$employeeCode}'. Restore the existing account (ID {$trashed->id}) to preserve identity continuity and audit history."
                    );
                }
            }

            $effectiveEmail = $this->has('email') ? trim((string) $this->input('email')) : trim((string) $user->email);
            if ($newUserType === 'admin' && $effectiveEmail === '') {
                $validator->errors()->add('email', 'Email is required for admin users.');
            } elseif ($newUserType === 'staff' && $effectiveEmail === '') {
                $empCode = $this->input('employee_code', $user->employee_code);
                $empPhone = $empCode ? \App\Models\Employee::where('employee_code', $empCode)->value('phone_primary') : null;
                if (trim((string) $empPhone) === '') {
                    $validator->errors()->add('email', 'Either user email or linked employee phone_primary is required for staff users.');
                }
            }
        });
    }
}
