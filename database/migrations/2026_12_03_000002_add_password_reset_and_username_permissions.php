<?php

use App\Models\GiamPermissionGroup;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = [
        'USER_PASSWORD_RESET' => 'Reset user passwords by generating and delivering a temporary password',
        'USER_USERNAME_UPDATE' => 'Change user login usernames with audit trail',
    ];

    public function up(): void
    {
        $group = GiamPermissionGroup::where('code', 'USER_MGMT')->first();
        if (! $group) {
            return;
        }

        $superAdmin = Role::where('name', 'Super Admin')->where('guard_name', 'web')->first();

        foreach (self::PERMISSIONS as $name => $description) {
            $permission = Permission::updateOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                [
                    'permission_group_id' => $group->id,
                    'description' => $description,
                ]
            );

            if ($superAdmin && ! $superAdmin->hasPermissionTo($permission)) {
                $superAdmin->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            Permission::where('name', $name)->where('guard_name', 'web')->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
