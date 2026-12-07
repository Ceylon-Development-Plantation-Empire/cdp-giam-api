<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\OrgBranch;
use App\Models\OrgDesignation;
use App\Models\OrgRegion;
use App\Models\OrgZone;
use App\Models\Role;
use App\Models\User;
use App\Services\User\SriLankaNicNormalizer;
use App\Services\User\SriLankaPhoneNormalizer;

/**
 * Single source of truth for core Employee and User validation rules
 * shared between manual API requests and BulkImportService.
 */
class CoreValidationRules
{
    public const EMPLOYEE_TYPES = [
        'permanent',
        'non_permanent',
        'full_time',
        'part_time',
        'intern',
        'contract',
        'probation',
        'solo',
    ];

    public const ID_TYPES = ['nic', 'passport', 'driving_license'];

    public const USER_TYPES = ['staff', 'admin'];

    /**
     * Auto-build full_name and name_with_initials from f_name/l_name when omitted.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function deriveFullNameAndInitials(array $data): array
    {
        $fName = trim((string) ($data['f_name'] ?? ''));
        $lName = trim((string) ($data['l_name'] ?? ''));

        if (empty($data['full_name']) && ($fName !== '' || $lName !== '')) {
            $data['full_name'] = trim("{$fName} {$lName}");
        }
        if (empty($data['name_with_initials']) && $fName !== '' && $lName !== '') {
            $data['name_with_initials'] = strtoupper(substr($fName, 0, 1)) . '. ' . $lName;
        }

        return $data;
    }

    /**
     * Validate core mandatory, format, hierarchy, and reporting_manager rules for an employee.
     *
     * @param array<string, mixed> $data
     * @param bool $hasDeferredManager True when reporting_manager_code will be linked in pass 2 of bulk import.
     * @param array<string, array<string, mixed>>|null $preloadedHierarchy Optional preloaded models keyed by model class => lowercase code.
     * @return array<string, string> Map of field => error message (empty when valid).
     */
    public static function validateEmployeeCore(
        array $data,
        bool $hasDeferredManager = false,
        ?array $preloadedHierarchy = null,
        ?int $ignoreEmployeeId = null,
        array|bool|null $preloadedUnique = null
    ): array {
        $errors = [];

        foreach (['employee_code', 'f_name', 'l_name', 'employee_type', 'id_type', 'id_number', 'date_of_birth', 'start_date', 'province_code', 'zonal_code', 'region_code', 'department_code', 'designation_code'] as $req) {
            if (trim((string) ($data[$req] ?? '')) === '') {
                $errors[$req] = "{$req} is required.";
            }
        }

        $empType = (string) ($data['employee_type'] ?? '');
        if ($empType !== '' && ! in_array($empType, self::EMPLOYEE_TYPES, true)) {
            $errors['employee_type'] = "Invalid employee_type '{$empType}'. Allowed values: " . implode(', ', self::EMPLOYEE_TYPES) . '.';
        }

        $idType = (string) ($data['id_type'] ?? '');
        if ($idType !== '' && ! in_array($idType, self::ID_TYPES, true)) {
            $errors['id_type'] = "Invalid id_type '{$idType}'.";
        }
        if ($idType === 'nic' && ! empty($data['id_number']) && ! SriLankaNicNormalizer::isValid((string) $data['id_number'])) {
            $errors['id_number'] = "Invalid NIC format for id_number '{$data['id_number']}'.";
        }

        $email = trim((string) ($data['email'] ?? ''));
        $phonePrimary = trim((string) ($data['phone_primary'] ?? ''));
        if ($email === '' && $phonePrimary === '') {
            $errors['email'] = 'At least one contact method (email or phone_primary) is required.';
        }

        foreach (['phone_primary', 'phone_secondary', 'whatsapp_number'] as $phoneField) {
            $rawPhone = trim((string) ($data[$phoneField] ?? ''));
            if ($rawPhone !== '') {
                $normalizedPhone = SriLankaPhoneNormalizer::normalize($rawPhone);
                if (! $normalizedPhone || ! preg_match('/^\+94[0-9]{9}$/', $normalizedPhone)) {
                    $errors[$phoneField] = "{$phoneField} must be a valid Sri Lankan phone number (e.g. 0771234567 or +94771234567).";
                }
            }
        }

        $empCode = trim((string) ($data['employee_code'] ?? ''));
        $mgrCode = trim((string) ($data['reporting_manager_code'] ?? ''));
        $desigCode = trim((string) ($data['designation_code'] ?? ''));

        if ($mgrCode !== '' && $empCode !== '' && strcasecmp($mgrCode, $empCode) === 0) {
            $errors['reporting_manager_code'] = 'An employee cannot be their own reporting manager.';
        }

        $desig = null;
        if ($desigCode !== '') {
            $desig = $preloadedHierarchy !== null
                ? ($preloadedHierarchy[OrgDesignation::class][strtolower($desigCode)] ?? null)
                : OrgDesignation::where('code', $desigCode)->first();
        }
        if ($desig && ! $desig->is_top_level && $mgrCode === '' && empty($data['reporting_manager_id']) && ! $hasDeferredManager) {
            $errors['reporting_manager_code'] = 'A reporting manager is required unless the designation is marked as top-level.';
        }

        // Org parent-child hierarchy checks
        $provCode = trim((string) ($data['province_code'] ?? ''));
        $zoneCode = trim((string) ($data['zonal_code'] ?? ''));
        $regCode = trim((string) ($data['region_code'] ?? ''));
        $deptCode = trim((string) ($data['department_code'] ?? ''));
        $branchCode = trim((string) ($data['branch_code'] ?? ''));

        if ($zoneCode !== '' && $provCode !== '') {
            $zone = $preloadedHierarchy !== null
                ? ($preloadedHierarchy[OrgZone::class][strtolower($zoneCode)] ?? null)
                : OrgZone::where('code', $zoneCode)->first();
            if ($zone && strcasecmp((string) $zone->province_code, $provCode) !== 0) {
                $errors['zonal_code'] = "zonal_code '{$zoneCode}' does not belong to Province '{$provCode}'.";
            }
        }
        if ($regCode !== '' && $zoneCode !== '') {
            $region = $preloadedHierarchy !== null
                ? ($preloadedHierarchy[OrgRegion::class][strtolower($regCode)] ?? null)
                : OrgRegion::where('code', $regCode)->first();
            if ($region && strcasecmp((string) $region->zonal_code, $zoneCode) !== 0) {
                $errors['region_code'] = "region_code '{$regCode}' does not belong to Zonal '{$zoneCode}'.";
            }
        }
        if ($desig && $deptCode !== '' && strcasecmp((string) $desig->department_code, $deptCode) !== 0) {
            $errors['designation_code'] = "designation_code '{$desigCode}' does not belong to Department '{$deptCode}'.";
        }
        if ($branchCode !== '' && $regCode !== '') {
            $branch = $preloadedHierarchy !== null
                ? ($preloadedHierarchy[OrgBranch::class][strtolower($branchCode)] ?? null)
                : OrgBranch::where('code', $branchCode)->first();
            if ($branch && strcasecmp((string) $branch->region_code, $regCode) !== 0) {
                $errors['branch_code'] = "branch_code '{$branchCode}' does not belong to Region '{$regCode}'.";
            }
        }

        if ($preloadedUnique !== false) {
            $errors = array_merge($errors, self::validateEmployeeUnique($data, $ignoreEmployeeId, $preloadedUnique));
        }

        return $errors;
    }

    /**
     * Validate uniqueness for employee_code, id_number, email, phone_primary, and cross-entity user email.
     *
     * @return array<string, string>
     */
    public static function validateEmployeeUnique(array $data, ?int $ignoreEmployeeId = null, ?array $preloadedUnique = null): array
    {
        $errors = [];
        $empCode = trim((string) ($data['employee_code'] ?? ''));
        $idType = trim((string) ($data['id_type'] ?? 'nic'));
        $idNumber = trim((string) ($data['id_number'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        $phone = SriLankaPhoneNormalizer::normalize(trim((string) ($data['phone_primary'] ?? '')));

        if ($preloadedUnique !== null) {
            if ($empCode !== '' && isset($preloadedUnique['emp_codes'][strtolower($empCode)])
                && $preloadedUnique['emp_codes'][strtolower($empCode)] !== $ignoreEmployeeId) {
                $errors['employee_code'] = "employee_code '{$empCode}' is already in use.";
            }
            if ($idNumber !== '' && isset($preloadedUnique['id_docs'][strtolower($idType . '|' . $idNumber)])
                && $preloadedUnique['id_docs'][strtolower($idType . '|' . $idNumber)] !== $ignoreEmployeeId) {
                $errors['id_number'] = "id_number '{$idNumber}' is already in use.";
            }
            if ($email !== '' && isset($preloadedUnique['emp_emails'][strtolower($email)])
                && $preloadedUnique['emp_emails'][strtolower($email)] !== $ignoreEmployeeId) {
                $errors['email'] = "email '{$email}' is already used by another employee.";
            }
            if ($email !== '' && isset($preloadedUnique['user_emails'][strtolower($email)])
                && strcasecmp((string) $preloadedUnique['user_emails'][strtolower($email)], $empCode) !== 0) {
                $errors['email'] = "email '{$email}' is already used by another user.";
            }
            if ($phone !== null && $phone !== '' && isset($preloadedUnique['emp_phones'][$phone])
                && $preloadedUnique['emp_phones'][$phone] !== $ignoreEmployeeId) {
                $errors['phone_primary'] = "phone_primary '{$phone}' is already used by another employee.";
            }

            return $errors;
        }

        if ($empCode !== '' && Employee::where('employee_code', $empCode)->when($ignoreEmployeeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))->exists()) {
            $errors['employee_code'] = "employee_code '{$empCode}' is already in use.";
        }
        if ($idNumber !== '' && Employee::where('id_type', $idType)->where('id_number', $idNumber)->when($ignoreEmployeeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))->exists()) {
            $errors['id_number'] = "id_number '{$idNumber}' is already in use.";
        }
        if ($email !== '') {
            if (Employee::where('email', $email)->when($ignoreEmployeeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))->exists()) {
                $errors['email'] = "email '{$email}' is already used by another employee.";
            } elseif (User::withTrashed()->where('email', $email)->where(fn ($q) => $q->whereNull('employee_code')->orWhere('employee_code', '!=', $empCode))->exists()) {
                $errors['email'] = "email '{$email}' is already used by another user.";
            }
        }
        if ($phone !== null && $phone !== '' && Employee::where('phone_primary', $phone)->when($ignoreEmployeeId, fn ($q) => $q->where('id', '!=', $ignoreEmployeeId))->exists()) {
            $errors['phone_primary'] = "phone_primary '{$phone}' is already used by another employee.";
        }

        return $errors;
    }

    /**
     * Validate core mandatory and staff/admin rules for a user.
     *
     * @param array<string, mixed> $data
     * @return array<string, string> Map of field => error message (empty when valid).
     */
    public static function validateUserCore(
        array $data,
        ?Employee $preloadedEmployee = null,
        ?int $ignoreUserId = null,
        ?array $allowedRoleNames = null
    ): array {
        $errors = [];

        foreach (['username', 'name', 'user_type'] as $req) {
            if (trim((string) ($data[$req] ?? '')) === '') {
                $errors[$req] = "{$req} is required.";
            }
        }

        $role = trim((string) ($data['role'] ?? ''));
        $roles = $data['roles'] ?? [];
        if ($role === '' && empty($roles)) {
            $validRoles = $allowedRoleNames ?? Role::where('guard_name', 'web')->orderBy('name')->pluck('name')->all();
            $errors['role'] = 'role is required. Allowed roles: ' . implode(', ', $validRoles) . '.';
        }

        $userType = (string) ($data['user_type'] ?? '');
        if ($userType !== '' && ! in_array($userType, self::USER_TYPES, true)) {
            $errors['user_type'] = "Invalid user_type '{$userType}'. Must be staff or admin.";
        }

        $email = trim((string) ($data['email'] ?? ''));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'The email field must be a valid email address.';
        }

        $hasEmployeeRef = trim((string) ($data['employee_code'] ?? '')) !== '' || ! empty($data['employee_id']);
        if ($userType === 'staff' && ! $hasEmployeeRef) {
            $errors['employee_code'] = 'employee_code is required for staff users.';
        }
        if ($userType === 'admin' && $hasEmployeeRef) {
            $errors['employee_code'] = 'employee_code is not allowed for admin users.';
        }

        if ($userType === 'admin' && $email === '') {
            $errors['email'] = 'email is required for admin users.';
        } elseif ($userType === 'staff' && $email === '') {
            $empPhone = $preloadedEmployee?->phone_primary;
            if ($preloadedEmployee === null) {
                if (! empty($data['employee_code'])) {
                    $empPhone = Employee::where('employee_code', trim((string) $data['employee_code']))->value('phone_primary');
                } elseif (! empty($data['employee_id'])) {
                    $empPhone = Employee::where('id', $data['employee_id'])->value('phone_primary');
                }
            }
            if (trim((string) $empPhone) === '') {
                $errors['email'] = 'Either user email or linked employee phone_primary is required for staff users.';
            }
        }

        if ($email !== '') {
            $empCode = trim((string) ($data['employee_code'] ?? ''));
            if (User::withTrashed()->where('email', $email)->when($ignoreUserId, fn ($q) => $q->where('id', '!=', $ignoreUserId))->exists()) {
                $errors['email'] = "email '{$email}' is already used by another user.";
            } elseif (Employee::where('email', $email)->when($empCode !== '', fn ($q) => $q->where('employee_code', '!=', $empCode))->exists()) {
                $errors['email'] = "email '{$email}' is already used by another employee.";
            }
        }

        return $errors;
    }
}
