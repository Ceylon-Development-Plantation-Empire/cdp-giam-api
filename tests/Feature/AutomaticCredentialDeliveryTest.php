<?php

namespace Tests\Feature;

use App\Mail\NewAccountCredentialsMail;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AutomaticCredentialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;
    protected User $staffUser;
    protected Employee $testEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seedLegacySuperAdmin();

        $this->superAdmin = User::where('username', 'user01')->first();

        // Create standard employee
        $this->testEmployee = Employee::create([
            'employee_code' => 'EMP_AUTO_TEST',
            'f_name' => 'Auto',
            'l_name' => 'Test',
            'full_name' => 'Auto Test Delivery',
            'name_with_initials' => 'A. T. Delivery',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '199512345678',
            'date_of_birth' => '1995-05-05',
            'email' => 'delivery_test@cdp.lk',
            'phone' => '+94112233445',
            'phone_primary' => '+94771234560',
            'address_line_1' => 'No 45 Galle Road',
            'city' => 'Colombo',
            'country' => 'Sri Lanka',
            'start_date' => '2026-01-01',
            'province_code' => 'WP',
            'zonal_code' => 'Z01',
            'region_code' => 'R01',
            'department_code' => 'DEP01',
            'designation_code' => 'DES01',
            'is_active' => true,
        ]);

        // Create staff employee and user
        $staffEmp = Employee::create([
            'employee_code' => 'EMP_STAFF_TEST',
            'f_name' => 'Staff',
            'l_name' => 'Test',
            'full_name' => 'Staff No Perms',
            'name_with_initials' => 'S. N. Perms',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '199012345679',
            'date_of_birth' => '1990-01-01',
            'email' => 'staff_no_perms@example.com',
            'phone' => '+94112233446',
            'phone_primary' => '+94771234561',
            'address_line_1' => 'No 46 Galle Road',
            'city' => 'Colombo',
            'country' => 'Sri Lanka',
            'start_date' => '2026-01-01',
            'province_code' => 'WP',
            'zonal_code' => 'Z01',
            'region_code' => 'R01',
            'department_code' => 'DEP01',
            'designation_code' => 'DES01',
            'is_active' => true,
        ]);

        $this->staffUser = User::create([
            'employee_code' => $staffEmp->employee_code,
            'name' => 'Staff No Perms',
            'username' => 'staff_no_perms',
            'email' => 'staff_no_perms@example.com',
            'password' => Hash::make('Password123!'),
            'is_active' => true,
            'can_login' => true,
        ]);
        $this->staffUser->syncRoles(['Staff']);
    }

    public function test_principal_creation_triggers_automatic_credential_mail(): void
    {
        Mail::fake();

        $response = $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'auto_test_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        $response->assertStatus(201);

        // Temporary password email sent directly
        Mail::assertSent(NewAccountCredentialsMail::class, function (NewAccountCredentialsMail $mail) {
            return $mail->hasTo('delivery_test@cdp.lk') &&
                   $mail->user->username === 'auto_test_user' &&
                   str_contains($mail->loginUrl, '/login');
        });


    }

    public function test_mail_contains_correct_username_and_recipient(): void
    {
        Mail::fake();

        $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'siva_principal',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Admin'],
            'is_active' => true,
            'can_login' => true,
        ]);

        Mail::assertSent(NewAccountCredentialsMail::class, function (NewAccountCredentialsMail $mail) {
            $this->assertEquals('delivery_test@cdp.lk', $mail->user->email);
            $this->assertEquals('siva_principal', $mail->user->username);
            $this->assertEquals('Your GIAM Account Is Ready', $mail->envelope()->subject);
            return true;
        });


    }

    public function test_login_url_comes_from_configuration_rather_than_hardcoded_localhost(): void
    {
        Mail::fake();
        Config::set('app.frontend_url', 'https://identity.enterprise.corp');

        $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'enterprise_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        Mail::assertSent(NewAccountCredentialsMail::class, function (NewAccountCredentialsMail $mail) {
            return str_starts_with($mail->loginUrl, 'https://identity.enterprise.corp/login');
        });
    }

    public function test_must_change_password_and_hash_storage(): void
    {
        Mail::fake();

        $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'hashed_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        $created = User::where('username', 'hashed_user')->firstOrFail();

        $this->assertTrue((bool) $created->must_change_password);
        $this->assertStringStartsWith('$2y$', $created->password);
    }

    public function test_api_response_does_not_contain_temporary_password(): void
    {
        Mail::fake();

        $response = $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'clean_response_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        $response->assertStatus(201);
        $json = $response->json();

        $this->assertArrayNotHasKey('password', $json['data']);
        $this->assertArrayNotHasKey('temporary_password', $json['data']);
        $this->assertArrayNotHasKey('raw_password', $json['data']);
    }

    public function test_audit_data_does_not_contain_temporary_password(): void
    {
        Mail::fake();

        $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'audited_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        $created = User::where('username', 'audited_user')->firstOrFail();
        $auditLogs = AuditLog::where('entity_id', (string) $created->id)->get();

        foreach ($auditLogs as $log) {
            $serialized = json_encode([$log->before_data, $log->after_data, $log->metadata]);
            $this->assertStringNotContainsString('password_raw', $serialized);
            $this->assertStringNotContainsString('tempPassword', $serialized);
            $this->assertStringNotContainsString('rawPassword', $serialized);
        }
    }

    public function test_successful_user_creation_delivers_credentials_mail(): void
    {
        Mail::fake();

        $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'mail_audit_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        $created = User::where('username', 'mail_audit_user')->firstOrFail();

        // 1. Temporary password set with 72-hour expiry
        $this->assertTrue((bool) $created->must_change_password);
        $this->assertNotNull($created->temp_password_expires_at);
        $this->assertTrue($created->temp_password_expires_at->isFuture());

        // 2. Temporary password email sent
        Mail::assertSent(NewAccountCredentialsMail::class, function (NewAccountCredentialsMail $mail) {
            return $mail->hasTo('delivery_test@cdp.lk');
        });


    }

    public function test_queue_failures_do_not_corrupt_or_rollback_user_creation(): void
    {
        // Mock Mail facade to simulate mail transport failure
        Mail::shouldReceive('to->send')
            ->once()
            ->andThrow(new \RuntimeException('Connection to mail transport timed out.'));

        $response = $this->actingAs($this->superAdmin, 'web')->postJson('/api/v1/users', [
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Auto Test Delivery',
            'username' => 'resilient_user',
            'email' => 'delivery_test@cdp.lk',
            'roles' => ['Staff'],
            'is_active' => true,
            'can_login' => true,
        ]);

        // Principal creation succeeds despite mail transport failure
        $response->assertStatus(201);

        $created = User::where('username', 'resilient_user')->first();
        $this->assertNotNull($created, 'User must remain persisted even if mail transport throws exception');
        $this->assertTrue((bool) $created->must_change_password);
        $this->assertDatabaseHas('users', ['username' => 'resilient_user']);
    }

    public function test_bulk_creation_behaves_consistently_with_manual_creation(): void
    {
        Mail::fake();

        $unique = substr(bin2hex(random_bytes(3)), 0, 6);
        Employee::create([
            'employee_code' => "EMP_B_{$unique}",
            'f_name' => 'Bulk',
            'l_name' => 'User',
            'full_name' => "Bulk User {$unique}",
            'name_with_initials' => 'B. User',
            'employee_type' => 'permanent',
            'id_type' => 'nic',
            'id_number' => '199312345678',
            'date_of_birth' => '1993-02-02',
            'email' => "bulk_{$unique}@cdp.lk",
            'phone_primary' => '+94771239999',
            'start_date' => '2026-01-01',
            'province_code' => 'WP',
            'zonal_code' => 'Z01',
            'region_code' => 'R01',
            'department_code' => 'DEP01',
            'designation_code' => 'DES01',
            'is_active' => true,
        ]);

        $tmpFile = tempnam(sys_get_temp_dir(), 'bi_audit_') . '.csv';
        $fp = fopen($tmpFile, 'w');
        fputcsv($fp, ['employee_code', 'username', 'name', 'email', 'user_type', 'role', 'is_active', 'can_login']);
        fputcsv($fp, ["EMP_B_{$unique}", "bulk_{$unique}", "Bulk User {$unique}", "bulk_{$unique}@cdp.lk", 'staff', 'Staff', '1', '1']);
        fclose($fp);

        $importService = app(\App\Services\Import\BulkImportService::class);
        $result = $importService->importEntity('users', $tmpFile, $this->superAdmin);

        $this->assertSame(1, $result['summary']['successful']);

        $bulkUser = User::where('username', "bulk_{$unique}")->firstOrFail();

        // A bulk upload never sends credentials: they go out only when an admin sends them later
        Mail::assertNothingSent();
        $this->assertSame('PENDING', $bulkUser->credentials_status);

        $this->assertTrue((bool) $bulkUser->must_change_password);
        $this->assertNotNull($bulkUser->temp_password_expires_at);
        // Unsent password is already expired, so the account cannot sign in before credentials are sent
        $this->assertTrue($bulkUser->temp_password_expires_at->isPast());

        @unlink($tmpFile);
    }

    public function test_resend_credentials_generates_new_password_hashes_it_invalidates_old_and_sends_mail(): void
    {
        Mail::fake();

        // 1. Create user initially
        $user = User::create([
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Resend Test User',
            'username' => 'resend_user',
            'email' => 'delivery_test@cdp.lk',
            'password' => Hash::make('InitialPassword123!'),
            'user_type' => 'staff',
            'must_change_password' => false,
            'is_active' => true,
            'can_login' => true,
        ]);
        $user->syncRoles(['Staff']);

        $initialHash = $user->password;

        // 2. Call resend-credentials as authorized admin
        $response = $this->actingAs($this->superAdmin, 'web')->postJson("/api/v1/users/{$user->id}/resend-credentials");

        $response->assertStatus(200);
        $response->assertJson([
            'status' => 'success',
            'mail_submitted' => true,
        ]);

        // 3. User refreshed: new hash, must_change_password = true
        $user->refresh();
        $this->assertNotEquals($initialHash, $user->password, 'Password hash must change');
        $this->assertTrue((bool) $user->must_change_password, 'must_change_password must be re-enabled');

        // 4. Mail was sent with new credentials
        Mail::assertSent(NewAccountCredentialsMail::class, function (NewAccountCredentialsMail $mail) use ($user) {
            return $mail->hasTo('delivery_test@cdp.lk') &&
                   $mail->user->id === $user->id;
        });

        // 5. Audit log recorded
        $regenAudit = AuditLog::where('entity_id', (string) $user->id)
            ->where('action', 'USER_CREDENTIALS_REGENERATED')
            ->first();

        $this->assertNotNull($regenAudit);
    }

    public function test_unauthorized_users_cannot_trigger_credential_resend(): void
    {
        $user = User::create([
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Target User',
            'username' => 'target_user',
            'email' => 'target@example.com',
            'password' => Hash::make('Password123!'),
            'user_type' => 'staff',
            'is_active' => true,
            'can_login' => true,
        ]);

        $response = $this->actingAs($this->staffUser, 'web')->postJson("/api/v1/users/{$user->id}/resend-credentials");

        $response->assertStatus(403);
    }

    public function test_cannot_resend_credentials_for_inactive_or_disabled_user(): void
    {
        $user = User::create([
            'employee_code' => $this->testEmployee->employee_code,
            'name' => 'Inactive User',
            'username' => 'inactive_user',
            'email' => 'inactive@example.com',
            'password' => Hash::make('Password123!'),
            'user_type' => 'staff',
            'is_active' => false,
            'can_login' => false,
        ]);

        $response = $this->actingAs($this->superAdmin, 'web')->postJson("/api/v1/users/{$user->id}/resend-credentials");

        $response->assertStatus(422);
    }

    public function test_bulk_import_creates_multiple_users_without_sending_credentials(): void
    {
        Mail::fake();

        $prefix = 'biact_' . substr(bin2hex(random_bytes(3)), 0, 6) . '_';
        foreach (['1', '2'] as $idx) {
            Employee::create([
                'employee_code' => $prefix . 'E' . $idx,
                'f_name' => 'Bulk',
                'l_name' => 'Act' . $idx,
                'full_name' => 'Bulk Act ' . $idx,
                'name_with_initials' => 'B. Act ' . $idx,
                'employee_type' => 'permanent',
                'id_type' => 'nic',
                'id_number' => '19910000001' . $idx,
                'date_of_birth' => '1991-01-01',
                'email' => $prefix . "u{$idx}@test.cdp.lk",
                'phone_primary' => '+9477000001' . $idx,
                'start_date' => '2026-01-01',
                'province_code' => 'WP',
                'zonal_code' => 'Z01',
                'region_code' => 'R01',
                'department_code' => 'DEP01',
                'designation_code' => 'DES01',
                'is_active' => true,
            ]);
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'bi_act_') . '.csv';
        $fp = fopen($tmpFile, 'w');
        fputcsv($fp, ['employee_code', 'username', 'name', 'email', 'user_type', 'role', 'is_active', 'can_login']);
        fputcsv($fp, [$prefix . 'E1', $prefix . 'u1', 'Bulk Act 1', $prefix . 'u1@test.cdp.lk', 'staff', 'Staff', '1', '1']);
        fputcsv($fp, [$prefix . 'E2', $prefix . 'u2', 'Bulk Act 2', $prefix . 'u2@test.cdp.lk', 'staff', 'Staff', '1', '1']);
        fclose($fp);

        $importService = app(\App\Services\Import\BulkImportService::class);
        $result = $importService->importEntity('users', $tmpFile, $this->superAdmin);

        $this->assertSame(2, $result['summary']['successful']);

        $u1 = User::where('username', $prefix . 'u1')->firstOrFail();
        $u2 = User::where('username', $prefix . 'u2')->firstOrFail();

        $this->assertTrue((bool) $u1->must_change_password);
        $this->assertTrue((bool) $u2->must_change_password);
        $this->assertNotNull($u1->temp_password_expires_at);
        // Nobody knows this password and it is already expired: the account cannot sign in until credentials are sent
        $this->assertTrue($u1->temp_password_expires_at->isPast());
        $this->assertSame('PENDING', $u1->credentials_status);
        $this->assertSame('PENDING', $u2->credentials_status);

        Mail::assertNothingSent();

        @unlink($tmpFile);
    }
}
