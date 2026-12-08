<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\OrgBranch;
use App\Models\OrgCountry;
use App\Models\OrgDepartment;
use App\Models\OrgDesignation;
use App\Models\OrgProvince;
use App\Models\OrgRegion;
use App\Models\OrgZone;
use App\Models\Project;
use App\Models\ProjectIntegration;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SyncJob;
use App\Models\User;
use App\Models\UserProjectAccess;
use App\Services\Auth\PasswordSecurityService;
use App\Services\Import\BulkImportService;
use App\Services\Integration\ProjectApiKeyService;
use App\Services\Notification\SmsService;
use App\Services\User\UserCreationService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class Phase12MustFixesTest extends TestCase
{
    use RefreshDatabase;

    private function seedOrgAndAdmin(): array
    {
        OrgCountry::firstOrCreate(['code' => 'LK'], ['name' => 'Sri Lanka', 'is_active' => true]);
        OrgProvince::firstOrCreate(['code' => 'WP'], ['name' => 'Western', 'country_code' => 'LK', 'is_active' => true]);
        OrgZone::firstOrCreate(['code' => 'Z01'], ['name' => 'Zone 1', 'province_code' => 'WP', 'is_active' => true]);
        OrgRegion::firstOrCreate(['code' => 'R01'], ['name' => 'Region 1', 'zonal_code' => 'Z01', 'is_active' => true]);
        OrgBranch::firstOrCreate(['code' => 'BR01'], ['name' => 'HQ', 'region_code' => 'R01', 'is_active' => true]);
        OrgDepartment::firstOrCreate(['code' => 'DEP01'], ['name' => 'IT', 'is_active' => true]);
        OrgDesignation::firstOrCreate(['code' => 'DES01'], ['name' => 'Engineer', 'department_code' => 'DEP01', 'is_top_level' => true, 'is_active' => true]);
        Role::firstOrCreate(['name' => 'Staff', 'guard_name' => 'web']);
        $superRole = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        foreach (['PROJECT_MANAGE', 'PROJECT_VIEW', 'EMPLOYEE_DELETE', 'USER_UPDATE', 'USER_DEACTIVATE'] as $permName) {
            $perm = Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
            $superRole->givePermissionTo($perm);
        }
        $admin = User::create([
            'name' => 'Admin',
            'username' => 'p12_admin',
            'email' => 'p12_admin@cdp.lk',
            'password' => Hash::make('AdminPass!2026'),
            'user_type' => 'admin',
            'is_active' => true,
            'can_login' => true,
        ]);
        $admin->assignRole($superRole);

        $emp = Employee::create([
            'employee_code' => 'EMP9001',
            'f_name' => 'Test',
            'l_name' => 'Staff',
            'full_name' => 'Test Staff',
            'name_with_initials' => 'T. Staff',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '951234599V',
            'date_of_birth' => '1995-05-15',
            'phone_primary' => '+94762570074',
            'start_date' => '2026-01-01',
            'is_active' => true,
            'province_code' => 'WP',
            'zonal_code' => 'Z01',
            'region_code' => 'R01',
            'branch_code' => 'BR01',
            'department_code' => 'DEP01',
            'designation_code' => 'DES01',
        ]);

        return [$admin, $emp];
    }

    public function test_reactivating_suspended_user_with_project_access_succeeds_without_type_error(): void
    {
        [$admin, $emp] = $this->seedOrgAndAdmin();
        $staff = User::create([
            'employee_code' => $emp->employee_code,
            'employee_id' => $emp->id,
            'name' => 'Test Staff',
            'username' => 'p12_staff',
            'email' => 'p12_staff@cdp.lk',
            'password' => Hash::make('StaffPass!2026'),
            'user_type' => 'staff',
            'is_active' => false,
            'can_login' => false,
        ]);

        $project = Project::create([
            'code' => 'centrix',
            'name' => 'Centrix',
            'base_url' => 'https://centrix.example.com',
            'status' => 'active',
        ]);
        ProjectIntegration::create([
            'project_id' => $project->id,
            'api_base_url' => 'https://centrix.example.com/api',
            'auth_method' => 'bearer_token',
            'sync_enabled' => true,
            'sso_enabled' => true,
            'status' => 'healthy',
        ]);
        $pRole = ProjectRole::create([
            'project_id' => $project->id,
            'external_role_id' => '1',
            'code' => 'USER',
            'name' => 'User',
            'is_active' => true,
        ]);
        $access = UserProjectAccess::create([
            'user_id' => $staff->id,
            'project_id' => $project->id,
            'status' => 'SUSPENDED',
            'assigned_by' => $admin->id,
        ]);
        $access->roles()->attach($pRole->id, ['external_role_id' => $pRole->external_role_id]);

        $updated = app(UserCreationService::class)->updateUserStatus($staff, ['is_active' => true, 'can_login' => true], $admin);
        $this->assertTrue((bool) $updated->is_active);
        $this->assertDatabaseHas('user_project_access', ['id' => $access->id, 'status' => 'ACTIVE']);
        // Reactivation calls the project's status endpoint so the project enables the user again.
        $job = \App\Models\SyncJob::where('user_id', $staff->id)->where('project_id', $project->id)
            ->where('operation', 'REACTIVATE_USER')->firstOrFail();
        $this->assertTrue($job->payload['is_active']);
        $this->assertTrue($job->payload['can_login']);
    }

    public function test_sms_failure_does_not_crash_delivery_and_records_failed_status(): void
    {
        [$admin, $emp] = $this->seedOrgAndAdmin();
        $staff = User::create([
            'employee_code' => $emp->employee_code,
            'employee_id' => $emp->id,
            'name' => 'SMS Staff',
            'username' => 'p12_sms_staff',
            'email' => null,
            'password' => Hash::make('TempPass12'),
            'user_type' => 'staff',
            'is_active' => true,
            'can_login' => true,
        ]);

        $mockSms = Mockery::mock(SmsService::class);
        $mockSms->shouldReceive('send')->once()->andThrow(new \RuntimeException('Gateway down'));
        $this->app->instance(SmsService::class, $mockSms);

        $channel = app(PasswordSecurityService::class)->deliverTemporaryPassword($staff, 'Abc1234567', false, $admin);
        $this->assertSame('sms', $channel);
        $this->assertSame('failed', $staff->credential_delivery['status']);
        $this->assertDatabaseHas('audit_logs', ['entity_id' => (string) $staff->id, 'status' => 'FAILED']);
    }

    public function test_sms_log_driver_redacts_temporary_password(): void
    {
        Log::spy();
        app(SmsService::class)->send('+94762570074', 'GIAM: Your account is ready. User: qa Pass: Secret9999. Exp: tomorrow.');
        Log::shouldHaveReceived('info')->once()->withArgs(function ($msg, $ctx) {
            return str_contains($msg, '[SMS:log]')
                && ! str_contains((string) ($ctx['message'] ?? ''), 'Secret9999')
                && str_contains((string) ($ctx['message'] ?? ''), '[REDACTED]');
        });
    }

    public function test_employee_destroy_deactivates_user_revokes_tokens_and_queues_sync_job(): void
    {
        [$admin, $emp] = $this->seedOrgAndAdmin();
        $staff = User::create([
            'employee_code' => $emp->employee_code,
            'employee_id' => $emp->id,
            'name' => 'Emp Staff',
            'username' => 'p12_emp_staff',
            'email' => 'p12_emp_staff@cdp.lk',
            'password' => Hash::make('StaffPass!2026'),
            'user_type' => 'staff',
            'is_active' => true,
            'can_login' => true,
            'token_version' => 0,
        ]);
        $project = Project::create(['code' => 'hrms', 'name' => 'HRMS', 'base_url' => 'https://hrms.example.com', 'status' => 'active']);
        ProjectIntegration::create([
            'project_id' => $project->id,
            'api_base_url' => 'https://hrms.example.com/api',
            'auth_method' => 'bearer_token',
            'sync_enabled' => true,
            'sso_enabled' => true,
            'status' => 'healthy',
        ]);
        UserProjectAccess::create([
            'user_id' => $staff->id,
            'project_id' => $project->id,
            'status' => 'ACTIVE',
            'assigned_by' => $admin->id,
        ]);

        $token = \App\Services\Auth\SimpleJwtService::generateToken($admin);
        $this->withToken($token)->deleteJson("/api/v1/employees/{$emp->id}")->assertOk();
        $staff->refresh();
        $this->assertFalse((bool) $staff->is_active);
        $this->assertFalse((bool) $staff->can_login);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has("giam_jwt_revoked_user:{$staff->id}"));
        $this->assertDatabaseHas('sync_jobs', ['user_id' => $staff->id, 'operation' => 'DEACTIVATE_USER']);
    }

    public function test_update_project_rejects_private_ssrf_url_in_production(): void
    {
        Config::set('app.env', 'production');
        Config::set('services.allow_local_integrations', false);
        Config::set('services.allow_http_integrations', false);
        $this->app->detectEnvironment(fn () => 'production');

        $request = new \App\Http\Requests\Project\UpdateProjectRequest();
        $validator = \Illuminate\Support\Facades\Validator::make(
            ['base_url' => 'http://169.254.169.254/latest'],
            $request->rules()
        );
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('base_url', $validator->errors()->toArray());
    }

    public function test_database_seeder_skips_demo_user_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        app(DatabaseSeeder::class)->run();
        $this->assertDatabaseMissing('users', ['username' => 'user01']);
    }

    public function test_production_requires_api_key_pepper(): void
    {
        Config::set('services.project_api_keys.pepper', '');
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectException(\InvalidArgumentException::class);
        app(ProjectApiKeyService::class)->hashSecret('some_secret');
    }

    public function test_resend_credentials_supports_sms_only_user_and_sets_72h_expiry(): void
    {
        [$admin, $emp] = $this->seedOrgAndAdmin();
        $staff = User::create([
            'employee_code' => $emp->employee_code,
            'employee_id' => $emp->id,
            'name' => 'SMS Only',
            'username' => 'p12_sms_only',
            'email' => null,
            'password' => Hash::make('OldPass123!'),
            'user_type' => 'staff',
            'is_active' => true,
            'can_login' => true,
        ]);

        $res = app(UserCreationService::class)->resendCredentials($staff, $admin);
        $this->assertSame('sms', $res['channel']);
        $staff->refresh();
        $this->assertNotNull($staff->temp_password_expires_at);
        $this->assertTrue($staff->temp_password_expires_at->greaterThan(now()->addHours(70)));
    }

    public function test_bulk_import_creates_sms_only_user_without_sending_any_sms(): void
    {
        [$admin, $emp] = $this->seedOrgAndAdmin();
        $mockSms = Mockery::mock(SmsService::class);
        // A bulk upload never sends credentials, not even by SMS
        $mockSms->shouldNotReceive('send');
        $this->app->instance(SmsService::class, $mockSms);

        $csv = "employee_code,name,username,email,user_type,role,is_active,can_login\nEMP9001,Test Staff,p12_bulk_sms,,staff,Staff,1,1\n";
        $file = UploadedFile::fake()->createWithContent('users.csv', $csv);

        $result = app(BulkImportService::class)->importEntity('users', $file, $admin);
        $this->assertSame(1, $result['successful'] ?? $result['summary']['successful'] ?? 0, json_encode($result));
        $this->assertDatabaseHas('users', ['username' => 'p12_bulk_sms', 'credentials_status' => 'PENDING']);
    }

    public function test_hr_can_create_access_request_but_cannot_approve_or_assign_access(): void
    {
        $this->seed(\Database\Seeders\GiamRbacSeeder::class);
        $this->seedOrgAndAdmin();

        $hrRole = Role::where('name', 'HR')->firstOrFail();
        // The seeder creates HR without permissions; Super Admin grants them. Grant the usual HR set here.
        $this->assertCount(0, $hrRole->permissions);
        $hrRole->syncPermissions(self::TEST_ROLE_PERMISSIONS['HR']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertTrue($hrRole->hasPermissionTo('EMPLOYEE_CREATE'));
        $this->assertFalse($hrRole->hasPermissionTo('ACCESS_ASSIGN'));

        $hrUser = User::create([
            'name' => 'HR User',
            'username' => 'p12_hr_user',
            'email' => 'p12_hr_user@cdp.lk',
            'password' => Hash::make('HrPass!2026'),
            'user_type' => 'staff',
            'is_active' => true,
            'can_login' => true,
        ]);
        $hrUser->assignRole($hrRole);

        $hrToken = \App\Services\Auth\SimpleJwtService::generateToken($hrUser);
        $empRes = $this->withToken($hrToken)->postJson('/api/v1/employees', [
            'employee_code' => 'EMP9002',
            'f_name' => 'New',
            'l_name' => 'Hire',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '961234599V',
            'date_of_birth' => '1996-05-15',
            'phone_primary' => '+94762570075',
            'start_date' => '2026-01-01',
            'province_code' => 'WP',
            'zonal_code' => 'Z01',
            'region_code' => 'R01',
            'branch_code' => 'BR01',
            'department_code' => 'DEP01',
            'designation_code' => 'DES01',
            'requested_project_name' => 'Centrix',
            'nature_of_role' => 'Operator',
        ]);
        $empRes->assertStatus(201);

        $req = \App\Models\ProjectAccessRequest::latest('id')->firstOrFail();
        $this->withToken($hrToken)
            ->postJson("/api/v1/project-access-requests/{$req->id}/reject", ['reason' => 'Not allowed'])
            ->assertStatus(403);
    }
}
