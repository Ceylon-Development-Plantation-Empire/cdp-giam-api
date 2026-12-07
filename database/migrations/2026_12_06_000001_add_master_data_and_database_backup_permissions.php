<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds MASTER_DATA_MANAGE (create/edit/delete branches, departments, territory, ... and their
 * bulk upload) and DATABASE_BACKUP (download a database export).
 *
 * Only Super Admin receives them. No other role is touched: existing role permissions stay
 * exactly as they are, and Super Admin can grant the new permissions to other roles later.
 */
return new class extends Migration
{
    /** @var array<string, array{group: string, module: string, group_name: string, group_description: string, description: string}> */
    private const PERMISSIONS = [
        'MASTER_DATA_MANAGE' => [
            'group' => 'MASTER_DATA_MGMT',
            'module' => 'USER_EMPLOYEE_MGMT',
            'group_name' => 'Organization Master Data',
            'group_description' => 'Permissions for branches, departments, designations, groups and territory data',
            'description' => 'Create, edit and delete organization master data (branches, departments, territory, ...) and bulk upload it',
        ],
        'DATABASE_BACKUP' => [
            'group' => 'SYSTEM_MGMT',
            'module' => 'GIAM_RBAC',
            'group_name' => 'System Maintenance',
            'group_description' => 'Permissions for system maintenance tasks such as database backups',
            'description' => 'Download a full GIAM database backup (SQL export)',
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
        DB::table('giam_permission_groups')
            ->whereIn('code', ['MASTER_DATA_MGMT', 'SYSTEM_MGMT'])
            ->whereNotExists(fn ($q) => $q->from('permissions')->whereColumn('permissions.permission_group_id', 'giam_permission_groups.id'))
            ->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
