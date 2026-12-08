<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     *
     * Same as the Inventory and Onboarding APIs: one Super Admin account for first sign-in.
     * Run GiamRbacSeeder first (DatabaseSeeder does this) so the Super Admin role exists.
     */
    public function run(): void
    {
        $user = User::updateOrCreate(
            ['email' => 'dev@localhost.com', 'username' => 'devadmin'],
            [
                'name' => 'Development Admin',
                'user_type' => 'admin',
                'password' => bcrypt('password'),
                'is_active' => true,
                'can_login' => true,
            ]
        );

        $user->assignRole('Super Admin');

        $this->command?->info('Development admin user created!');
        $this->command?->info('Email: dev@localhost.com');
        $this->command?->info('Password: password');
    }
}
