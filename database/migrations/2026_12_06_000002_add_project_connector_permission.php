<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds PROJECT_CONNECTOR_MANAGE: set up, test and change a project's database connector
 * (the encrypted database login GIAM uses to read and link existing project users).
 *
 * Before this, only a role literally named "Super Admin" could do this (a hardcoded check).
 * Now it is a normal permission that can be granted to any role from the RBAC screen.
 *
 * Only Super Admin receives it. No other role is touched.
 */
return new class extends Migration
{
    /** @var array<string, array{group: string, module: string, group_name: string, group_description: string, description: string}> */
    private const PERMISSIONS = [
        'PROJECT_CONNECTOR_MANAGE' => [
            'group' => 'PROJECT_MGMT',
            'module' => 'PROJECT_REGISTRY',
            'group_name' => 'Project Registry & Integration',
            'group_description' => 'Permissions for the project registry and integrations',
            'description' => 'Set up, test and change the project database connector used to link existing project users',
        ],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name => $def) {
            $moduleId = DB::table('giam_modules')->where('code', $def['module'])->value('id');

            $groupId = DB::table('giam_permission_groups')->where('code', $def['group'])->value('id');
            if (! $groupId) {
                $groupId = DB::table('giam_permission_groups')->insertGetId([
                    'module_id' => $moduleId,
                    'code' => $def['group'],
                    'name' => $def['group_name'],
                    'description' => $def['group_description'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');
            if (! $permissionId) {
                $permissionId = DB::table('permissions')->insertGetId([
                    'name' => $name,
                    'guard_name' => 'web',
                    'permission_group_id' => $groupId,
                    'description' => $def['description'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // Super Admin only.
            $superAdminId = DB::table('roles')->where('name', 'Super Admin')->where('guard_name', 'web')->value('id');
            if ($superAdminId) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionId,
                    'role_id' => $superAdminId,
                ]);
            }
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->where('guard_name', 'web')->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
