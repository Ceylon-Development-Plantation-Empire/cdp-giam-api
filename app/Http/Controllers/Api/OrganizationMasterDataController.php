<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\OrgBranch;
use App\Models\OrgCountry;
use App\Models\OrgDepartment;
use App\Models\OrgDesignation;
use App\Models\OrgGroup;
use App\Models\OrgProvince;
use App\Models\OrgRegion;
use App\Models\OrgZone;
use App\Services\Audit\AuditLoggerService;
use App\Services\MasterData\MasterDataDistributionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrganizationMasterDataController extends Controller
{
    public function __construct(
        protected MasterDataDistributionService $distributionService,
        protected AuditLoggerService $auditLogger
    ) {}

    /**
     * Config map for the 8 organizational master-data entities.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function entityConfigs(): array
    {
        return [
            'countries' => [
                'model' => OrgCountry::class,
                'table' => 'org_countries',
                'with' => [],
                'filters' => [],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_countries,code',
                    'description' => 'nullable|string|max:1000',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_countries,code,{id}',
                    'description' => 'nullable|string|max:1000',
                    'is_active' => 'boolean',
                ],
                'deleteChecks' => [
                    [OrgProvince::class, 'country_id', 'country_code', 'Cannot delete country because provinces are linked to it.'],
                ],
                'deleteMessage' => 'Country deleted successfully.',
            ],
            'provinces' => [
                'model' => OrgProvince::class,
                'table' => 'org_provinces',
                'with' => ['country'],
                'filters' => [],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'country_id' => 'required_without:country_code|nullable|integer|exists:org_countries,id',
                    'country_code' => 'required_without:country_id|nullable|string|max:50|exists:org_countries,code',
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_provinces,code',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'country_id' => 'nullable|integer|exists:org_countries,id',
                    'country_code' => 'nullable|string|max:50|exists:org_countries,code',
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_provinces,code,{id}',
                    'is_active' => 'boolean',
                ],
                'parentSync' => ['id' => 'country_id', 'code' => 'country_code', 'model' => OrgCountry::class],
                'deleteChecks' => [
                    [OrgZone::class, 'province_id', 'province_code', 'Cannot delete province because zones/districts are linked to it.'],
                ],
                'deleteMessage' => 'Province deleted successfully.',
            ],
            'zonals' => [
                'model' => OrgZone::class,
                'table' => 'org_zones',
                'with' => ['province'],
                'filters' => ['province_code'],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'province_code' => 'required_without:province_id|string|exists:org_provinces,code',
                    'province_id' => 'required_without:province_code|nullable|integer|exists:org_provinces,id',
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_zones,code',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'province_code' => 'sometimes|required|string|exists:org_provinces,code',
                    'province_id' => 'nullable|integer|exists:org_provinces,id',
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_zones,code,{id}',
                    'is_active' => 'boolean',
                ],
                'parentSync' => ['id' => 'province_id', 'code' => 'province_code', 'model' => OrgProvince::class],
                'deleteChecks' => [
                    [OrgRegion::class, 'zonal_id', 'zonal_code', 'Cannot delete zone because regions are linked to it.'],
                ],
                'deleteMessage' => 'Zone deleted successfully.',
            ],
            'regions' => [
                'model' => OrgRegion::class,
                'table' => 'org_regions',
                'with' => ['zone'],
                'filters' => ['zonal_code'],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'zonal_code' => 'required_without:zonal_id|string|exists:org_zones,code',
                    'zonal_id' => 'required_without:zonal_code|nullable|integer|exists:org_zones,id',
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_regions,code',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'zonal_code' => 'sometimes|required|string|exists:org_zones,code',
                    'zonal_id' => 'nullable|integer|exists:org_zones,id',
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_regions,code,{id}',
                    'is_active' => 'boolean',
                ],
                'parentSync' => ['id' => 'zonal_id', 'code' => 'zonal_code', 'model' => OrgZone::class],
                'deleteChecks' => [
                    [OrgBranch::class, 'region_id', 'region_code', 'Cannot delete region because branches are linked to it.'],
                ],
                'deleteMessage' => 'Region deleted successfully.',
            ],
            'groups' => [
                'model' => OrgGroup::class,
                'table' => 'org_groups',
                'with' => [],
                'filters' => [],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'name' => 'required|string|max:150',
                    'code' => 'required|string|max:50|unique:org_groups,code',
                    'description' => 'nullable|string',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'name' => 'sometimes|required|string|max:150',
                    'code' => 'sometimes|required|string|max:50|unique:org_groups,code,{id}',
                    'description' => 'nullable|string',
                    'is_active' => 'boolean',
                ],
                'deleteChecks' => [
                    [OrgBranch::class, 'group_id', null, 'Cannot delete group because branches are assigned to it.'],
                ],
                'deleteMessage' => 'Group deleted successfully.',
            ],
            'branches' => [
                'model' => OrgBranch::class,
                'table' => 'org_branches',
                'with' => ['region', 'group'],
                'filters' => ['region_code'],
                'search' => ['name', 'code', 'city'],
                'storeRules' => [
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_branches,code',
                    'region_code' => 'required_without:region_id|string|exists:org_regions,code',
                    'region_id' => 'required_without:region_code|nullable|integer|exists:org_regions,id',
                    'zone_id' => 'nullable|integer|exists:org_zones,id',
                    'province_id' => 'nullable|integer|exists:org_provinces,id',
                    'group_id' => 'nullable|integer|exists:org_groups,id',
                    'city' => 'nullable|string|max:100',
                    'address_line1' => 'nullable|string|max:255',
                    'postal_code' => 'nullable|string|max:20',
                    'phone_primary' => 'nullable|string|max:50',
                    'email' => 'nullable|email|max:150',
                    'is_active' => 'boolean',
                    'is_head_office' => 'boolean',
                ],
                'updateRules' => [
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_branches,code,{id}',
                    'region_code' => 'sometimes|required|string|exists:org_regions,code',
                    'region_id' => 'nullable|integer|exists:org_regions,id',
                    'zone_id' => 'nullable|integer|exists:org_zones,id',
                    'province_id' => 'nullable|integer|exists:org_provinces,id',
                    'group_id' => 'nullable|integer|exists:org_groups,id',
                    'city' => 'nullable|string|max:100',
                    'address_line1' => 'nullable|string|max:255',
                    'postal_code' => 'nullable|string|max:20',
                    'phone_primary' => 'nullable|string|max:50',
                    'email' => 'nullable|email|max:150',
                    'is_active' => 'boolean',
                    'is_head_office' => 'boolean',
                ],
                'branchParentSync' => true,
                'deleteChecks' => [
                    [Employee::class, 'branch_id', 'branch_code', 'Cannot delete branch because employees are assigned to it.'],
                ],
                'deleteMessage' => 'Branch deleted successfully.',
            ],
            'departments' => [
                'model' => OrgDepartment::class,
                'table' => 'org_departments',
                'with' => ['head'],
                'filters' => [],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_departments,code',
                    'description' => 'nullable|string',
                    'head_id' => 'nullable|integer|exists:employees,id',
                    'head_code' => 'nullable|string|max:50|exists:employees,employee_code',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_departments,code,{id}',
                    'description' => 'nullable|string',
                    'head_id' => 'nullable|integer|exists:employees,id',
                    'head_code' => 'nullable|string|max:50|exists:employees,employee_code',
                    'is_active' => 'boolean',
                ],
                'deleteChecks' => [
                    [OrgDesignation::class, 'department_id', 'department_code', 'Cannot delete department because designations are linked to it.'],
                    [Employee::class, 'department_id', 'department_code', 'Cannot delete department because employees are assigned to it.'],
                ],
                'deleteMessage' => 'Department deleted successfully.',
            ],
            'designations' => [
                'model' => OrgDesignation::class,
                'table' => 'org_designations',
                'with' => ['department'],
                'filters' => ['department_code'],
                'search' => ['name', 'code'],
                'storeRules' => [
                    'name' => 'required|string|max:100',
                    'code' => 'required|string|max:50|unique:org_designations,code',
                    'department_code' => 'required_without:department_id|string|exists:org_departments,code',
                    'department_id' => 'required_without:department_code|nullable|integer|exists:org_departments,id',
                    'level' => 'nullable|string|max:50',
                    'order_weight' => 'integer',
                    'is_top_level' => 'boolean',
                    'description' => 'nullable|string',
                    'is_active' => 'boolean',
                ],
                'updateRules' => [
                    'name' => 'sometimes|required|string|max:100',
                    'code' => 'sometimes|required|string|max:50|unique:org_designations,code,{id}',
                    'department_code' => 'sometimes|required|string|exists:org_departments,code',
                    'department_id' => 'nullable|integer|exists:org_departments,id',
                    'level' => 'nullable|string|max:50',
                    'order_weight' => 'integer',
                    'is_top_level' => 'boolean',
                    'description' => 'nullable|string',
                    'is_active' => 'boolean',
                ],
                'parentSync' => ['id' => 'department_id', 'code' => 'department_code', 'model' => OrgDepartment::class],
                'deleteChecks' => [
                    [Employee::class, 'designation_id', 'designation_code', 'Cannot delete designation because employees are assigned to it.'],
                ],
                'deleteMessage' => 'Designation deleted successfully.',
            ],
        ];
    }

    /**
     * Execute a master-data write + optional distribution inside a single DB transaction.
     *
     * @param callable(): array{model: Model, before: ?array<string, mixed>} $writer
     */
    protected function saveAndDistribute(Request $request, string $entityType, string $operation, callable $writer): array
    {
        $distInput = $request->input('distribution', []);
        $mode = is_array($distInput) ? (string) ($distInput['mode'] ?? 'none') : 'none';
        $projectIds = is_array($distInput) && is_array($distInput['project_ids'] ?? null)
            ? array_map('intval', $distInput['project_ids'])
            : [];

        return DB::transaction(function () use ($request, $entityType, $operation, $writer, $mode, $projectIds) {
            ['model' => $model, 'before' => $before] = $writer();

            $this->auditLogger->log(
                action: strtoupper($entityType . '_' . ($operation === 'create' ? 'CREATED' : 'UPDATED')),
                entityType: get_class($model),
                entityId: (string) $model->id,
                beforeData: $before,
                afterData: $model->toArray(),
                status: 'SUCCESS',
                actorUserId: $request->user()?->id
            );

            $distribution = $this->distributionService->initiateDistribution(
                entityType: $entityType,
                record: $model,
                operation: $operation,
                actor: $request->user(),
                mode: $mode,
                projectIds: $projectIds
            );

            return array_merge($model->toArray(), ['distribution' => $distribution]);
        });
    }

    protected function deleteRecord(Request $request, string $entityType, Model $model, string $message): JsonResponse
    {
        DB::transaction(function () use ($request, $entityType, $model) {
            $before = $model->toArray();
            $model->delete();
            $this->auditLogger->log(
                action: strtoupper($entityType . '_DELETED'),
                entityType: get_class($model),
                entityId: (string) $before['id'],
                beforeData: $before,
                afterData: null,
                status: 'SUCCESS',
                actorUserId: $request->user()?->id
            );
        });

        return response()->json(['message' => $message]);
    }

    protected function syncParentIdentifiers(array $validated, array $cfg): array
    {
        if (! empty($cfg['parentSync'])) {
            $idCol = $cfg['parentSync']['id'];
            $codeCol = $cfg['parentSync']['code'];
            $parentModel = $cfg['parentSync']['model'];

            if (! empty($validated[$idCol]) && empty($validated[$codeCol])) {
                $validated[$codeCol] = $parentModel::find($validated[$idCol])?->code;
            } elseif (! empty($validated[$codeCol]) && empty($validated[$idCol])) {
                $validated[$idCol] = $parentModel::where('code', $validated[$codeCol])->value('id');
            }
        }

        if (! empty($cfg['branchParentSync']) && (! empty($validated['region_id']) || ! empty($validated['region_code']))) {
            $reg = ! empty($validated['region_id'])
                ? OrgRegion::with('zone.province')->find($validated['region_id'])
                : OrgRegion::with('zone.province')->where('code', $validated['region_code'])->first();
            if ($reg) {
                $validated['region_id'] = $reg->id;
                $validated['region_code'] = $reg->code;
                $validated['zone_id'] = $validated['zone_id'] ?? $reg->zonal_id ?? $reg->zone?->id;
                $validated['province_id'] = $validated['province_id'] ?? $reg->zone?->province_id ?? $reg->zone?->province?->id;
            }
        }

        return $validated;
    }

    protected function listEntity(Request $request, string $entityType): JsonResponse
    {
        $cfg = $this->entityConfigs()[$entityType];
        /** @var class-string<Model> $modelClass */
        $modelClass = $cfg['model'];
        $query = empty($cfg['with']) ? $modelClass::query() : $modelClass::with($cfg['with']);

        foreach ($cfg['filters'] as $filter) {
            if ($request->has($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        if ($request->has('search')) {
            $s = $request->input('search');
            $searchCols = $cfg['search'];
            $query->where(function ($q) use ($searchCols, $s) {
                foreach ($searchCols as $idx => $col) {
                    $idx === 0 ? $q->where($col, 'like', "%{$s}%") : $q->orWhere($col, 'like', "%{$s}%");
                }
            });
        }

        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    protected function storeEntity(Request $request, string $entityType): JsonResponse
    {
        $cfg = $this->entityConfigs()[$entityType];
        /** @var class-string<Model> $modelClass */
        $modelClass = $cfg['model'];
        $validated = $this->syncParentIdentifiers($request->validate($cfg['storeRules']), $cfg);

        $payload = $this->saveAndDistribute($request, $entityType, 'create', fn () => [
            'model' => $modelClass::create($validated),
            'before' => null,
        ]);

        return response()->json($payload, 201);
    }

    protected function updateEntity(Request $request, string $entityType, mixed $id): JsonResponse
    {
        $cfg = $this->entityConfigs()[$entityType];
        /** @var class-string<Model> $modelClass */
        $modelClass = $cfg['model'];
        $record = $modelClass::findOrFail($id);

        $rules = array_map(
            fn ($rule) => is_string($rule) ? str_replace('{id}', (string) $id, $rule) : $rule,
            $cfg['updateRules']
        );
        $validated = $this->syncParentIdentifiers($request->validate($rules), $cfg);

        $payload = $this->saveAndDistribute($request, $entityType, 'update', function () use ($record, $validated) {
            $before = $record->toArray();
            $record->update($validated);
            return ['model' => $record->fresh(), 'before' => $before];
        });

        return response()->json($payload);
    }

    protected function deleteEntity(Request $request, string $entityType, mixed $id): JsonResponse
    {
        $cfg = $this->entityConfigs()[$entityType];
        /** @var class-string<Model> $modelClass */
        $modelClass = $cfg['model'];
        $record = $modelClass::findOrFail($id);

        foreach ($cfg['deleteChecks'] as [$depModel, $idCol, $codeCol, $errorMessage]) {
            $exists = $depModel::where($idCol, $id)
                ->when($codeCol !== null, fn ($q) => $q->orWhere($codeCol, $record->code))
                ->exists();
            if ($exists) {
                return response()->json(['message' => $errorMessage], 422);
            }
        }

        return $this->deleteRecord($request, $entityType, $record, $cfg['deleteMessage']);
    }

    // Countries
    public function countries(Request $request): JsonResponse { return $this->listEntity($request, 'countries'); }
    public function storeCountry(Request $request): JsonResponse { return $this->storeEntity($request, 'countries'); }
    public function updateCountry(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'countries', $id); }
    public function deleteCountry(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'countries', $id); }

    // Provinces
    public function provinces(Request $request): JsonResponse { return $this->listEntity($request, 'provinces'); }
    public function storeProvince(Request $request): JsonResponse { return $this->storeEntity($request, 'provinces'); }
    public function updateProvince(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'provinces', $id); }
    public function deleteProvince(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'provinces', $id); }

    // Zones
    public function zones(Request $request): JsonResponse { return $this->listEntity($request, 'zonals'); }
    public function storeZone(Request $request): JsonResponse { return $this->storeEntity($request, 'zonals'); }
    public function updateZone(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'zonals', $id); }
    public function deleteZone(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'zonals', $id); }

    // Regions
    public function regions(Request $request): JsonResponse { return $this->listEntity($request, 'regions'); }
    public function storeRegion(Request $request): JsonResponse { return $this->storeEntity($request, 'regions'); }
    public function updateRegion(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'regions', $id); }
    public function deleteRegion(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'regions', $id); }

    // Groups
    public function groups(Request $request): JsonResponse { return $this->listEntity($request, 'groups'); }
    public function storeGroup(Request $request): JsonResponse { return $this->storeEntity($request, 'groups'); }
    public function updateGroup(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'groups', $id); }
    public function deleteGroup(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'groups', $id); }

    // Branches
    public function branches(Request $request): JsonResponse { return $this->listEntity($request, 'branches'); }
    public function storeBranch(Request $request): JsonResponse { return $this->storeEntity($request, 'branches'); }
    public function updateBranch(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'branches', $id); }
    public function deleteBranch(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'branches', $id); }

    // Departments
    public function departments(Request $request): JsonResponse { return $this->listEntity($request, 'departments'); }
    public function storeDepartment(Request $request): JsonResponse { return $this->storeEntity($request, 'departments'); }
    public function updateDepartment(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'departments', $id); }
    public function deleteDepartment(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'departments', $id); }

    // Designations
    public function designations(Request $request): JsonResponse { return $this->listEntity($request, 'designations'); }
    public function storeDesignation(Request $request): JsonResponse { return $this->storeEntity($request, 'designations'); }
    public function updateDesignation(Request $request, $id): JsonResponse { return $this->updateEntity($request, 'designations', $id); }
    public function deleteDesignation(Request $request, $id): JsonResponse { return $this->deleteEntity($request, 'designations', $id); }

    // Employee Hierarchy & Reporting Line Actions
    public function hierarchy(): JsonResponse
    {
        $employees = Employee::select([
            'id', 'employee_code', 'full_name', 'email',
            'department_code', 'designation_code', 'reporting_manager_code', 'reporting_manager_id',
        ])
        ->where('is_active', true)
        ->get();

        return response()->json([
            'total' => $employees->count(),
            'tree' => $employees,
        ]);
    }

    public function updateReportingManager(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'reporting_manager_id' => 'nullable|integer|exists:employees,id',
            'reporting_manager_code' => 'nullable|string|exists:employees,employee_code',
        ]);

        $employee = ctype_digit((string) $id)
            ? Employee::where('id', (int) $id)->firstOrFail()
            : Employee::where('employee_code', (string) $id)->firstOrFail();

        $before = $employee->toArray();

        $mgrId = $validated['reporting_manager_id'] ?? null;
        $mgrCode = $validated['reporting_manager_code'] ?? null;

        if ($mgrId == $employee->id || ($mgrCode && $mgrCode == $employee->employee_code)) {
            return response()->json(['message' => 'An employee cannot be their own reporting manager.'], 422);
        }

        if ($mgrId) {
            $manager = Employee::find($mgrId);
            $employee->reporting_manager_id = $manager?->id;
            $employee->reporting_manager_code = $manager?->employee_code;
        } elseif ($mgrCode) {
            $manager = Employee::where('employee_code', $mgrCode)->first();
            $employee->reporting_manager_id = $manager?->id;
            $employee->reporting_manager_code = $manager?->employee_code;
        } else {
            $employee->reporting_manager_id = null;
            $employee->reporting_manager_code = null;
        }

        $employee->save();

        $this->auditLogger->log(
            action: 'EMPLOYEE_REPORTING_MANAGER_UPDATED',
            entityType: 'Employee',
            entityId: (string) $employee->id,
            beforeData: $before,
            afterData: $employee->fresh()->toArray(),
            status: 'SUCCESS',
            actorUserId: $request->user()?->id
        );

        return response()->json([
            'message' => 'Reporting line updated successfully.',
            'employee' => $employee,
        ]);
    }
}
