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
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Standardized Bulk Ingestion Service aligned with Vector (cdp-inventory-api-main).
 *
 * Uses Vector's CSV template headers, *_code foreign-key resolution, preprocessing,
 * per-row transactions, and updateOrCreate semantics, while preserving GIAM's
 * ImportJob tracking, audit logging, and error-report CSVs.
 */
class BulkImportService
{
    /** The ImportJob being processed, recorded on users created by it (credentials are sent later). */
    protected ?int $currentImportJobId = null;

    public function __construct(
        protected AuditLoggerService $auditLogger,
        protected UserCreationService $userCreationService,
        protected PermissionGrantAuthorityService $grantAuthorityService
    ) {}

    /**
     * Get configuration for all importable tables using Vector *_code identifiers.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getImportableConfig(): array
    {
        return [
            'countries' => [
                'model' => OrgCountry::class,
                'audit_entity' => 'OrgCountry',
                'audit_action' => 'COUNTRIES_BULK_IMPORTED',
                'unique_key' => 'code',
                'fillable' => ['name', 'code', 'description', 'is_active'],
            ],
            'provinces' => [
                'model' => OrgProvince::class,
                'audit_entity' => 'OrgProvince',
                'audit_action' => 'PROVINCES_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'country_id' => ['model' => OrgCountry::class, 'foreign_key' => 'country_id', 'code_column' => 'country_code', 'parent_code_attr' => 'code', 'required' => true],
                ],
                'fillable' => ['country_id', 'name', 'code', 'is_active'],
            ],
            'zonals' => [
                'model' => OrgZone::class,
                'audit_entity' => 'OrgZone',
                'audit_action' => 'ZONES_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'province_id' => ['model' => OrgProvince::class, 'foreign_key' => 'province_id', 'code_column' => 'province_code', 'parent_code_attr' => 'code', 'required' => true],
                ],
                'fillable' => ['province_id', 'name', 'code', 'is_active'],
            ],
            'regions' => [
                'model' => OrgRegion::class,
                'audit_entity' => 'OrgRegion',
                'audit_action' => 'REGIONS_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'zonal_id' => ['model' => OrgZone::class, 'foreign_key' => 'zonal_id', 'code_column' => 'zonal_code', 'parent_code_attr' => 'code', 'required' => true],
                ],
                'fillable' => ['zonal_id', 'name', 'code', 'is_active'],
            ],
            'groups' => [
                'model' => OrgGroup::class,
                'audit_entity' => 'OrgGroup',
                'audit_action' => 'GROUPS_BULK_IMPORTED',
                'unique_key' => 'code',
                'fillable' => ['name', 'code', 'description', 'is_active'],
            ],
            'branches' => [
                'model' => OrgBranch::class,
                'audit_entity' => 'OrgBranch',
                'audit_action' => 'BRANCHES_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'province_id' => ['model' => OrgProvince::class, 'foreign_key' => 'province_id', 'code_column' => 'province_code', 'parent_code_attr' => 'code', 'required' => false],
                    'zone_id' => ['model' => OrgZone::class, 'foreign_key' => 'zone_id', 'code_column' => 'zonal_code', 'alias_code' => 'zone_code', 'parent_code_attr' => 'code', 'required' => false],
                    'region_id' => ['model' => OrgRegion::class, 'foreign_key' => 'region_id', 'code_column' => 'region_code', 'parent_code_attr' => 'code', 'required' => true],
                    'group_id' => ['model' => OrgGroup::class, 'foreign_key' => 'group_id', 'code_column' => 'group_code', 'parent_code_attr' => 'code', 'required' => false],
                ],
                'fillable' => [
                    'name', 'code', 'group_id', 'address_line1', 'address_line2', 'city', 'postal_code',
                    'zone_id', 'region_id', 'province_id', 'phone_primary', 'phone_secondary', 'email',
                    'fax', 'opening_date', 'branch_type', 'latitude', 'longitude', 'is_active', 'is_head_office',
                ],
            ],
            'departments' => [
                'model' => OrgDepartment::class,
                'audit_entity' => 'OrgDepartment',
                'audit_action' => 'DEPARTMENTS_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'head_id' => ['model' => Employee::class, 'foreign_key' => 'head_id', 'code_column' => 'head_code', 'parent_code_attr' => 'employee_code', 'required' => false],
                ],
                'fillable' => ['name', 'code', 'description', 'head_id', 'is_active'],
            ],
            'designations' => [
                'model' => OrgDesignation::class,
                'audit_entity' => 'OrgDesignation',
                'audit_action' => 'DESIGNATIONS_BULK_IMPORTED',
                'unique_key' => 'code',
                'dependencies' => [
                    'department_id' => ['model' => OrgDepartment::class, 'foreign_key' => 'department_id', 'code_column' => 'department_code', 'parent_code_attr' => 'code', 'required' => true],
                ],
                'fillable' => ['name', 'code', 'department_id', 'level', 'order_weight', 'is_top_level', 'description', 'is_active'],
            ],
            'employees' => [
                'model' => Employee::class,
                'audit_entity' => 'Employee',
                'audit_action' => 'EMPLOYEES_BULK_IMPORTED',
                'unique_key' => 'employee_code',
                'dependencies' => [
                    'province_id' => ['model' => OrgProvince::class, 'foreign_key' => 'province_id', 'code_column' => 'province_code', 'parent_code_attr' => 'code', 'required' => false],
                    'zonal_id' => ['model' => OrgZone::class, 'foreign_key' => 'zonal_id', 'code_column' => 'zonal_code', 'parent_code_attr' => 'code', 'required' => false],
                    'region_id' => ['model' => OrgRegion::class, 'foreign_key' => 'region_id', 'code_column' => 'region_code', 'parent_code_attr' => 'code', 'required' => false],
                    'branch_id' => ['model' => OrgBranch::class, 'foreign_key' => 'branch_id', 'code_column' => 'branch_code', 'parent_code_attr' => 'code', 'required' => false],
                    'department_id' => ['model' => OrgDepartment::class, 'foreign_key' => 'department_id', 'code_column' => 'department_code', 'parent_code_attr' => 'code', 'required' => false],
                    'designation_id' => ['model' => OrgDesignation::class, 'foreign_key' => 'designation_id', 'code_column' => 'designation_code', 'parent_code_attr' => 'code', 'required' => true],
                    'reporting_manager_id' => ['model' => Employee::class, 'foreign_key' => 'reporting_manager_id', 'code_column' => 'reporting_manager_code', 'parent_code_attr' => 'employee_code', 'required' => false],
                ],
                'fillable' => [
                    'f_name', 'l_name', 'full_name', 'name_with_initials', 'employee_code',
                    'reporting_manager_id', 'province_id', 'region_id', 'zonal_id', 'branch_id',
                    'department_id', 'designation_id', 'employee_type', 'id_type', 'id_number',
                    'date_of_birth', 'email', 'phone', 'address_line_1', 'city', 'state', 'country',
                    'postal_code', 'phone_primary', 'phone_secondary', 'have_whatsapp', 'whatsapp_number',
                    'start_date', 'end_date', 'joined_at', 'is_active',
                ],
            ],
            'users' => [
                'model' => User::class,
                'audit_entity' => 'User',
                'audit_action' => 'USERS_BULK_IMPORTED',
                'unique_key' => 'username',
                'dependencies' => [
                    'employee_id' => ['model' => Employee::class, 'foreign_key' => 'employee_id', 'code_column' => 'employee_code', 'parent_code_attr' => 'employee_code', 'required' => false],
                ],
                'special_fields' => ['role'],
                'fillable' => ['name', 'username', 'email', 'user_type', 'employee_id', 'is_active', 'can_login'],
            ],
        ];
    }

    /**
     * Normalize entity alias (e.g., zones -> zonals).
     */
    protected function normalizeEntityKey(string $entity): string
    {
        $key = strtolower(trim($entity));

        return $key === 'zones' ? 'zonals' : $key;
    }

    /**
     * Get CSV template headers for a specified entity (Vector exact order).
     *
     * @return list<string>
     */
    public function getTemplateHeaders(string $entity): array
    {
        return $this->getTemplateData($entity)['headers'];
    }

    /**
     * Get template data (filename, headers, and sample row) matching Vector exactly.
     *
     * @return array{filename: string, headers: list<string>, sample: list<string>}
     */
    public function getTemplateData(string $entity): array
    {
        $table = $this->normalizeEntityKey($entity);
        $configs = $this->getImportableConfig();

        if (! isset($configs[$table])) {
            throw new HttpException(404, "Unknown entity: {$entity}");
        }

        $config = $configs[$table];
        $fkToCode = [];
        foreach (($config['dependencies'] ?? []) as $fk => $dep) {
            if (! empty($dep['code_column'])) {
                $fkToCode[$fk] = $dep['code_column'];
            }
        }
        $headers = array_map(fn ($col) => $fkToCode[$col] ?? $col, $config['fillable']);
        if (isset($config['special_fields'])) {
            $headers = array_merge($headers, $config['special_fields']);
        }
        if (! in_array($config['unique_key'], $headers, true)) {
            $headers[] = $config['unique_key'];
        }
        $headers = array_values(array_unique($headers));

        $sampleData = [
            'name' => 'Sample Name',
            'code' => 'CODE001',
            'description' => 'Sample description.',
            'is_active' => '1',
            'country_id' => '1',
            'province_id' => '1',
            'zonal_id' => '1',
            'zone_id' => '1',
            'region_id' => '1',
            'group_id' => '1',
            'branch_id' => '1',
            'department_id' => '1',
            'designation_id' => '1',
            'head_id' => '1',
            'reporting_manager_id' => '1',
            'employee_id' => '1',
            'level' => 'senior',
            'order_weight' => '30',
            'is_top_level' => '0',
            'address_line1' => '123 Galle Road',
            'address_line2' => 'Level 4',
            'address_line_1' => '123 Galle Road',
            'city' => 'Colombo',
            'state' => 'Western Province',
            'country' => 'Sri Lanka',
            'postal_code' => '00300',
            'phone_primary' => '+94771234567',
            'phone_secondary' => '+94777654321',
            'phone' => '+94112345678',
            'whatsapp_number' => '+94771234567',
            'have_whatsapp' => '1',
            'email' => 'sample.user@cdp.lk',
            'fax' => '+94112345679',
            'opening_date' => '2026-01-15',
            'branch_type' => 'main',
            'latitude' => '6.9271',
            'longitude' => '79.8612',
            'is_head_office' => '0',
            'f_name' => 'Kasun',
            'l_name' => 'Perera',
            'full_name' => 'Kasun Perera',
            'name_with_initials' => 'K. Perera',
            'employee_code' => 'EMP001',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '199012345678',
            'date_of_birth' => '1990-05-20',
            'start_date' => '2026-01-01',
            'end_date' => '',
            'joined_at' => '2026-01-01 09:00:00',
            'username' => 'kperera',
            // Left blank on purpose: GIAM then creates a temporary password and sends it to the user.
            // A sample password here would be copied into real rows and become a known password.
            'password' => '',
            'user_type' => 'staff',
            'can_login' => '1',
            // Example role read from the database: the one with the fewest permissions (never a hardcoded name)
            'role' => (string) (Role::where('guard_name', 'web')->withCount('permissions')->orderBy('permissions_count')->orderBy('id')->value('name') ?? ''),
        ];

        $sampleRow = [];
        foreach ($headers as $header) {
            $sampleRow[] = $sampleData[$header] ?? '1';
        }

        return [
            'filename' => "{$table}_import_template.csv",
            'headers' => $headers,
            'sample' => $sampleRow,
        ];
    }

    /**
     * Process an asynchronous or tracked persistent ImportJob.
     */
    public function processImportJob(\App\Models\ImportJob $job): array
    {
        // The import runs with the authority of the person who started it, never a stand-in account
        $actor = $job->user;
        if (! $actor) {
            throw new \RuntimeException('The account that started this import no longer exists or is deactivated. Start the import again.');
        }

        $this->currentImportJobId = $job->id;
        try {
            $result = $this->importEntity($job->entity_type, $job->file_path, $actor);
        } finally {
            $this->currentImportJobId = null;
        }

        $successful = $result['summary']['successful'] ?? $result['successful'] ?? 0;
        $failed = $result['summary']['failed'] ?? $result['failed'] ?? 0;
        $total = $result['summary']['total'] ?? $result['total_rows'] ?? ($successful + $failed);
        $allErrors = $result['all_errors'] ?? $result['errors'] ?? [];
        $parsedRowsByNumber = $result['parsed_rows'] ?? [];

        $hasErrorReport = false;
        if (! empty($allErrors)) {
            $reportPath = $this->generateErrorReportCsv($job->uuid, $job->entity_type, $parsedRowsByNumber, $allErrors);
            $hasErrorReport = $reportPath !== null;
        }

        $job->update([
            'total_rows' => $total,
            'processed_rows' => $successful + $failed,
            'successful_rows' => $successful,
            'failed_rows' => $failed,
            'errors' => $result['errors'] ?? [],
        ]);

        unset($result['all_errors'], $result['parsed_rows']);
        $result['has_error_report'] = $hasErrorReport;
        if ($hasErrorReport) {
            $result['error_report_url'] = url("/api/v1/bulk-import/jobs/{$job->uuid}/error-report");
        }

        return $result;
    }

    /**
     * Universal router to import any master entity using Vector's exact row-by-row engine.
     */
    public function importEntity(string $entity, UploadedFile|string $file, User $actor): array
    {
        $this->validateFile($file);
        $table = $this->normalizeEntityKey($entity);
        $configs = $this->getImportableConfig();

        if (! isset($configs[$table])) {
            throw new HttpException(404, "Unknown import entity: {$entity}");
        }

        $config = $configs[$table];

        // R3: Enforce strict upload order — reject child upload if required parent table is empty
        $requiredParents = [
            'provinces' => [OrgCountry::class, 'countries'],
            'zonals' => [OrgProvince::class, 'provinces'],
            'regions' => [OrgZone::class, 'zones'],
            'branches' => [OrgRegion::class, 'regions'],
            'designations' => [OrgDepartment::class, 'departments'],
            'employees' => [OrgDesignation::class, 'designations'],
        ];
        if (isset($requiredParents[$table])) {
            [$parentModel, $parentLabel] = $requiredParents[$table];
            if ($parentModel::count() === 0) {
                throw new HttpException(422, "Upload {$parentLabel} first.");
            }
        }

        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new HttpException(422, 'Unable to open uploaded CSV file.');
        }

        $headers = fgetcsv($handle);
        if (! $headers) {
            fclose($handle);
            throw new HttpException(422, 'Empty or invalid CSV file.');
        }

        // Clean UTF-8 BOM and trim headers (matches Vector)
        $headers = array_map(fn ($header) => trim((string) $header, "\xEF\xBB\xBF"), $headers);
        $headers = array_map('trim', $headers);

        // Pre-scan employee_codes for forward reporting_manager_code references
        $csvEmployeeCodes = [];
        if ($table === 'employees') {
            $empCodeIdx = array_search('employee_code', $headers, true);
            if ($empCodeIdx !== false) {
                while (($scanRow = fgetcsv($handle)) !== false) {
                    if (isset($scanRow[$empCodeIdx]) && trim((string) $scanRow[$empCodeIdx]) !== '') {
                        $csvEmployeeCodes[strtoupper(trim((string) $scanRow[$empCodeIdx]))] = true;
                    }
                }
                rewind($handle);
                fgetcsv($handle); // skip header
            }
        }

        $successful = 0;
        $failed = 0;
        $errors = [];
        $failedRowsByNumber = [];
        $seenUniqueKeys = [];
        $seenEmails = [];
        $seenPhones = [];
        $deferredManagers = [];
        $preloadedRoles = ($table === 'users')
            ? Role::where('guard_name', 'web')->with('permissions')->get()->keyBy('name')->all()
            : [];
        $chunk = [];
        $rowNumber = 1;

        while (($rowData = fgetcsv($handle)) !== false) {
            $rowNumber++;

            // Skip completely empty trailing lines
            if (count($rowData) === 1 && ($rowData[0] === null || trim((string) $rowData[0]) === '')) {
                continue;
            }

            if (count($headers) !== count($rowData)) {
                $failed++;
                $reason = 'Column count mismatch. Expected '.count($headers).', got '.count($rowData);
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => 'row',
                    'reason' => $reason,
                    'error' => $reason,
                ];
                continue;
            }

            $rawAssoc = array_combine($headers, $rowData);
            $data = $this->cleanData($rawAssoc);

            // R5: Reject duplicate unique key / email within the same CSV file
            $uKey = $config['unique_key'];
            $uVal = isset($data[$uKey]) ? strtolower((string) $data[$uKey]) : '';
            if ($uVal !== '' && isset($seenUniqueKeys[$uVal])) {
                $failed++;
                $reason = "Duplicate {$uKey} '{$data[$uKey]}' within the same CSV file.";
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => $uKey,
                    'reason' => $reason,
                    'error' => $reason,
                ];
                $failedRowsByNumber[$rowNumber] = $rawAssoc;
                continue;
            }
            if ($table === 'users' && ! empty($data['email'])) {
                $emailKey = strtolower((string) $data['email']);
                if (isset($seenEmails[$emailKey])) {
                    $failed++;
                    $reason = "Duplicate email '{$data['email']}' within the same CSV file.";
                    $errors[] = [
                        'row' => $rowNumber,
                        'field' => 'email',
                        'reason' => $reason,
                        'error' => $reason,
                    ];
                    $failedRowsByNumber[$rowNumber] = $rawAssoc;
                    continue;
                }
                $seenEmails[$emailKey] = true;
            }
            if ($table === 'employees') {
                if (! empty($data['email'])) {
                    $emailKey = strtolower((string) $data['email']);
                    if (isset($seenEmails[$emailKey])) {
                        $failed++;
                        $reason = "Duplicate email '{$data['email']}' within the same CSV file.";
                        $errors[] = ['row' => $rowNumber, 'field' => 'email', 'reason' => $reason, 'error' => $reason];
                        $failedRowsByNumber[$rowNumber] = $rawAssoc;
                        continue;
                    }
                    $seenEmails[$emailKey] = true;
                }
                if (! empty($data['phone_primary'])) {
                    $phoneNorm = \App\Services\User\SriLankaPhoneNormalizer::normalize($this->cleanPhoneNumber($data['phone_primary']));
                    if ($phoneNorm && isset($seenPhones[$phoneNorm])) {
                        $failed++;
                        $reason = "Duplicate phone_primary '{$data['phone_primary']}' within the same CSV file.";
                        $errors[] = ['row' => $rowNumber, 'field' => 'phone_primary', 'reason' => $reason, 'error' => $reason];
                        $failedRowsByNumber[$rowNumber] = $rawAssoc;
                        continue;
                    }
                    if ($phoneNorm) {
                        $seenPhones[$phoneNorm] = true;
                    }
                }
            }
            if ($uVal !== '') {
                $seenUniqueKeys[$uVal] = true;
            }

            $chunk[] = [
                'row_number' => $rowNumber,
                'raw' => $rawAssoc,
                'data' => $this->preprocessRowData($data),
            ];

            if (count($chunk) >= 100) {
                $this->processChunk($table, $config, $chunk, $actor, $csvEmployeeCodes, $preloadedRoles, $successful, $failed, $errors, $failedRowsByNumber, $deferredManagers);
                $chunk = [];
            }
        }

        if (! empty($chunk)) {
            $this->processChunk($table, $config, $chunk, $actor, $csvEmployeeCodes, $preloadedRoles, $successful, $failed, $errors, $failedRowsByNumber, $deferredManagers);
        }

        fclose($handle);

        // Pass 2: Resolve deferred reporting_manager_code links for employees
        if (! empty($deferredManagers)) {
            $mgrCodes = array_values(array_unique(array_column($deferredManagers, 'manager_code')));
            $mgrsByCode = Employee::whereIn('employee_code', $mgrCodes)->get()->keyBy(fn ($e) => strtoupper($e->employee_code));
            foreach ($deferredManagers as $item) {
                $mgr = $mgrsByCode[strtoupper($item['manager_code'])] ?? null;
                if ($mgr) {
                    Employee::where('id', $item['employee_id'])->update([
                        'reporting_manager_id' => $mgr->id,
                        'reporting_manager_code' => $mgr->employee_code,
                    ]);
                }
            }
        }

        $this->logBatchAudit(
            $config['audit_action'],
            $config['audit_entity'],
            $successful,
            $failed,
            $successful + $failed,
            $actor
        );

        if ($table === 'users') {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }

        if (! empty($errors)) {
            usort($errors, fn (array $a, array $b) => ($a['row'] ?? 0) <=> ($b['row'] ?? 0));
        }

        $result = $this->formatResult($successful, $failed, $errors);
        $result['parsed_rows'] = $failedRowsByNumber;

        return $result;
    }

    /**
     * Clean and sanitize row input data (matches Vector).
     */
    protected function cleanData(array $data): array
    {
        $cleaned = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                $cleaned[$key] = null;
                continue;
            }
            $trimmed = trim((string) $value);
            if ($trimmed === '' || strtoupper($trimmed) === 'NULL' || $trimmed === '\N') {
                $cleaned[$key] = null;
            } else {
                $cleaned[$key] = $trimmed;
            }
        }

        return $cleaned;
    }

    /**
     * Common Row Data Preprocessing (matches Vector).
     */
    protected function preprocessRowData(array $data): array
    {
        $dateFields = ['opening_date', 'date_of_birth', 'start_date', 'end_date', 'joined_at'];
        foreach ($dateFields as $field) {
            if (! empty($data[$field])) {
                $data[$field] = $this->parseDate($data[$field]);
            }
        }

        $booleanDefaults = [
            'is_active' => true,
            'can_login' => true,
            'is_head_office' => false,
            'have_whatsapp' => false,
            'is_top_level' => false,
        ];
        foreach ($booleanDefaults as $field => $default) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $this->parseBoolean($data[$field], $default);
            }
        }

        $phoneFields = ['phone_primary', 'phone_secondary', 'phone', 'whatsapp_number', 'fax'];
        foreach ($phoneFields as $field) {
            if (! empty($data[$field])) {
                $data[$field] = $this->cleanPhoneNumber($data[$field]);
            }
        }

        return $data;
    }

    protected function parseBoolean($value, bool $default = false): bool
    {
        if ($value === null || trim((string) $value) === '') {
            return $default;
        }
        $val = strtolower(trim((string) $value));
        if (in_array($val, ['1', 'true', 'yes', 'y', 'on'], true)) {
            return true;
        }
        if (in_array($val, ['0', 'false', 'no', 'n', 'off'], true)) {
            return false;
        }

        throw new \InvalidArgumentException("Invalid boolean value '{$value}'. Expected 1/0 or true/false.");
    }

    protected function parseDate($date): ?string
    {
        if (empty($date)) {
            return null;
        }

        $date = trim((string) $date);

        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $date, $matches)) {
            $day = str_pad($matches[1], 2, '0', STR_PAD_LEFT);
            $month = str_pad($matches[2], 2, '0', STR_PAD_LEFT);
            $year = $matches[3];

            if (checkdate((int) $month, (int) $day, (int) $year)) {
                $result = "{$year}-{$month}-{$day}";
                if (! empty($matches[4])) {
                    $hour = str_pad($matches[4], 2, '0', STR_PAD_LEFT);
                    $minute = str_pad($matches[5], 2, '0', STR_PAD_LEFT);
                    $second = ! empty($matches[6]) ? str_pad($matches[6], 2, '0', STR_PAD_LEFT) : '00';
                    $result .= " {$hour}:{$minute}:{$second}";
                }

                return $result;
            }
        }

        try {
            $parsed = Carbon::parse($date);
            $hasTime = in_array($parsed->format('H:i:s'), ['00:00:00'], true) === false;

            return $parsed->format($hasTime ? 'Y-m-d H:i:s' : 'Y-m-d');
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("Invalid date format '{$date}'.");
        }
    }

    protected function cleanPhoneNumber($phone): ?string
    {
        if (empty($phone)) {
            return null;
        }

        return preg_replace('/[^0-9+]/', '', (string) $phone);
    }

    /**
     * Preload parent dependency models and existing unique-key rows once per chunk to eliminate N+1 queries.
     */
    protected function processChunk(
        string $table,
        array $config,
        array $chunk,
        User $actor,
        array $csvEmployeeCodes,
        array $preloadedRoles,
        int &$successful,
        int &$failed,
        array &$errors,
        array &$failedRowsByNumber,
        array &$deferredManagers
    ): void {
        $preloadedDeps = $this->preloadChunkDependencies($table, $config, $chunk);
        if ($table === 'employees') {
            $preloadedUnique = $this->preloadEmployeeUnique($chunk);
            $preloadedExisting = $preloadedUnique['existing_by_code'];
        } else {
            $preloadedUnique = null;
            $preloadedExisting = $this->preloadChunkExisting($config, $chunk);
        }

        foreach ($chunk as $item) {
            $rowNumber = $item['row_number'];
            $data = $item['data'];

            DB::beginTransaction();
            try {
                $deferred = $this->processGenericRow(
                    $config,
                    $data,
                    $actor,
                    $csvEmployeeCodes,
                    $preloadedDeps,
                    $preloadedExisting,
                    $preloadedRoles,
                    $preloadedUnique
                );
                if ($deferred !== null) {
                    $deferredManagers[] = $deferred;
                }
                DB::commit();
                $successful++;
            } catch (\Throwable $e) {
                DB::rollBack();
                if ($e instanceof \App\Exceptions\PrivilegeEscalationException) {
                    // After the row's rollback, so the audit row is kept.
                    $e->audit(['source' => 'bulk_import', 'row' => $rowNumber]);
                }
                $failed++;
                $failedRowsByNumber[$rowNumber] = $item['raw'];
                $errors[] = [
                    'row' => $rowNumber,
                    'field' => $this->inferErrorField($e->getMessage(), $config),
                    'reason' => $e->getMessage(),
                    'error' => $e->getMessage(),
                ];
                continue;
            }
        }
    }

    /**
     * @return array<string, array{by_code: array<string, mixed>, by_id: array<int, mixed>}>
     */
    protected function preloadChunkDependencies(string $table, array $config, array $chunk): array
    {
        $requestsByModel = [];
        foreach ($config['dependencies'] ?? [] as $foreignKey => $dep) {
            $depModel = $dep['model'];
            $codeAttr = $dep['parent_code_attr'] ?? null;
            $codeCol = $dep['code_column'] ?? null;
            $aliasCol = $dep['alias_code'] ?? null;

            if (! isset($requestsByModel[$depModel])) {
                $requestsByModel[$depModel] = ['code_attr' => $codeAttr, 'codes' => [], 'ids' => []];
            }

            foreach ($chunk as $item) {
                $data = $item['data'];
                $codeVal = ($codeCol && ! empty($data[$codeCol])) ? trim((string) $data[$codeCol])
                    : (($aliasCol && ! empty($data[$aliasCol])) ? trim((string) $data[$aliasCol]) : null);
                if ($codeVal !== null) {
                    $requestsByModel[$depModel]['codes'][] = $codeVal;
                } elseif (! empty($data[$foreignKey]) && is_numeric($data[$foreignKey]) && (int) $data[$foreignKey] > 0) {
                    $requestsByModel[$depModel]['ids'][] = (int) $data[$foreignKey];
                }
            }
        }

        $preloaded = [];
        foreach ($requestsByModel as $depModel => $req) {
            $codes = array_values(array_unique($req['codes']));
            $ids = array_values(array_unique($req['ids']));
            $preloaded[$depModel] = ['by_code' => [], 'by_id' => []];
            if ($codes === [] && $ids === []) {
                continue;
            }

            $query = $depModel::query();
            if ($table === 'branches' && $depModel === OrgRegion::class) {
                $query->with('zone.province');
            }

            $codeAttr = $req['code_attr'];
            $query->where(function ($q) use ($codeAttr, $codes, $ids) {
                if ($codeAttr && $codes !== []) {
                    $q->whereIn($codeAttr, $codes);
                }
                if ($ids !== []) {
                    if ($codeAttr && $codes !== []) {
                        $q->orWhereIn('id', $ids);
                    } else {
                        $q->whereIn('id', $ids);
                    }
                }
            });

            foreach ($query->get() as $record) {
                $preloaded[$depModel]['by_id'][$record->id] = $record;
                if ($codeAttr && isset($record->{$codeAttr})) {
                    $preloaded[$depModel]['by_code'][strtolower((string) $record->{$codeAttr})] = $record;
                }
            }
        }

        return $preloaded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function preloadChunkExisting(array $config, array $chunk): array
    {
        $modelClass = $config['model'];
        $uKey = $config['unique_key'];
        $keys = [];
        foreach ($chunk as $item) {
            $val = $item['data'][$uKey] ?? null;
            if ($val !== null && $val !== '') {
                $keys[] = $val;
            }
        }
        $keys = array_values(array_unique($keys));
        if ($keys === []) {
            return [];
        }

        $existing = [];
        foreach ($modelClass::whereIn($uKey, $keys)->get() as $record) {
            $existing[strtolower((string) $record->{$uKey})] = $record;
        }

        return $existing;
    }

    /**
     * @return array{emp_codes: array<string, int>, id_docs: array<string, int>, emp_emails: array<string, int>, emp_phones: array<string, int>, user_emails: array<string, string|null>}
     */
    protected function preloadEmployeeUnique(array $chunk): array
    {
        $emails = [];
        $phones = [];
        $idNumbers = [];
        $empCodes = [];
        foreach ($chunk as $item) {
            $d = $item['data'];
            if (! empty($d['employee_code'])) {
                $empCodes[] = $d['employee_code'];
            }
            if (! empty($d['email'])) {
                $emails[] = $d['email'];
            }
            if (! empty($d['phone_primary'])) {
                $norm = \App\Services\User\SriLankaPhoneNormalizer::normalize((string) $d['phone_primary']);
                if ($norm) {
                    $phones[] = $norm;
                }
            }
            if (! empty($d['id_number'])) {
                $idNumbers[] = $d['id_number'];
            }
        }
        $empCodes = array_values(array_unique($empCodes));
        $emails = array_values(array_unique($emails));
        $phones = array_values(array_unique($phones));
        $idNumbers = array_values(array_unique($idNumbers));

        $map = ['existing_by_code' => [], 'emp_codes' => [], 'id_docs' => [], 'emp_emails' => [], 'emp_phones' => [], 'user_emails' => []];
        if ($empCodes !== [] || $emails !== [] || $phones !== [] || $idNumbers !== []) {
            $existing = Employee::query()
                ->where(function ($q) use ($empCodes, $emails, $phones, $idNumbers) {
                    if ($empCodes !== []) {
                        $q->whereIn('employee_code', $empCodes);
                    }
                    if ($emails !== []) {
                        $q->orWhereIn('email', $emails);
                    }
                    if ($phones !== []) {
                        $q->orWhereIn('phone_primary', $phones);
                    }
                    if ($idNumbers !== []) {
                        $q->orWhereIn('id_number', $idNumbers);
                    }
                })
                ->get();

            foreach ($existing as $emp) {
                $codeKey = strtolower((string) $emp->employee_code);
                $map['existing_by_code'][$codeKey] = $emp;
                $map['emp_codes'][$codeKey] = $emp->id;
                if (! empty($emp->id_number)) {
                    $map['id_docs'][strtolower(($emp->id_type ?? 'nic') . '|' . $emp->id_number)] = $emp->id;
                }
                if (! empty($emp->email)) {
                    $map['emp_emails'][strtolower((string) $emp->email)] = $emp->id;
                }
                if (! empty($emp->phone_primary)) {
                    $map['emp_phones'][$emp->phone_primary] = $emp->id;
                }
            }
        }

        if ($emails !== []) {
            foreach (User::withTrashed()->whereIn('email', $emails)->get(['email', 'employee_code']) as $u) {
                if (! empty($u->email)) {
                    $map['user_emails'][strtolower((string) $u->email)] = $u->employee_code;
                }
            }
        }

        return $map;
    }

    /**
     * Process single row using Vector's configuration and strict *_code / foreign key validation.
     */
    protected function processGenericRow(
        array $config,
        array $data,
        User $actor,
        array $csvEmployeeCodes = [],
        ?array $preloadedDeps = null,
        ?array $preloadedExisting = null,
        ?array $preloadedRoles = null,
        ?array $preloadedUnique = null
    ): ?array {
        $modelClass = $config['model'];
        $uniqueKeyField = $config['unique_key'];

        if (! isset($data[$uniqueKeyField]) || $data[$uniqueKeyField] === '') {
            if (isset($data['id']) && $data['id'] !== '') {
                $uniqueKeyField = 'id';
            }
        }

        if (! isset($data[$uniqueKeyField]) || $data[$uniqueKeyField] === '') {
            throw new \Exception("Missing unique identifier '{$uniqueKeyField}' in row data.");
        }

        // R2: Code-first foreign key resolution with numeric ID fallback
        $resolvedCodes = [];
        $deferredManagerCode = null;
        $resolvedRegion = null;
        $resolvedDesignation = null;

        if (isset($config['dependencies'])) {
            foreach ($config['dependencies'] as $foreignKey => $dep) {
                $codeCol = $dep['code_column'] ?? null;
                $aliasCol = $dep['alias_code'] ?? null;
                $codeVal = ($codeCol && ! empty($data[$codeCol])) ? trim((string) $data[$codeCol])
                    : (($aliasCol && ! empty($data[$aliasCol])) ? trim((string) $data[$aliasCol]) : null);

                if ($codeVal !== null) {
                    if ($modelClass === Employee::class && $foreignKey === 'reporting_manager_id') {
                        if (strcasecmp($codeVal, (string) $data['employee_code']) === 0) {
                            throw new \Exception('An employee cannot be their own reporting_manager_code.');
                        }
                        $parentModel = $preloadedDeps !== null
                            ? ($preloadedDeps[Employee::class]['by_code'][strtolower($codeVal)] ?? null)
                            : Employee::where('employee_code', $codeVal)->first();
                        if (! $parentModel) {
                            if (isset($csvEmployeeCodes[strtoupper($codeVal)])) {
                                $deferredManagerCode = $codeVal;
                                $data[$foreignKey] = null;
                                continue;
                            }
                            throw new \Exception("Missing dependency: reporting_manager_code '{$codeVal}' does not exist.");
                        }
                    } else {
                        $parentModel = $preloadedDeps !== null
                            ? ($preloadedDeps[$dep['model']]['by_code'][strtolower($codeVal)] ?? null)
                            : $dep['model']::where($dep['parent_code_attr'], $codeVal)->first();
                        if (! $parentModel) {
                            $errCol = $codeCol ?: $foreignKey;
                            throw new \Exception("Missing dependency: {$errCol} '{$codeVal}' does not exist.");
                        }
                    }

                    $data[$foreignKey] = $parentModel->id;
                    if ($codeCol && ! empty($dep['parent_code_attr'])) {
                        $resolvedCodes[$codeCol] = $parentModel->{$dep['parent_code_attr']};
                    }
                    if ($modelClass === OrgBranch::class && $foreignKey === 'region_id') {
                        $resolvedRegion = $parentModel;
                    }
                    if ($modelClass === Employee::class && $foreignKey === 'designation_id') {
                        $resolvedDesignation = $parentModel;
                    }
                } elseif (! empty($data[$foreignKey])) {
                    if (! is_numeric($data[$foreignKey]) || (int) $data[$foreignKey] <= 0) {
                        throw new \Exception("Invalid foreign key reference: {$foreignKey} with ID '{$data[$foreignKey]}' does not exist in database.");
                    }
                    $idVal = (int) $data[$foreignKey];
                    $parentModel = $preloadedDeps !== null
                        ? ($preloadedDeps[$dep['model']]['by_id'][$idVal] ?? null)
                        : $dep['model']::where('id', $idVal)->first();
                    if (! $parentModel) {
                        throw new \Exception("Invalid foreign key reference: {$foreignKey} with ID '{$idVal}' does not exist in database.");
                    }
                    $data[$foreignKey] = $idVal;
                    if ($codeCol && ! empty($dep['parent_code_attr'])) {
                        $resolvedCodes[$codeCol] = $parentModel->{$dep['parent_code_attr']};
                    }
                    if ($modelClass === OrgBranch::class && $foreignKey === 'region_id') {
                        $resolvedRegion = $parentModel;
                    }
                    if ($modelClass === Employee::class && $foreignKey === 'designation_id') {
                        $resolvedDesignation = $parentModel;
                    }
                } elseif (! empty($dep['required'])) {
                    $errCol = $codeCol ?: $foreignKey;
                    throw new \Exception("Missing required dependency: {$errCol} is required.");
                }
            }
        }

        // Auto-derive branch zone_id and province_id from resolved region when omitted
        if ($modelClass === OrgBranch::class && $resolvedRegion) {
            $resolvedRegion->loadMissing('zone.province');
            if (empty($data['zone_id'])) {
                $data['zone_id'] = $resolvedRegion->zonal_id ?? $resolvedRegion->zone?->id;
            }
            if (empty($data['province_id'])) {
                $data['province_id'] = $resolvedRegion->zone?->province_id ?? $resolvedRegion->zone?->province?->id;
            }
        }

        // R1 + R4 + D1: Shared core employee validation (mandatory fields, NIC, hierarchy, reporting_manager)
        if ($modelClass === Employee::class) {
            if (empty($data['start_date']) && ! empty($data['joined_at'])) {
                $data['start_date'] = substr((string) $data['joined_at'], 0, 10);
            }
            $data = \App\Support\CoreValidationRules::deriveFullNameAndInitials($data);

            $preloadedHierarchy = null;
            if ($preloadedDeps !== null) {
                $preloadedHierarchy = [
                    OrgDesignation::class => $preloadedDeps[OrgDesignation::class]['by_code'] ?? [],
                    OrgZone::class => $preloadedDeps[OrgZone::class]['by_code'] ?? [],
                    OrgRegion::class => $preloadedDeps[OrgRegion::class]['by_code'] ?? [],
                    OrgBranch::class => $preloadedDeps[OrgBranch::class]['by_code'] ?? [],
                ];
            }

            $existingEmployeeId = $preloadedExisting[strtolower((string) $data['employee_code'])]->id ?? null;

            $coreErrors = \App\Support\CoreValidationRules::validateEmployeeCore(
                array_merge($data, $resolvedCodes),
                $deferredManagerCode !== null,
                $preloadedHierarchy,
                $existingEmployeeId,
                $preloadedUnique
            );
            if (! empty($coreErrors)) {
                $firstMsg = reset($coreErrors);
                throw new \Exception($firstMsg);
            }
        }

        $allowedFields = $config['fillable'];
        if (! in_array($uniqueKeyField, $allowedFields, true)) {
            $allowedFields[] = $uniqueKeyField;
        }

        // Special handling for Users (matches Vector + GIAM Spatie web guard & grant authority)
        if ($modelClass === User::class) {
            $preloadedEmployee = null;
            if ($preloadedDeps !== null && isset($preloadedDeps[Employee::class])) {
                $empCode = $resolvedCodes['employee_code'] ?? ($data['employee_code'] ?? null);
                if (! empty($empCode)) {
                    $preloadedEmployee = $preloadedDeps[Employee::class]['by_code'][strtolower((string) $empCode)] ?? null;
                } elseif (! empty($data['employee_id'])) {
                    $preloadedEmployee = $preloadedDeps[Employee::class]['by_id'][(int) $data['employee_id']] ?? null;
                }
            }

            $allowedRoleNames = $preloadedRoles !== null
                ? array_keys($preloadedRoles)
                : Role::where('guard_name', 'web')->orderBy('name')->pluck('name')->all();

            $existingUserForCore = $preloadedExisting !== null
                ? ($preloadedExisting[strtolower((string) ($data[$uniqueKeyField] ?? ''))] ?? null)
                : null;

            $coreUserErrors = \App\Support\CoreValidationRules::validateUserCore(
                array_merge($data, $resolvedCodes),
                $preloadedEmployee,
                $existingUserForCore?->id,
                $allowedRoleNames
            );
            if (! empty($coreUserErrors)) {
                throw new \Exception(reset($coreUserErrors));
            }

            $roleName = $data['role'] ?? null;
            $canonicalRoleName = null;
            if ($roleName !== null && trim((string) $roleName) !== '') {
                $roleTrimmed = trim((string) $roleName);
                $targetRole = null;
                if ($preloadedRoles !== null) {
                    foreach ($preloadedRoles as $rName => $rModel) {
                        if (strcasecmp((string) $rName, $roleTrimmed) === 0) {
                            $targetRole = $rModel;
                            break;
                        }
                    }
                } else {
                    $targetRole = Role::whereRaw('LOWER(name) = ?', [strtolower($roleTrimmed)])
                        ->where('guard_name', 'web')
                        ->first();
                }
                if (! $targetRole) {
                    throw new \Exception("Role '{$roleName}' does not exist. Allowed roles: " . implode(', ', $allowedRoleNames) . '.');
                }
                $canonicalRoleName = $targetRole->name;
                $this->grantAuthorityService->validateRoleAssignment($actor, collect([$targetRole]));
            }

            $filteredData = array_intersect_key($data, array_flip($allowedFields));
            if (array_key_exists('email', $filteredData) && trim((string) $filteredData['email']) === '') {
                $filteredData['email'] = null;
            }
            $uValKey = strtolower((string) $filteredData[$uniqueKeyField]);
            $existingUser = $preloadedExisting !== null
                ? ($preloadedExisting[$uValKey] ?? null)
                : User::where($uniqueKeyField, $filteredData[$uniqueKeyField])->first();
            if ($existingUser) {
                // A row for an existing username edits that account: same rule as the user page
                $this->grantAuthorityService->authorizeUserChange(
                    $actor, $existingUser, 'USER_UPDATE', ($filteredData['user_type'] ?? null) === 'admin'
                );
            }
            if (! $existingUser) {
                $isTemp = empty($data['password']);
                if ($isTemp) {
                    // No credentials are generated for delivery during a bulk upload. The account gets a
                    // random password nobody knows, already expired so it can never be used to sign in,
                    // and waits as PENDING until an admin explicitly sends credentials (inactive or
                    // disabled accounts are never sent any).
                    $filteredData['password'] = Hash::make(\Illuminate\Support\Str::random(64));
                    $filteredData['must_change_password'] = true;
                    $filteredData['temp_password_expires_at'] = now()->subMinute();
                    $filteredData['credentials_status'] = 'PENDING';
                    $filteredData['credentials_import_job_id'] = $this->currentImportJobId;
                } else {
                    // A password given in the file must meet the same policy as the user page
                    app(\App\Services\Auth\PasswordSecurityService::class)->enforcePasswordPolicy((string) $data['password']);
                    $filteredData['password'] = Hash::make((string) $data['password']);
                    $filteredData['must_change_password'] = ! empty($data['must_change_password']);
                    $filteredData['temp_password_expires_at'] = $filteredData['must_change_password'] ? now()->addHours((int) config('auth.temp_password_expiry_hours', 72)) : null;
                }
            }

            foreach ($resolvedCodes as $codeCol => $codeVal) {
                $filteredData[$codeCol] = $codeVal;
            }

            try {
                if ($preloadedExisting !== null) {
                    if ($existingUser) {
                        $existingUser->update($filteredData);
                        $user = $existingUser;
                    } else {
                        $user = User::create($filteredData);
                    }
                } else {
                    $user = User::updateOrCreate(
                        [$uniqueKeyField => $filteredData[$uniqueKeyField]],
                        $filteredData
                    );
                }
            } catch (QueryException $e) {
                $this->rethrowQueryException($e);
            }

            if ($canonicalRoleName !== null) {
                $user->syncRoles([$canonicalRoleName]);
            }

            return null;
        }

        $filteredData = array_intersect_key($data, array_flip($allowedFields));
        if ($modelClass === OrgDesignation::class && array_key_exists('order_weight', $filteredData) && $filteredData['order_weight'] === null) {
            unset($filteredData['order_weight']);
        }
        foreach ($resolvedCodes as $codeCol => $codeVal) {
            $filteredData[$codeCol] = $codeVal;
        }

        try {
            if ($preloadedExisting !== null) {
                $uValKey = strtolower((string) $filteredData[$uniqueKeyField]);
                $existingModel = $preloadedExisting[$uValKey] ?? null;
                if ($existingModel) {
                    $existingModel->update($filteredData);
                    $model = $existingModel;
                } else {
                    $model = $modelClass::create($filteredData);
                }
            } else {
                $model = $modelClass::updateOrCreate(
                    [$uniqueKeyField => $filteredData[$uniqueKeyField]],
                    $filteredData
                );
            }
        } catch (QueryException $e) {
            $this->rethrowQueryException($e);
        }

        if ($modelClass === Employee::class && $deferredManagerCode !== null) {
            return ['employee_id' => $model->id, 'manager_code' => $deferredManagerCode];
        }

        return null;
    }

    protected function rethrowQueryException(QueryException $e): never
    {
        if ($e->getCode() === '23000') {
            $driverCode = $e->errorInfo[1] ?? null;
            if ($driverCode === 1062) {
                throw new \Exception('Duplicate unique field value: '.$e->getMessage());
            }
            if ($driverCode === 1048) {
                throw new \Exception('Missing required field: '.$e->getMessage());
            }
            throw new \Exception('Database foreign key integrity constraint violation. Please check that referenced parent IDs exist.');
        }

        throw $e;
    }

    protected function inferErrorField(string $message, array $config): string
    {
        if (isset($config['dependencies'])) {
            foreach ($config['dependencies'] as $fk => $dep) {
                if (! empty($dep['code_column']) && str_contains($message, $dep['code_column'])) {
                    return $dep['code_column'];
                }
                if (str_contains($message, $fk)) {
                    return $fk;
                }
            }
        }
        if (str_contains($message, $config['unique_key'])) {
            return $config['unique_key'];
        }
        foreach (['id_number', 'date_of_birth', 'department_code', 'reporting_manager_code', 'employee_type', 'id_type', 'start_date', 'province_code', 'zonal_code', 'region_code', 'designation_code', 'employee_code', 'user_type', 'username', 'name'] as $f) {
            if (str_contains($message, $f)) {
                return $f;
            }
        }
        if (str_contains(strtolower($message), 'email')) {
            return 'email';
        }
        if (str_contains(strtolower($message), 'role')) {
            return 'role';
        }

        return 'row';
    }

    protected function formatResult(int $successful, int $failed, array $errors): array
    {
        return [
            'status' => 'success',
            'summary' => [
                'total' => $successful + $failed,
                'successful' => $successful,
                'failed' => $failed,
                'total_errors' => count($errors),
            ],
            'errors' => array_slice($errors, 0, 500),
            'all_errors' => $errors,
        ];
    }

    /**
     * Generate a sanitized, downloadable error-report CSV in private storage preserving original CSV columns.
     */
    protected function generateErrorReportCsv(string $jobUuid, string $entity, array $parsedRowsByNumber, array $errors): ?string
    {
        if (empty($errors)) {
            return null;
        }

        $dir = storage_path('app/private/import_errors');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir . '/' . $jobUuid . '.csv';
        $handle = fopen($path, 'w');
        if ($handle === false) {
            return null;
        }

        fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

        $sensitiveKeys = ['password', 'password_confirmation', 'token', 'secret', 'api_key', 'client_secret'];
        $firstRow = reset($parsedRowsByNumber);
        $originalHeaders = is_array($firstRow) ? array_keys($firstRow) : [];
        $safeOriginalHeaders = array_values(array_filter(
            $originalHeaders,
            fn ($k) => ! in_array(strtolower((string) $k), $sensitiveKeys, true)
        ));

        $reportHeaders = array_merge([
            'original_row_number',
            'record_identifier',
            'field_name',
            'error_code',
            'error_reason',
            'expected_value',
            'provided_value',
            'resolution_guidance',
        ], $safeOriginalHeaders);

        fputcsv($handle, $reportHeaders);

        foreach ($errors as $err) {
            $rowNum = (int) ($err['row'] ?? 0);
            $rawRow = $parsedRowsByNumber[$rowNum] ?? [];

            $identifier = $rawRow['employee_code']
                ?? $rawRow['username']
                ?? $rawRow['code']
                ?? $rawRow['email']
                ?? '';

            $field = (string) ($err['field'] ?? 'row');
            $reason = (string) ($err['reason'] ?? $err['error'] ?? 'Validation failed');
            $expected = (string) ($err['expected'] ?? '');

            $errorCode = match (true) {
                str_contains(strtolower($reason), 'foreign key') || str_contains(strtolower($reason), 'does not exist') => 'INVALID_FOREIGN_KEY',
                str_contains(strtolower($reason), 'duplicate') => 'DUPLICATE_RECORD',
                str_contains(strtolower($reason), 'privilege') => 'PRIVILEGE_ESCALATION',
                str_contains(strtolower($reason), 'missing') || str_contains(strtolower($reason), 'required') => 'MISSING_REQUIRED_FIELD',
                default => 'VALIDATION_ERROR',
            };

            $provided = $rawRow[$field] ?? '';
            if (in_array(strtolower($field), array_merge($sensitiveKeys, ['id_number']), true) && $provided !== '') {
                $provided = '[REDACTED]';
            }

            $guidance = match ($errorCode) {
                'INVALID_FOREIGN_KEY' => 'Provide an existing parent database ID in the foreign key column.',
                'DUPLICATE_RECORD' => 'Remove duplicate row or ensure unique columns do not collide with another record.',
                'MISSING_REQUIRED_FIELD' => 'Populate the mandatory field with a valid value and re-upload.',
                'PRIVILEGE_ESCALATION' => 'Assign a role within your grant authority.',
                default => 'Correct the invalid field and re-upload the row.',
            };

            $baseCells = [
                $rowNum,
                $identifier,
                $field,
                $errorCode,
                $reason,
                $expected,
                $provided,
                $guidance,
            ];

            $origCells = [];
            foreach ($safeOriginalHeaders as $col) {
                $val = $rawRow[$col] ?? '';
                if (strtolower($col) === 'id_number' && $val !== '') {
                    $val = '[REDACTED]';
                }
                $origCells[] = $val;
            }

            $sanitizedRow = \App\Services\Report\CsvReportGenerator::sanitizeCsvRow(array_merge($baseCells, $origCells));
            fputcsv($handle, $sanitizedRow);
        }

        fclose($handle);

        return $path;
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

    protected function validateFile(UploadedFile|string $file): void
    {
        if ($file instanceof UploadedFile) {
            if (! $file->isValid()) {
                throw new HttpException(422, 'Uploaded file is corrupted or failed to upload.');
            }
        } elseif (! file_exists($file) || ! is_readable($file)) {
            throw new HttpException(422, 'Queued import source file could not be read.');
        }
    }
}
