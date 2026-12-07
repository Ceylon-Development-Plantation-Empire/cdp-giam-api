<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\PasswordSecurityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class BootstrapSuperAdmin extends Command
{
    protected $signature = 'giam:bootstrap-super-admin {--username= : Explicit Super Admin username} {--email= : Explicit Super Admin email}';

    protected $description = 'Securely bootstrap a single fresh GIAM Super Admin account when none exists (no Employee record required).';

    public function handle(PasswordSecurityService $securityService): int
    {
        $role = Role::where('name', 'Super Admin')->where('guard_name', 'web')->first();
        if (! $role) {
            $this->error('Super Admin role does not exist in roles table.');
            return self::FAILURE;
        }

        $existingSuperAdmin = DB::table('model_has_roles')
            ->where('role_id', $role->id)
            ->where('model_type', User::class)
            ->exists();

        if ($existingSuperAdmin) {
            $this->error('Bootstrap refused: a GIAM Super Admin account already exists.');
            return self::FAILURE;
        }

        $username = trim((string) ($this->option('username') ?: $this->ask('Enter Super Admin username')));
        $email = trim((string) ($this->option('email') ?: $this->ask('Enter Super Admin email')));

        $validator = Validator::make(
            ['username' => $username, 'email' => $email],
            [
                'username' => ['required', 'string', 'max:100', 'unique:users,username'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $err) {
                $this->error($err);
            }
            return self::FAILURE;
        }

        if (! function_exists('stream_isatty') || stream_isatty(STDIN)) {
            $password = (string) $this->secret('Enter Super Admin password (min 8 chars, upper, lower, digit, symbol)');
            $confirm = (string) $this->secret('Confirm Super Admin password');
        } else {
            $lines = preg_split("/\r\n|\n|\r/", (string) stream_get_contents(STDIN));
            $password = (string) ($lines[0] ?? '');
            $confirm = (string) ($lines[1] ?? '');
        }

        if ($password === '' || $password !== $confirm) {
            $this->error('Passwords do not match or are empty.');
            return self::FAILURE;
        }

        try {
            $securityService->enforcePasswordPolicy($password);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($username, $email, $password, $role) {
            $user = User::create([
                'user_type' => 'admin',
                'employee_id' => null,
                'employee_code' => null,
                'name' => $username,
                'username' => $username,
                'email' => $email,
                'password' => Hash::make($password),
                'is_active' => true,
                'can_login' => true,
                'must_change_password' => false,
                'password_changed_at' => now(),
                'credential_version' => 1,
            ]);

            $user->assignRole($role);
            return $user;
        });

        $this->info("Super Admin bootstrapped successfully (user_id={$user->id}, username={$user->username}).");

        return self::SUCCESS;
    }
}
