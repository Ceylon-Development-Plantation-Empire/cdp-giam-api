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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganizationMasterDataController extends Controller
{
    // -------------------------------------------------------------
    // Countries
    // -------------------------------------------------------------
    public function countries(Request $request): JsonResponse
    {
        $query = OrgCountry::query();
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeCountry(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_countries,code',
            'is_active' => 'boolean',
        ]);
        $country = OrgCountry::create($validated);
        return response()->json($country, 201);
    }

    public function updateCountry(Request $request, $id): JsonResponse
    {
        $country = OrgCountry::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_countries,code,' . $id,
            'is_active' => 'boolean',
        ]);
        $country->update($validated);
        return response()->json($country);
    }

    public function deleteCountry($id): JsonResponse
    {
        $country = OrgCountry::findOrFail($id);
        if (OrgProvince::where('country_id', $id)->orWhere('country_code', $country->code)->exists()) {
            return response()->json(['message' => 'Cannot delete country because provinces are linked to it.'], 422);
        }
        $country->delete();
        return response()->json(['message' => 'Country deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Provinces
    // -------------------------------------------------------------
    public function provinces(Request $request): JsonResponse
    {
        $query = OrgProvince::with('country');
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeProvince(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'country_id' => 'nullable|integer|exists:org_countries,id',
            'country_code' => 'nullable|string|max:50',
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_provinces,code',
            'is_active' => 'boolean',
        ]);
        $province = OrgProvince::create($validated);
        return response()->json($province, 201);
    }

    public function updateProvince(Request $request, $id): JsonResponse
    {
        $province = OrgProvince::findOrFail($id);
        $validated = $request->validate([
            'country_id' => 'nullable|integer|exists:org_countries,id',
            'country_code' => 'nullable|string|max:50',
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_provinces,code,' . $id,
            'is_active' => 'boolean',
        ]);
        $province->update($validated);
        return response()->json($province);
    }

    public function deleteProvince($id): JsonResponse
    {
        $province = OrgProvince::findOrFail($id);
        if (OrgZone::where('province_id', $id)->orWhere('province_code', $province->code)->exists()) {
            return response()->json(['message' => 'Cannot delete province because zones/districts are linked to it.'], 422);
        }
        $province->delete();
        return response()->json(['message' => 'Province deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Zones
    // -------------------------------------------------------------
    public function zones(Request $request): JsonResponse
    {
        $query = OrgZone::with('province');
        if ($request->has('province_code')) {
            $query->where('province_code', $request->input('province_code'));
        }
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeZone(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'province_code' => 'required|string|exists:org_provinces,code',
            'province_id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_zones,code',
            'is_active' => 'boolean',
        ]);
        $zone = OrgZone::create($validated);
        return response()->json($zone, 201);
    }

    public function updateZone(Request $request, $id): JsonResponse
    {
        $zone = OrgZone::findOrFail($id);
        $validated = $request->validate([
            'province_code' => 'sometimes|required|string|exists:org_provinces,code',
            'province_id' => 'nullable|integer',
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_zones,code,' . $id,
            'is_active' => 'boolean',
        ]);
        $zone->update($validated);
        return response()->json($zone);
    }

    public function deleteZone($id): JsonResponse
    {
        $zone = OrgZone::findOrFail($id);
        if (OrgRegion::where('zonal_id', $id)->orWhere('zonal_code', $zone->code)->exists()) {
            return response()->json(['message' => 'Cannot delete zone because regions are linked to it.'], 422);
        }
        $zone->delete();
        return response()->json(['message' => 'Zone deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Regions
    // -------------------------------------------------------------
    public function regions(Request $request): JsonResponse
    {
        $query = OrgRegion::with('zone');
        if ($request->has('zonal_code')) {
            $query->where('zonal_code', $request->input('zonal_code'));
        }
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeRegion(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'zonal_code' => 'required|string|exists:org_zones,code',
            'zonal_id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_regions,code',
            'is_active' => 'boolean',
        ]);
        $region = OrgRegion::create($validated);
        return response()->json($region, 201);
    }

    public function updateRegion(Request $request, $id): JsonResponse
    {
        $region = OrgRegion::findOrFail($id);
        $validated = $request->validate([
            'zonal_code' => 'sometimes|required|string|exists:org_zones,code',
            'zonal_id' => 'nullable|integer',
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_regions,code,' . $id,
            'is_active' => 'boolean',
        ]);
        $region->update($validated);
        return response()->json($region);
    }

    public function deleteRegion($id): JsonResponse
    {
        $region = OrgRegion::findOrFail($id);
        if (OrgBranch::where('region_id', $id)->orWhere('region_code', $region->code)->exists()) {
            return response()->json(['message' => 'Cannot delete region because branches are linked to it.'], 422);
        }
        $region->delete();
        return response()->json(['message' => 'Region deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Groups
    // -------------------------------------------------------------
    public function groups(Request $request): JsonResponse
    {
        $query = OrgGroup::query();
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'required|string|max:50|unique:org_groups,code',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);
        $group = OrgGroup::create($validated);
        return response()->json($group, 201);
    }

    public function updateGroup(Request $request, $id): JsonResponse
    {
        $group = OrgGroup::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'code' => 'sometimes|required|string|max:50|unique:org_groups,code,' . $id,
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);
        $group->update($validated);
        return response()->json($group);
    }

    public function deleteGroup($id): JsonResponse
    {
        $group = OrgGroup::findOrFail($id);
        if (OrgBranch::where('group_id', $id)->exists()) {
            return response()->json(['message' => 'Cannot delete group because branches are assigned to it.'], 422);
        }
        $group->delete();
        return response()->json(['message' => 'Group deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Branches
    // -------------------------------------------------------------
    public function branches(Request $request): JsonResponse
    {
        $query = OrgBranch::with(['region', 'group']);
        if ($request->has('region_code')) {
            $query->where('region_code', $request->input('region_code'));
        }
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")
                  ->orWhere('code', 'like', "%{$s}%")
                  ->orWhere('city', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeBranch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_branches,code',
            'region_code' => 'required|string|exists:org_regions,code',
            'region_id' => 'nullable|integer',
            'group_id' => 'nullable|integer|exists:org_groups,id',
            'city' => 'nullable|string|max:100',
            'address_line1' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'phone_primary' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'is_active' => 'boolean',
            'is_head_office' => 'boolean',
        ]);
        $branch = OrgBranch::create($validated);
        return response()->json($branch, 201);
    }

    public function updateBranch(Request $request, $id): JsonResponse
    {
        $branch = OrgBranch::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_branches,code,' . $id,
            'region_code' => 'sometimes|required|string|exists:org_regions,code',
            'region_id' => 'nullable|integer',
            'group_id' => 'nullable|integer|exists:org_groups,id',
            'city' => 'nullable|string|max:100',
            'address_line1' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
            'phone_primary' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:150',
            'is_active' => 'boolean',
            'is_head_office' => 'boolean',
        ]);
        $branch->update($validated);
        return response()->json($branch);
    }

    public function deleteBranch($id): JsonResponse
    {
        $branch = OrgBranch::findOrFail($id);
        if (Employee::where('branch_id', $id)->orWhere('branch_code', $branch->code)->exists()) {
            return response()->json(['message' => 'Cannot delete branch because employees are assigned to it.'], 422);
        }
        $branch->delete();
        return response()->json(['message' => 'Branch deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Departments
    // -------------------------------------------------------------
    public function departments(Request $request): JsonResponse
    {
        $query = OrgDepartment::with('head');
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_departments,code',
            'description' => 'nullable|string',
            'head_id' => 'nullable|integer',
            'head_code' => 'nullable|string|max:50',
            'is_active' => 'boolean',
        ]);
        $dept = OrgDepartment::create($validated);
        return response()->json($dept, 201);
    }

    public function updateDepartment(Request $request, $id): JsonResponse
    {
        $dept = OrgDepartment::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_departments,code,' . $id,
            'description' => 'nullable|string',
            'head_id' => 'nullable|integer',
            'head_code' => 'nullable|string|max:50',
            'is_active' => 'boolean',
        ]);
        $dept->update($validated);
        return response()->json($dept);
    }

    public function deleteDepartment($id): JsonResponse
    {
        $dept = OrgDepartment::findOrFail($id);
        if (OrgDesignation::where('department_id', $id)->orWhere('department_code', $dept->code)->exists()) {
            return response()->json(['message' => 'Cannot delete department because designations are linked to it.'], 422);
        }
        if (Employee::where('department_id', $id)->orWhere('department_code', $dept->code)->exists()) {
            return response()->json(['message' => 'Cannot delete department because employees are assigned to it.'], 422);
        }
        $dept->delete();
        return response()->json(['message' => 'Department deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Designations
    // -------------------------------------------------------------
    public function designations(Request $request): JsonResponse
    {
        $query = OrgDesignation::with('department');
        if ($request->has('department_code')) {
            $query->where('department_code', $request->input('department_code'));
        }
        if ($request->has('search')) {
            $s = $request->input('search');
            $query->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%");
        }
        return response()->json($query->orderBy('name')->paginate($request->input('per_page', 25)));
    }

    public function storeDesignation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:org_designations,code',
            'department_code' => 'required|string|exists:org_departments,code',
            'department_id' => 'nullable|integer',
            'level' => 'nullable|string|max:50',
            'order_weight' => 'integer',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);
        $desig = OrgDesignation::create($validated);
        return response()->json($desig, 201);
    }

    public function updateDesignation(Request $request, $id): JsonResponse
    {
        $desig = OrgDesignation::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:100',
            'code' => 'sometimes|required|string|max:50|unique:org_designations,code,' . $id,
            'department_code' => 'sometimes|required|string|exists:org_departments,code',
            'department_id' => 'nullable|integer',
            'level' => 'nullable|string|max:50',
            'order_weight' => 'integer',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);
        $desig->update($validated);
        return response()->json($desig);
    }

    public function deleteDesignation($id): JsonResponse
    {
        $desig = OrgDesignation::findOrFail($id);
        if (Employee::where('designation_id', $id)->orWhere('designation_code', $desig->code)->exists()) {
            return response()->json(['message' => 'Cannot delete designation because employees are assigned to it.'], 422);
        }
        $desig->delete();
        return response()->json(['message' => 'Designation deleted successfully.']);
    }

    // -------------------------------------------------------------
    // Employee Hierarchy & Reporting Line Actions
    // -------------------------------------------------------------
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

        $employee = Employee::where('id', $id)->orWhere('employee_code', $id)->firstOrFail();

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

        return response()->json([
            'message' => 'Reporting line updated successfully.',
            'employee' => $employee,
        ]);
    }
}
