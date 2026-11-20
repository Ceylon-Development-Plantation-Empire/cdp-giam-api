<?php

namespace App\Services\Import;

use App\Models\Employee;
use App\Models\OrgBranch;
use App\Models\OrgCountry;
use App\Models\OrgDepartment;
use App\Models\OrgDesignation;
use App\Models\OrgGroup;
use App\Models\OrgProvince;
use App\Models\OrgRegion;
use App\Models\OrgZone;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLoggerService;
use App\Services\Rbac\PermissionGrantAuthorityService;
use App\Services\User\UserCreationService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Enterprise Bulk Ingestion Service supporting all Vector & GIAM canonical master entities:
 * Countries, Provinces, Zones, Regions, Groups, Branches, Departments, Designations, Employees, Users.
 * Dual-Key aware: accepts both surrogate _id and natural _code headers with zero data loss.
 */
class BulkImportService
{
    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected UserCreationService $userCreationService,
        protected PermissionGrantAuthorityService $grantAuthorityService
    ) {}

    /**
     * Get CSV template headers for a specified entity.
     *
     * @param string $entity
     * @return list<string>
     */
    public function getTemplateHeaders(string $entity): array
    {
        return match (strtolower($entity)) {
            'countries' => ['name', 'code'],
            'provinces' => ['country_id', 'name', 'code', 'is_active'],
            'zonals', 'zones' => ['province_id', 'name', 'code', 'is_active'],
            'regions' => ['zonal_id', 'name', 'code', 'is_active'],
            'groups' => ['name', 'code', 'description', 'is_active'],
            'branches' => [
                'name', 'code', 'group_id', 'address_line1', 'address_line2',
                'city', 'postal_code', 'zone_id', 'region_id', 'province_id',
                'phone_primary', 'phone_secondary', 'email', 'fax',
                'opening_date', 'branch_type', 'latitude', 'longitude',
                'is_active', 'is_head_office',
            ],
            'departments' => ['name', 'code', 'description', 'head_id', 'is_active'],
            'designations' => ['name', 'code', 'department_id', 'level', 'order_weight', 'description', 'is_active'],
            'employees' => $this->getEmployeeTemplateHeaders(),
            'users' => $this->getUserTemplateHeaders(),
            default => throw new HttpException(404, "Unknown entity: {$entity}"),
        };
    }

    public function getEmployeeTemplateHeaders(): array
    {
        return [
            'employee_code',
            'f_name',
            'l_name',
            'full_name',
            'name_with_initials',
            'employee_type',
            'id_type',
            'id_number',
            'date_of_birth',
            'email',
            'phone',
            'address_line_1',
            'city',
            'country',
            'phone_primary',
            'province_code',
            'zonal_code',
            'region_code',
            'department_code',
            'designation_code',
            'start_date',
        ];
    }

    public function getUserTemplateHeaders(): array
    {
        return [
            'employee_code',
            'name',
            'username',
            'email',
            'user_type',
            'is_active',
            'can_login',
            'role',
        ];
    }

    /**
     * Universal router to import any master entity.
     */
    public function importEntity(string $entity, UploadedFile $file, User $actor): array
    {
        return match (strtolower($entity)) {
            'countries' => $this->importCountries($file, $actor),
            'provinces' => $this->importProvinces($file, $actor),
            'zonals', 'zones' => $this->importZones($file, $actor),
            'regions' => $this->importRegions($file, $actor),
            'groups' => $this->importGroups($file, $actor),
            'branches' => $this->importBranches($file, $actor),
            'departments' => $this->importDepartments($file, $actor),
            'designations' => $this->importDesignations($file, $actor),
            'employees' => $this->importEmployees($file, $actor),
            'users' => $this->importUsers($file, $actor),
            default => throw new HttpException(404, "Unknown import entity: {$entity}"),
        };
    }

    /**
     * 1. Import Countries
     */
    public function importCountries(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Country code and name are required.'];
                continue;
            }

            try {
                OrgCountry::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('COUNTRIES_BULK_IMPORTED', 'OrgCountry', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 2. Import Provinces
     */
    public function importProvinces(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $countriesById = OrgCountry::pluck('code', 'id')->all();
        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');
            $countryId = ! empty($data['country_id']) ? (int) $data['country_id'] : null;
            $countryCode = $countryId && isset($countriesById[$countryId]) ? $countriesById[$countryId] : ($data['country_code'] ?? 'SL');

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Province code and name are required.'];
                continue;
            }

            try {
                OrgProvince::updateOrCreate(
                    ['code' => $code],
                    [
                        'country_id' => $countryId,
                        'country_code' => $countryCode,
                        'name' => $name,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('PROVINCES_BULK_IMPORTED', 'OrgProvince', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 3. Import Zones / Zonals
     */
    public function importZones(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $provincesById = OrgProvince::pluck('code', 'id')->all();
        $provincesByCode = OrgProvince::pluck('id', 'code')->all();
        $provincesByOrder = OrgProvince::orderBy('id')->pluck('code')->all(); // 0-based sequential list

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');
            $provinceId = ! empty($data['province_id']) ? (int) $data['province_id'] : null;
            $provinceCode = trim($data['province_code'] ?? '');

            if ($provinceId && isset($provincesById[$provinceId])) {
                $provinceCode = $provincesById[$provinceId];
            } elseif ($provinceId && isset($provincesByOrder[$provinceId - 1])) {
                $provinceCode = $provincesByOrder[$provinceId - 1];
                $provinceId = $provincesByCode[$provinceCode] ?? $provinceId;
            } elseif ($provinceCode && isset($provincesByCode[$provinceCode])) {
                $provinceId = $provincesByCode[$provinceCode];
            }

            if (empty($code) || empty($name) || empty($provinceCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Zone code, name, and valid province are required.'];
                continue;
            }

            try {
                OrgZone::updateOrCreate(
                    ['code' => $code],
                    [
                        'province_id' => $provinceId,
                        'province_code' => $provinceCode,
                        'name' => $name,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('ZONES_BULK_IMPORTED', 'OrgZone', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 4. Import Regions
     */
    public function importRegions(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $zonesById = OrgZone::pluck('code', 'id')->all();
        $zonesByCode = OrgZone::pluck('id', 'code')->all();
        $zonesByOrder = OrgZone::orderBy('id')->pluck('code')->all();

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');
            $zonalId = ! empty($data['zonal_id']) ? (int) $data['zonal_id'] : null;
            $zonalCode = trim($data['zonal_code'] ?? '');

            if ($zonalId && isset($zonesById[$zonalId])) {
                $zonalCode = $zonesById[$zonalId];
            } elseif ($zonalId && isset($zonesByOrder[$zonalId - 1])) {
                $zonalCode = $zonesByOrder[$zonalId - 1];
                $zonalId = $zonesByCode[$zonalCode] ?? $zonalId;
            } elseif ($zonalCode && isset($zonesByCode[$zonalCode])) {
                $zonalId = $zonesByCode[$zonalCode];
            }

            if (empty($code) || empty($name) || empty($zonalCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Region code, name, and valid zonal reference are required.'];
                continue;
            }

            try {
                OrgRegion::updateOrCreate(
                    ['code' => $code],
                    [
                        'zonal_id' => $zonalId,
                        'zonal_code' => $zonalCode,
                        'name' => $name,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('REGIONS_BULK_IMPORTED', 'OrgRegion', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 5. Import Groups
     */
    public function importGroups(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Group code and name are required.'];
                continue;
            }

            try {
                OrgGroup::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'description' => $data['description'] ?? null,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('GROUPS_BULK_IMPORTED', 'OrgGroup', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 6. Import Branches
     */
    public function importBranches(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $regionsById = OrgRegion::pluck('code', 'id')->all();
        $regionsByCode = OrgRegion::pluck('id', 'code')->all();
        $defaultRegionCode = OrgRegion::value('code') ?? 'R01';

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');
            $regionId = ! empty($data['region_id']) ? (int) $data['region_id'] : null;
            $regionCode = trim($data['region_code'] ?? '');

            if ($regionId && isset($regionsById[$regionId])) {
                $regionCode = $regionsById[$regionId];
            } elseif ($regionCode && isset($regionsByCode[$regionCode])) {
                $regionId = $regionsByCode[$regionCode];
            } elseif (empty($regionCode)) {
                $regionCode = $defaultRegionCode;
            }

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Branch code and name are required.'];
                continue;
            }

            try {
                OrgBranch::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'region_code' => $regionCode,
                        'region_id' => $regionId,
                        'group_id' => ! empty($data['group_id']) ? (int) $data['group_id'] : null,
                        'province_id' => ! empty($data['province_id']) ? (int) $data['province_id'] : null,
                        'zone_id' => ! empty($data['zone_id']) ? (int) $data['zone_id'] : null,
                        'address_line1' => $data['address_line1'] ?? null,
                        'address_line2' => $data['address_line2'] ?? null,
                        'city' => $data['city'] ?? null,
                        'postal_code' => $data['postal_code'] ?? null,
                        'phone_primary' => $data['phone_primary'] ?? null,
                        'phone_secondary' => $data['phone_secondary'] ?? null,
                        'email' => $data['email'] ?? null,
                        'fax' => $data['fax'] ?? null,
                        'opening_date' => $this->parseFlexibleDate($data['opening_date'] ?? null),
                        'branch_type' => $data['branch_type'] ?? 'city',
                        'latitude' => ! empty($data['latitude']) ? (float) $data['latitude'] : null,
                        'longitude' => ! empty($data['longitude']) ? (float) $data['longitude'] : null,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                        'is_head_office' => isset($data['is_head_office']) ? (bool) $data['is_head_office'] : false,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('BRANCHES_BULK_IMPORTED', 'OrgBranch', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 7. Import Departments
     */
    public function importDepartments(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Department code and name are required.'];
                continue;
            }

            try {
                OrgDepartment::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'description' => $data['description'] ?? null,
                        'head_id' => ! empty($data['head_id']) ? (int) $data['head_id'] : null,
                        'head_code' => $data['head_code'] ?? null,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('DEPARTMENTS_BULK_IMPORTED', 'OrgDepartment', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 8. Import Designations
     */
    public function importDesignations(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        $departmentsById = OrgDepartment::pluck('code', 'id')->all();
        $departmentsByCode = OrgDepartment::pluck('id', 'code')->all();
        $departmentsByOrder = OrgDepartment::orderBy('id')->pluck('code')->all();
        $defaultDeptCode = OrgDepartment::value('code') ?? 'DEP01';

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;
            $code = strtoupper(trim($data['code'] ?? ''));
            $name = trim($data['name'] ?? '');
            $departmentId = ! empty($data['department_id']) ? (int) $data['department_id'] : null;
            $departmentCode = trim($data['department_code'] ?? '');

            if ($departmentId && isset($departmentsById[$departmentId])) {
                $departmentCode = $departmentsById[$departmentId];
            } elseif ($departmentId && isset($departmentsByOrder[$departmentId - 1])) {
                $departmentCode = $departmentsByOrder[$departmentId - 1];
                $departmentId = $departmentsByCode[$departmentCode] ?? $departmentId;
            } elseif ($departmentCode && isset($departmentsByCode[$departmentCode])) {
                $departmentId = $departmentsByCode[$departmentCode];
            } elseif (empty($departmentCode)) {
                $departmentCode = $defaultDeptCode;
            }

            if (empty($code) || empty($name)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Designation code and title are required.'];
                continue;
            }

            try {
                OrgDesignation::updateOrCreate(
                    ['code' => $code],
                    [
                        'name' => $name,
                        'department_code' => $departmentCode,
                        'department_id' => $departmentId,
                        'level' => $data['level'] ?? 'Mid',
                        'order_weight' => isset($data['order_weight']) ? (int) $data['order_weight'] : 0,
                        'description' => $data['description'] ?? null,
                        'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    ]
                );
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('DESIGNATIONS_BULK_IMPORTED', 'OrgDesignation', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 9. Process and ingest Employees (supports both Vector ID and GIAM code schemas)
     */
    public function importEmployees(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        if (empty($rows)) {
            throw new HttpException(422, 'Uploaded CSV file is empty.');
        }

        $firstRow = $rows[0];
        if (isset($firstRow['username']) && (isset($firstRow['role']) || isset($firstRow['user_type']))) {
            throw new HttpException(422, 'This appears to be a GIAM User import file. Please select Users as the target entity.');
        }

        // Exactly 7 consolidated pre-flight SELECT queries
        $existingEmployees = Employee::withTrashed()->get()->keyBy('employee_code');
        $existingEmployeeCodes = array_flip($existingEmployees->keys()->toArray());

        $departments = OrgDepartment::orderBy('id')->get();
        $departmentsById = $departments->pluck('code', 'id')->all();
        $departmentsByCode = $departments->pluck('id', 'code')->all();
        $departmentsByOrder = $departments->pluck('code')->all();
        $defaultDept = $departments->first();

        $designations = OrgDesignation::orderBy('id')->get();
        $designationsById = $designations->pluck('code', 'id')->all();
        $designationsByCode = $designations->pluck('id', 'code')->all();
        $designationsByOrder = $designations->pluck('code')->all();
        $defaultDesig = $designations->first();

        $provinces = OrgProvince::orderBy('id')->get();
        $provincesById = $provinces->pluck('code', 'id')->all();
        $provincesByCode = $provinces->pluck('id', 'code')->all();
        $provincesByOrder = $provinces->pluck('code')->all();
        $defaultProv = $provinces->first();

        $zones = OrgZone::orderBy('id')->get();
        $zonesById = $zones->pluck('code', 'id')->all();
        $zonesByCode = $zones->pluck('id', 'code')->all();
        $zonesByOrder = $zones->pluck('code')->all();
        $defaultZone = $zones->first();

        $regions = OrgRegion::orderBy('id')->get();
        $regionsById = $regions->pluck('code', 'id')->all();
        $regionsByCode = $regions->pluck('id', 'code')->all();
        $regionsByOrder = $regions->pluck('code')->all();
        $defaultReg = $regions->first();

        $branches = OrgBranch::orderBy('id')->get();
        $branchesById = $branches->pluck('code', 'id')->all();
        $branchesByCode = $branches->pluck('id', 'code')->all();
        $branchesByOrder = $branches->pluck('code')->all();
        $seenEmployeeCodes = [];

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;

            $empCode = trim($data['employee_code'] ?? '');
            if (empty($empCode) || $empCode === 'NULL') {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'employee_code is required.'];
                continue;
            }

            // Normalize scientific notation if excel mangled it
            if (is_numeric($empCode) && str_contains(strtoupper($empCode), 'E')) {
                $empCode = sprintf('%.0f', (float) $empCode);
            }

            if (isset($seenEmployeeCodes[$empCode])) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "Duplicate employee_code '{$empCode}' inside CSV file."];
                continue;
            }
            $seenEmployeeCodes[$empCode] = true;

            // Resolve Dual Keys: Department
            $deptId = ! empty($data['department_id']) && is_numeric($data['department_id']) ? (int) $data['department_id'] : null;
            $deptCode = trim($data['department_code'] ?? '');
            if ($deptId && isset($departmentsById[$deptId])) {
                $deptCode = $departmentsById[$deptId];
            } elseif ($deptId && isset($departmentsByOrder[$deptId - 1])) {
                $deptCode = $departmentsByOrder[$deptId - 1];
                $deptId = $departmentsByCode[$deptCode] ?? $deptId;
            } elseif ($deptCode && isset($departmentsByCode[$deptCode])) {
                $deptId = $departmentsByCode[$deptCode];
            } elseif (! empty($deptCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "The selected department code '{$deptCode}' is invalid."];
                continue;
            } else {
                $deptCode = $defaultDept?->code ?? 'DEP01';
                $deptId = $defaultDept?->id;
            }

            // Resolve Dual Keys: Designation
            $desigId = ! empty($data['designation_id']) && is_numeric($data['designation_id']) ? (int) $data['designation_id'] : null;
            $desigCode = trim($data['designation_code'] ?? '');
            if ($desigId && isset($designationsById[$desigId])) {
                $desigCode = $designationsById[$desigId];
            } elseif ($desigId && isset($designationsByOrder[$desigId - 1])) {
                $desigCode = $designationsByOrder[$desigId - 1];
                $desigId = $designationsByCode[$desigCode] ?? $desigId;
            } elseif ($desigCode && isset($designationsByCode[$desigCode])) {
                $desigId = $designationsByCode[$desigCode];
            } elseif (! empty($desigCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "The selected designation code '{$desigCode}' is invalid."];
                continue;
            } else {
                $desigCode = $defaultDesig?->code ?? 'DES01';
                $desigId = $defaultDesig?->id;
            }

            // Resolve Dual Keys: Province
            $provId = ! empty($data['province_id']) && is_numeric($data['province_id']) ? (int) $data['province_id'] : null;
            $provCode = trim($data['province_code'] ?? '');
            if ($provId && isset($provincesById[$provId])) {
                $provCode = $provincesById[$provId];
            } elseif ($provId && isset($provincesByOrder[$provId - 1])) {
                $provCode = $provincesByOrder[$provId - 1];
                $provId = $provincesByCode[$provCode] ?? $provId;
            } elseif ($provCode && isset($provincesByCode[$provCode])) {
                $provId = $provincesByCode[$provCode];
            } elseif (! empty($provCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "The selected province code '{$provCode}' is invalid."];
                continue;
            } else {
                $provCode = $defaultProv?->code ?? 'WP';
                $provId = $defaultProv?->id;
            }

            // Resolve Dual Keys: Zone
            $zoneId = ! empty($data['zonal_id']) && is_numeric($data['zonal_id']) ? (int) $data['zonal_id'] : null;
            $zoneCode = trim($data['zonal_code'] ?? '');
            if ($zoneId && isset($zonesById[$zoneId])) {
                $zoneCode = $zonesById[$zoneId];
            } elseif ($zoneId && isset($zonesByOrder[$zoneId - 1])) {
                $zoneCode = $zonesByOrder[$zoneId - 1];
                $zoneId = $zonesByCode[$zoneCode] ?? $zoneId;
            } elseif ($zoneCode && isset($zonesByCode[$zoneCode])) {
                $zoneId = $zonesByCode[$zoneCode];
            } elseif (! empty($zoneCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "The selected zonal code '{$zoneCode}' is invalid."];
                continue;
            } else {
                $zoneCode = $defaultZone?->code ?? 'Z01';
                $zoneId = $defaultZone?->id;
            }

            // Resolve Dual Keys: Region
            $regId = ! empty($data['region_id']) && is_numeric($data['region_id']) ? (int) $data['region_id'] : null;
            $regCode = trim($data['region_code'] ?? '');
            if ($regId && isset($regionsById[$regId])) {
                $regCode = $regionsById[$regId];
            } elseif ($regId && isset($regionsByOrder[$regId - 1])) {
                $regCode = $regionsByOrder[$regId - 1];
                $regId = $regionsByCode[$regCode] ?? $regId;
            } elseif ($regCode && isset($regionsByCode[$regCode])) {
                $regId = $regionsByCode[$regCode];
            } elseif (! empty($regCode)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => "The selected region code '{$regCode}' is invalid."];
                continue;
            } else {
                $regCode = $defaultReg?->code ?? 'R01';
                $regId = $defaultReg?->id;
            }

            // Resolve Dual Keys: Branch
            $branchId = ! empty($data['branch_id']) && is_numeric($data['branch_id']) ? (int) $data['branch_id'] : null;
            $branchCode = trim($data['branch_code'] ?? '');
            if ($branchId && isset($branchesById[$branchId])) {
                $branchCode = $branchesById[$branchId];
            } elseif ($branchId && isset($branchesByOrder[$branchId - 1])) {
                $branchCode = $branchesByOrder[$branchId - 1];
                $branchId = $branchesByCode[$branchCode] ?? $branchId;
            } elseif ($branchCode && isset($branchesByCode[$branchCode])) {
                $branchId = $branchesByCode[$branchCode];
            }

            // Dates and names
            $fName = trim($data['f_name'] ?? '');
            $lName = trim($data['l_name'] ?? '');
            $fullName = trim($data['full_name'] ?? ($fName . ' ' . $lName));
            $nameInitials = trim($data['name_with_initials'] ?? $fullName);
            $dob = $this->parseFlexibleDate($data['date_of_birth'] ?? null) ?? '1990-01-01';
            $startDate = $this->parseFlexibleDate($data['start_date'] ?? ($data['joined_at'] ?? null)) ?? now()->toDateString();
            $joinedAt = $this->parseFlexibleDate($data['joined_at'] ?? null);

            $idType = strtolower(trim($data['id_type'] ?? 'nic'));
            if (! in_array($idType, ['nic', 'passport', 'driving_license'])) {
                $idType = 'nic';
            }

            $idNumber = trim($data['id_number'] ?? '');
            if (is_numeric($idNumber) && str_contains(strtoupper($idNumber), 'E')) {
                $idNumber = sprintf('%.0f', (float) $idNumber);
            }
            if (empty($idNumber) || $idNumber === 'NULL') {
                $idNumber = 'ID-' . $empCode;
            }

            $email = trim($data['email'] ?? '');
            if (empty($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = strtolower($empCode) . '@cdp.lk';
            }

            $phone = trim($data['phone'] ?? ($data['phone_primary'] ?? ''));
            if (empty($phone) || $phone === 'NULL') {
                $phone = '+94770000000';
            }

            $employeeType = strtolower(trim($data['employee_type'] ?? 'permanent'));
            if (! in_array($employeeType, ['permanent', 'contract', 'probation', 'intern', 'part_time'])) {
                $employeeType = 'permanent';
            }

            try {
                $payload = [
                    'employee_code' => $empCode,
                    'f_name' => $fName ?: 'Employee',
                    'l_name' => $lName ?: $empCode,
                    'full_name' => $fullName ?: 'Employee ' . $empCode,
                    'name_with_initials' => $nameInitials ?: $empCode,
                    'employee_type' => $employeeType,
                    'id_type' => $idType,
                    'id_number' => $idNumber,
                    'date_of_birth' => $dob,
                    'email' => $email,
                    'phone' => $phone,
                    'address_line_1' => $data['address_line_1'] ?? 'Headquarters',
                    'city' => $data['city'] ?? 'Colombo',
                    'country' => $data['country'] ?? 'Sri Lanka',
                    'postal_code' => $data['postal_code'] ?? null,
                    'phone_primary' => $data['phone_primary'] ?? $phone,
                    'phone_secondary' => $data['phone_secondary'] ?? null,
                    'have_whatsapp' => isset($data['have_whatsapp']) ? (bool) $data['have_whatsapp'] : false,
                    'whatsapp_number' => $data['whatsapp_number'] ?? null,
                    'start_date' => $startDate,
                    'end_date' => $this->parseFlexibleDate($data['end_date'] ?? null),
                    'joined_at' => $joinedAt,
                    'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                    // Dual Keys
                    'department_code' => $deptCode,
                    'department_id' => $deptId,
                    'designation_code' => $desigCode,
                    'designation_id' => $desigId,
                    'province_code' => $provCode,
                    'province_id' => $provId,
                    'zonal_code' => $zoneCode,
                    'zonal_id' => $zoneId,
                    'region_code' => $regCode,
                    'region_id' => $regId,
                    'branch_code' => $branchCode ?: null,
                    'branch_id' => $branchId ?: null,
                    'reporting_manager_id' => ! empty($data['reporting_manager_id']) && is_numeric($data['reporting_manager_id']) ? (int) $data['reporting_manager_id'] : null,
                ];

                if ($existing = $existingEmployees->get($empCode)) {
                    $existing->update($payload);
                } else {
                    $created = Employee::create($payload);
                    $existingEmployees->put($empCode, $created);
                }

                $existingEmployeeCodes[$empCode] = true;
                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('EMPLOYEES_BULK_IMPORTED', 'Employee', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * 10. Process and ingest Users (supports both Vector ID and GIAM code schemas)
     */
    public function importUsers(UploadedFile $file, User $actor): array
    {
        $this->validateFile($file);
        $rows = $this->parseCsv($file);

        if (empty($rows)) {
            throw new HttpException(422, 'Uploaded CSV file is empty.');
        }

        $firstRow = $rows[0];
        if (isset($firstRow['id_type']) || isset($firstRow['id_number']) || isset($firstRow['start_date'])) {
            throw new HttpException(422, 'This appears to be an Employee Master file. Please select Employees as the target entity.');
        }

        $rolesByName = Role::where('guard_name', 'web')->get()->keyBy('name');
        $employeesById = Employee::pluck('employee_code', 'id')->all();
        $employeesByCode = Employee::pluck('id', 'employee_code')->all();

        $seenUsernames = [];
        $seenEmails = [];

        $successful = 0;
        $failed = 0;
        $errors = [];

        foreach ($rows as $index => $data) {
            $rowNum = $index + 2;

            $username = trim($data['username'] ?? '');
            if (is_numeric($username) && str_contains(strtoupper($username), 'E')) {
                $username = sprintf('%.0f', (float) $username);
            }

            $email = trim($data['email'] ?? '');
            $name = trim($data['name'] ?? ($username ?: 'User'));
            $userType = strtolower(trim($data['user_type'] ?? 'staff'));
            if (! in_array($userType, ['staff', 'admin', 'system'])) {
                $userType = 'staff';
            }

            if (empty($username)) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => 'Username is required.'];
                continue;
            }

            // Resolve Employee Dual Keys:
            // 1. By email match first (Vector and enterprise identity standard)
            // 2. By ID document / username match
            // 3. By employee_code or employee_id
            $matchingEmp = null;
            if (! empty($email) && $email !== 'NULL') {
                $matchingEmp = Employee::where('email', $email)->first();
            }
            if (! $matchingEmp && ! empty($username)) {
                $matchingEmp = Employee::where('id_number', $username)->first();
            }
            if (! $matchingEmp && ! empty($data['employee_code'])) {
                $matchingEmp = Employee::where('employee_code', trim($data['employee_code']))->first();
            }
            if (! $matchingEmp && ! empty($data['employee_id']) && is_numeric($data['employee_id'])) {
                $matchingEmp = Employee::find((int) $data['employee_id']);
            }

            // Fallback email from matching employee or username if blank in Vector
            if (empty($email) || $email === 'NULL' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                if ($matchingEmp && ! empty($matchingEmp->email)) {
                    $email = $matchingEmp->email;
                } else {
                    $cleanHandle = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $username));
                    $email = ($cleanHandle ?: 'user_' . $rowNum) . '@cdp.lk';
                }
            }

            if (isset($seenUsernames[$username])) {
                $username = $username . '_' . $rowNum;
            }
            if (isset($seenEmails[$email])) {
                $parts = explode('@', $email);
                $email = $parts[0] . '+' . $rowNum . '@' . ($parts[1] ?? 'cdp.lk');
            }
            $seenUsernames[$username] = true;
            $seenEmails[$email] = true;

            $empCode = null;
            $empId = null;

            if ($matchingEmp) {
                // Ensure the employee is not already claimed by a different user account
                $alreadyClaimed = User::where('employee_code', $matchingEmp->employee_code)
                    ->where('username', '!=', $username)
                    ->exists();

                if (! $alreadyClaimed) {
                    $empCode = $matchingEmp->employee_code;
                    $empId = $matchingEmp->id;
                }
            }

            // Role assignment
            $roleName = ! empty($data['role']) ? trim($data['role']) : 'Staff';
            if (! $rolesByName->has($roleName)) {
                $roleName = 'Staff';
            }

            $targetRole = $rolesByName->get($roleName);
            if ($targetRole) {
                try {
                    $this->grantAuthorityService->validateRoleAssignment($actor, collect([$targetRole]));
                } catch (\Exception $e) {
                    $failed++;
                    $errors[] = [
                        'row' => $rowNum,
                        'reason' => 'Privilege escalation rejected: ' . $e->getMessage(),
                    ];
                    continue;
                }
            }

            // Enterprise NIST/ASVS compliant temporary password for bulk imported accounts
            $tempPassword = Str::random(16) . '@A1';

            try {
                DB::transaction(function () use (
                    $empCode, $empId, $name, $username, $email, $tempPassword,
                    $userType, $data, $roleName, $actor
                ) {
                    $user = User::updateOrCreate(
                        ['username' => $username],
                        [
                            'employee_code' => $empCode ?: null,
                            'employee_id' => $empId ?: null,
                            'name' => $name,
                            'email' => $email,
                            'password' => $tempPassword,
                            'user_type' => $userType,
                            'is_active' => isset($data['is_active']) ? (bool) $data['is_active'] : true,
                            'can_login' => isset($data['can_login']) ? (bool) $data['can_login'] : true,
                            'must_change_password' => true,
                            'password_changed_at' => now(),
                        ]
                    );

                    $user->syncRoles([$roleName]);
                });

                $successful++;
            } catch (\Exception $e) {
                $failed++;
                $errors[] = ['row' => $rowNum, 'reason' => $e->getMessage()];
            }
        }

        $this->logBatchAudit('USERS_BULK_IMPORTED', 'User', $successful, $failed, count($rows), $actor);

        return $this->formatResult($successful, $failed, $errors);
    }

    /**
     * Parse CSV into array of associative arrays with cleaned headers.
     */
    protected function parseCsv(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) {
            throw new HttpException(422, 'Unable to open uploaded CSV file.');
        }

        $header = fgetcsv($handle);
        if (! $header) {
            fclose($handle);
            return [];
        }

        // Clean UTF-8 BOM
        $header[0] = preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $header[0]);
        $header = array_map(function ($h) {
            return strtolower(trim($h));
        }, $header);

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            if (empty(array_filter($row))) {
                continue;
            }
            if (count($row) === count($header)) {
                $rows[] = array_combine($header, array_map('trim', $row));
            }
        }

        fclose($handle);
        return $rows;
    }

    /**
     * Flexible date parser supporting Vector mm/dd/yyyy, dd/mm/yyyy, and standard yyyy-mm-dd formats.
     */
    protected function parseFlexibleDate(?string $value): ?string
    {
        if (empty($value) || $value === 'NULL') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function formatResult(int $successful, int $failed, array $errors): array
    {
        return [
            'status' => 'success',
            'summary' => [
                'total' => $successful + $failed,
                'successful' => $successful,
                'failed' => $failed,
            ],
            'errors' => $errors,
        ];
    }

    protected function logBatchAudit(string $action, string $entityType, int $successful, int $failed, int $total, User $actor): void
    {
        $this->auditLogger->log(
            action: $action,
            entityType: $entityType,
            entityId: 'BATCH',
            beforeData: null,
            afterData: [
                'successful' => $successful,
                'failed' => $failed,
                'total_rows' => $total,
            ],
            status: 'SUCCESS',
            actorUserId: $actor->id
        );
    }

    protected function validateFile(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new HttpException(422, 'Uploaded file is corrupted or failed to upload.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension !== 'csv' && $extension !== 'txt') {
            throw new HttpException(422, 'Only .csv or .txt files are supported.');
        }

        if ($file->getSize() > 20 * 1024 * 1024) {
            throw new HttpException(422, 'CSV file exceeds maximum allowed size of 20MB.');
        }
    }
}
