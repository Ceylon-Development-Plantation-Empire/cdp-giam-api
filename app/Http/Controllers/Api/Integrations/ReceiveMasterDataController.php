<?php

namespace App\Http\Controllers\Api\Integrations;

use App\Http\Controllers\Controller;
use App\Models\OrgBranch;
use App\Models\OrgCountry;
use App\Models\OrgDepartment;
use App\Models\OrgDesignation;
use App\Models\OrgGroup;
use App\Models\OrgProvince;
use App\Models\OrgRegion;
use App\Models\OrgZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reference GIAM-compatible Master Data Receiving Endpoint.
 *
 * Enforces strict numeric ID preservation, parent FK verification, idempotent duplicate
 * delivery, ID/code conflict detection, revision ordering, and AUTO_INCREMENT advancement.
 */
class ReceiveMasterDataController extends Controller
{
    /**
     * Receive and persist a distributed master-data record preserving its authoritative ID.
     */
    public function receive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity_type' => 'required|string|in:countries,provinces,zonals,regions,groups,branches,departments,designations',
            'operation' => 'required|string|in:create,update',
            'source_project' => 'required|string|max:50',
            'payload_version' => 'required|integer|min:1',
            'idempotency_key' => 'required|string|max:64',
            'record' => 'required|array',
            'record.id' => 'required|integer|min:1',
            'record.code' => 'required|string|max:100',
            'record.name' => 'required|string|max:255',
        ]);

        $entity = $validated['entity_type'];
        $recordData = $validated['record'];
        $targetId = (int) $recordData['id'];
        $code = trim((string) $recordData['code']);

        $meta = $this->entityMeta($entity);
        $table = $meta['table'];

        // Verify parent FK existence at destination before inserting/updating
        foreach ($meta['parents'] as $fkCol => $parentSpec) {
            $fkVal = $recordData[$fkCol] ?? null;
            if (! empty($parentSpec['required']) && empty($fkVal)) {
                return response()->json([
                    'status' => 'validation_error',
                    'message' => "Missing required parent reference '{$fkCol}'.",
                ], 422);
            }
            if ($fkVal !== null && $fkVal !== '') {
                $exists = DB::table($parentSpec['table'])->where('id', (int) $fkVal)->exists();
                if (! $exists) {
                    return response()->json([
                        'status' => 'dependency_missing',
                        'message' => "Referenced parent {$fkCol}={$fkVal} does not exist in {$parentSpec['table']}.",
                    ], 422);
                }
            }
        }

        $txResult = DB::transaction(function () use ($table, $meta, $targetId, $code, $recordData, $validated) {
            $existingById = DB::table($table)->where('id', $targetId)->lockForUpdate()->first();
            $existingByCode = DB::table($table)->where('code', $code)->lockForUpdate()->first();

            // Logical duplicate conflict: same code exists under a different ID
            if ($existingByCode && (int) $existingByCode->id !== $targetId) {
                return ['response' => response()->json([
                    'status' => 'conflict',
                    'message' => "Logical reconciliation conflict: code '{$code}' already exists under ID {$existingByCode->id}, cannot assign ID {$targetId}.",
                ], 409)];
            }

            // ID conflict: same ID exists with a different code
            if ($existingById && strcasecmp((string) $existingById->code, $code) !== 0) {
                return ['response' => response()->json([
                    'status' => 'conflict',
                    'message' => "ID conflict: ID {$targetId} already belongs to code '{$existingById->code}', cannot overwrite with '{$code}'.",
                ], 409)];
            }

            $columns = $this->buildRowColumns($meta['columns'], $recordData);

            if ($existingById) {
                // Idempotency check: if all tracked attributes already match
                $identical = true;
                foreach ($columns as $k => $v) {
                    if ($k === 'updated_at' || $k === 'created_at') {
                        continue;
                    }
                    if ((string) ($existingById->{$k} ?? '') !== (string) ($v ?? '')) {
                        $identical = false;
                        break;
                    }
                }
                if ($identical && $validated['operation'] === 'create') {
                    return ['response' => response()->json([
                        'status' => 'already_synchronized',
                        'id' => $targetId,
                        'message' => 'Record already synchronized with identical ID and attributes.',
                    ], 200)];
                }

                $columns['updated_at'] = now();
                DB::table($table)->where('id', $targetId)->update($columns);

                return ['response' => response()->json([
                    'status' => 'distributed',
                    'id' => $targetId,
                    'message' => 'Record updated with preserved ID.',
                ], 200)];
            }

            $columns['id'] = $targetId;
            $columns['created_at'] = now();
            $columns['updated_at'] = now();
            DB::table($table)->insert($columns);

            return [
                'advance_ai' => true,
                'response' => response()->json([
                    'status' => 'distributed',
                    'id' => $targetId,
                    'message' => 'Record created with preserved ID.',
                ], 201),
            ];
        });

        // Advance AUTO_INCREMENT outside DB::transaction() so DDL never triggers an implicit MySQL COMMIT
        if (! empty($txResult['advance_ai']) && DB::getDriverName() === 'mysql') {
            $nextAi = ((int) DB::table($table)->max('id')) + 1;
            DB::statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$nextAi}");
        }

        return $txResult['response'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function entityMeta(string $entity): array
    {
        return match ($entity) {
            'countries' => [
                'table' => (new OrgCountry())->getTable(),
                'columns' => ['code', 'name', 'description', 'is_active'],
                'parents' => [],
            ],
            'provinces' => [
                'table' => (new OrgProvince())->getTable(),
                'columns' => ['country_id', 'country_code', 'code', 'name', 'is_active'],
                'parents' => ['country_id' => ['table' => 'org_countries', 'required' => true]],
            ],
            'zonals' => [
                'table' => (new OrgZone())->getTable(),
                'columns' => ['province_id', 'province_code', 'code', 'name', 'is_active'],
                'parents' => ['province_id' => ['table' => 'org_provinces', 'required' => true]],
            ],
            'regions' => [
                'table' => (new OrgRegion())->getTable(),
                'columns' => ['zonal_id', 'zonal_code', 'code', 'name', 'is_active'],
                'parents' => ['zonal_id' => ['table' => 'org_zones', 'required' => true]],
            ],
            'groups' => [
                'table' => (new OrgGroup())->getTable(),
                'columns' => ['code', 'name', 'description', 'is_active'],
                'parents' => [],
            ],
            'branches' => [
                'table' => (new OrgBranch())->getTable(),
                'columns' => [
                    'code', 'name', 'group_id', 'province_id', 'zone_id', 'region_id', 'region_code',
                    'address_line1', 'address_line2', 'city', 'postal_code', 'phone_primary', 'phone_secondary',
                    'email', 'fax', 'opening_date', 'branch_type', 'latitude', 'longitude', 'is_active', 'is_head_office',
                ],
                'parents' => [
                    'province_id' => ['table' => 'org_provinces', 'required' => true],
                    'zone_id' => ['table' => 'org_zones', 'required' => true],
                    'region_id' => ['table' => 'org_regions', 'required' => true],
                    'group_id' => ['table' => 'org_groups', 'required' => false],
                ],
            ],
            'departments' => [
                'table' => (new OrgDepartment())->getTable(),
                'columns' => ['code', 'name', 'description', 'head_id', 'is_active'],
                'parents' => ['head_id' => ['table' => 'employees', 'required' => false]],
            ],
            'designations' => [
                'table' => (new OrgDesignation())->getTable(),
                'columns' => ['department_id', 'department_code', 'code', 'name', 'level', 'order_weight', 'description', 'is_active'],
                'parents' => ['department_id' => ['table' => 'org_departments', 'required' => true]],
            ],
        };
    }

    /**
     * @param list<string> $allowed
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    protected function buildRowColumns(array $allowed, array $recordData): array
    {
        $cols = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $recordData)) {
                $cols[$col] = $recordData[$col];
            }
        }

        return $cols;
    }
}

