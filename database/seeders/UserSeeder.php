<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;

/**
 * Initial GIAM Super Admin, same account as the other CDP projects (Inventory, Onboarding):
 * username devadmin, email dev@localhost.com, password "password", role Super Admin.
 *
 * Differences from those projects, for safety on live:
 * - The password is set only when the account is created. Running the seeder again never
 *   resets a password that has already been changed.
 * - must_change_password is set on creation, so the first sign-in forces a new password
 *   that meets the GIAM password policy.
 *
 * If the Super Admin role is missing, GiamRbacSeeder runs first, so this seeder works on its own
 * and in any order.
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        if (! Role::where('name', 'Super Admin')->where('guard_name', 'web')->exists()) {
            $this->call(GiamRbacSeeder::class);
        }

        // A stale permission cache on the server can hide a role that exists in the database
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::firstOrCreate(
            ['username' => 'devadmin'],
            [
                'user_type' => 'admin',
                'employee_id' => null,
                'employee_code' => null,
                'name' => 'Development Admin',
                'email' => 'dev@localhost.com',
                'password' => Hash::make('password'),
                'is_active' => true,
                'can_login' => true,
                'must_change_password' => true,
                'temp_password_expires_at' => null,
                'credential_version' => 1,
            ]
        );

        if (! $user->hasRole('Super Admin')) {
            $user->assignRole('Super Admin');
        }

        if ($user->wasRecentlyCreated) {
            $this->command?->info('Super Admin user created. Username: devadmin  Password: password (must be changed at first sign-in)');
        } else {
            $this->command?->info('Super Admin user devadmin already exists; password left unchanged.');
        }
    }
}
