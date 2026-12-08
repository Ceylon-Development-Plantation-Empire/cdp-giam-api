<?php

namespace Tests\Feature;

use App\Jobs\DeliverPendingCredentialsJob;
use App\Mail\NewAccountCredentialsMail;
use App\Models\Employee;
use App\Models\OrgDepartment;
use App\Models\OrgDesignation;
use App\Models\User;
use App\Services\Notification\SmsService;
use App\Services\User\UserCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A bulk upload never sends credentials. They go out only when an admin explicitly sends them,
 * to all active accounts or to chosen designations, and never to inactive accounts.
 */
class PendingCredentialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var list<string> */
    private array $smsSent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
        $this->admin = $this->seedLegacySuperAdmin();

        Mail::fake();
        $sent = &$this->smsSent;
        $this->app->instance(SmsService::class, new class($sent) extends SmsService {
            public function __construct(public array &$sent) {}

            public function send(string $phone, string $message): array
            {
                $this->sent[] = $phone;

                return ['status' => 'fake'];
            }
        });

        $dept = OrgDepartment::where('code', 'DEP01')->first() ?? OrgDepartment::firstOrFail();
        foreach (['DES_SALES' => 'Sales Consultant', 'DES_IT' => 'Software Engineer'] as $code => $name) {
            OrgDesignation::firstOrCreate(['code' => $code], [
                'department_id' => $dept->id, 'department_code' => $dept->code, 'name' => $name, 'is_top_level' => true, 'is_active' => true,
            ]);
        }

        // Test contact data only (see project rules): two emails and one phone
        $this->employee('E_SALES_A', 'DES_SALES', '199001010001', null);
        $this->employee('E_IT_B', 'DES_IT', '199001010002', null);
        $this->employee('E_SALES_C', 'DES_SALES', '199001010003', '0762570074');
    }

    private function employee(string $code, string $designation, string $nic, ?string $phone): Employee
    {
        $desig = OrgDesignation::where('code', $designation)->firstOrFail();

        return Employee::create([
            'employee_code' => $code, 'f_name' => 'Test', 'l_name' => $code, 'full_name' => "Test {$code}",
            'name_with_initials' => "T. {$code}", 'employee_type' => 'permanent', 'id_type' => 'nic', 'id_number' => $nic,
            'date_of_birth' => '1990-01-01', 'phone_primary' => $phone, 'start_date' => '2025-01-01',
            'province_code' => 'WP', 'zonal_code' => 'Z01', 'region_code' => 'R01',
            'department_code' => $desig->department_code, 'designation_code' => $desig->code, 'designation_id' => $desig->id,
            'is_active' => true,
        ]);
    }

    private function importUsers(): void
    {
        $csv = "name,username,email,user_type,employee_code,is_active,can_login,role\n"
            ."Sales A,user_sales_a,chandranchacha3@gmail.com,staff,E_SALES_A,1,1,Staff\n"
            ."IT B,user_it_b,bala644905@gmail.com,staff,E_IT_B,1,1,Staff\n"
            ."Sales C Inactive,user_sales_c,,staff,E_SALES_C,0,1,Staff\n";
        $path = tempnam(sys_get_temp_dir(), 'users').'.csv';
        file_put_contents($path, $csv);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/bulk-import/users', ['file' => new UploadedFile($path, 'users.csv', 'text/csv', null, true)])
            ->assertStatus(200)
            ->assertJsonPath('summary.successful', 3)
            ->assertJsonPath('summary.failed', 0);
    }

    private function runQueuedJobs(): void
    {
        Queue::pushed(DeliverPendingCredentialsJob::class)->each(
            fn (DeliverPendingCredentialsJob $job) => $job->handle(app(UserCreationService::class))
        );
    }

    public function test_bulk_upload_sends_no_credentials_and_marks_accounts_pending(): void
    {
        $this->importUsers();

        Mail::assertNothingSent();
        $this->assertSame([], $this->smsSent);

        foreach (['user_sales_a', 'user_it_b', 'user_sales_c'] as $username) {
            $user = User::where('username', $username)->firstOrFail();
            $this->assertSame('PENDING', $user->credentials_status);
            $this->assertNotNull($user->credentials_import_job_id);
            $this->assertTrue($user->must_change_password);
            $this->assertTrue($user->temp_password_expires_at->isPast(), 'Unsent account must not be able to sign in');
        }
    }

    public function test_summary_groups_waiting_accounts_by_designation_and_excludes_inactive(): void
    {
        $this->importUsers();

        $res = $this->actingAs($this->admin)->getJson('/api/v1/users/pending-credentials')->assertOk();
        $res->assertJsonPath('data.totals.eligible', 2)
            ->assertJsonPath('data.totals.inactive', 1);

        $designations = collect($res->json('data.departments'))->flatMap(fn ($d) => $d['designations'])->keyBy('code');
        $this->assertSame(1, $designations['DES_SALES']['eligible']);
        $this->assertSame(1, $designations['DES_SALES']['inactive']);
        $this->assertSame(1, $designations['DES_IT']['eligible']);
        $this->assertCount(1, $res->json('data.import_jobs'));
    }

    public function test_send_by_designation_reaches_only_selected_active_accounts(): void
    {
        $this->importUsers();
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'designations', 'designation_codes' => ['DES_SALES']])
            ->assertStatus(202)
            ->assertJsonPath('queued', 1);

        $this->runQueuedJobs();

        Mail::assertSent(NewAccountCredentialsMail::class, fn ($mail) => $mail->hasTo('chandranchacha3@gmail.com'));
        Mail::assertNotSent(NewAccountCredentialsMail::class, fn ($mail) => $mail->hasTo('bala644905@gmail.com'));
        $this->assertSame([], $this->smsSent, 'Inactive Sales account must not get an SMS');

        $this->assertSame('SENT', User::where('username', 'user_sales_a')->value('credentials_status'));
        $this->assertSame('PENDING', User::where('username', 'user_it_b')->value('credentials_status'));
        $this->assertSame('PENDING', User::where('username', 'user_sales_c')->value('credentials_status'));

        // Sending again does not send a second password
        $this->actingAs($this->admin)
            ->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'designations', 'designation_codes' => ['DES_SALES']])
            ->assertJsonPath('queued', 0);
    }

    public function test_sent_temporary_password_uses_configured_expiry_hours(): void
    {
        config(['auth.temp_password_expiry_hours' => 24]);
        $this->importUsers();
        Queue::fake();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/users/pending-credentials')
            ->assertJsonPath('data.temp_password_expiry_hours', 24);

        $this->actingAs($this->admin)
            ->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'designations', 'designation_codes' => ['DES_SALES']])
            ->assertStatus(202);
        $this->runQueuedJobs();

        $expires = User::where('username', 'user_sales_a')->firstOrFail()->temp_password_expires_at;
        $this->assertTrue($expires->between(now()->addHours(23)->addMinutes(55), now()->addHours(24)->addMinute()));
    }

    public function test_send_to_all_skips_inactive_and_accounts_deactivated_before_delivery(): void
    {
        $this->importUsers();
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'all'])
            ->assertStatus(202)
            ->assertJsonPath('queued', 2);

        // Deactivated after the request but before the worker runs: must still get nothing
        User::where('username', 'user_it_b')->update(['is_active' => false]);
        $this->runQueuedJobs();

        Mail::assertSent(NewAccountCredentialsMail::class, 1);
        Mail::assertSent(NewAccountCredentialsMail::class, fn ($mail) => $mail->hasTo('chandranchacha3@gmail.com'));
        $this->assertSame([], $this->smsSent);
        $this->assertSame('PENDING', User::where('username', 'user_it_b')->value('credentials_status'));
        $this->assertSame('PENDING', User::where('username', 'user_sales_c')->value('credentials_status'));
    }

    public function test_designation_mode_requires_a_selection_and_permission(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'designations', 'designation_codes' => []])
            ->assertStatus(422);

        $this->importUsers();
        $staff = User::where('username', 'user_sales_a')->firstOrFail();
        $staff->update(['must_change_password' => false]);
        $this->actingAs($staff)->getJson('/api/v1/users/pending-credentials')->assertStatus(403);
        $this->actingAs($staff)->postJson('/api/v1/users/pending-credentials/send', ['mode' => 'all'])->assertStatus(403);
    }
}
