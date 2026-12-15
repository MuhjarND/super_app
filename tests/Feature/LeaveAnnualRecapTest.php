<?php

namespace Tests\Feature;

use App\ActivityAudit;
use App\Jabatan;
use App\LeaveBalance;
use App\LeaveRequest;
use App\LeaveType;
use App\Role;
use App\Services\LeaveBalanceService;
use App\Services\LeaveValidationService;
use App\User;
use App\UserJabatanDelegation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeaveAnnualRecapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->boolean('status_aktif_pegawai')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->boolean('requires_balance')->default(false);
            $table->string('status')->default('active');
            $table->timestamps();
        });
        Schema::create('leave_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->unsignedInteger('year');
            $table->integer('opening_balance')->default(0);
            $table->integer('entitlement')->default(0);
            $table->integer('carry_forward')->default(0);
            $table->integer('adjustment_plus')->default(0);
            $table->integer('adjustment_minus')->default(0);
            $table->integer('used_days')->default(0);
            $table->integer('reserved_days')->default(0);
            $table->integer('remaining_balance')->default(0);
            $table->json('meta_json')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'leave_type_id', 'year']);
        });
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->date('start_date');
            $table->string('status');
            $table->unsignedInteger('approved_days')->default(0);
            $table->unsignedInteger('requested_days')->default(0);
            $table->unsignedInteger('workday_count')->default(0);
            $table->boolean('travel_leave_requested')->default(false);
            $table->unsignedInteger('travel_leave_days')->default(1);
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_types');
        Schema::dropIfExists('users');

        parent::tearDown();
    }

    public function testAnnualRecapIsCreatedAndUpdatedForTheSameEmployeeAndYear()
    {
        $user = User::create([
            'name' => 'Pegawai Uji',
            'email' => 'pegawai@example.test',
            'password' => bcrypt('password'),
        ]);
        LeaveType::create([
            'code' => LeaveType::CODE_TAHUNAN,
            'name' => 'Cuti Tahunan',
            'requires_balance' => true,
        ]);
        $service = app(LeaveBalanceService::class);

        $service->recordAnnualRecap($user, 2026, 6, 0, 8, $user);
        $service->recordAnnualRecap($user, 2026, 4, 2, 3, $user);

        $balance = LeaveBalance::first();
        $this->assertSame(1, LeaveBalance::count());
        $this->assertSame(12, $balance->entitlement);
        $this->assertSame(4, $balance->carry_forward);
        $this->assertSame(3, $balance->used_days);
        $this->assertSame(13, $balance->remaining_balance);
        $this->assertSame(4, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2025'));
        $this->assertSame(0, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2024'));
        $this->assertSame($user->id, data_get($balance->meta_json, 'annual_recap.input_by'));
    }

    public function testAnnualRecapIgnoresTwoYearCarryWithoutConsecutiveUnusedMarker()
    {
        $user = User::create([
            'name' => 'Pegawai Contoh Sekma',
            'email' => 'pegawai-contoh-sekma@example.test',
            'password' => bcrypt('password'),
        ]);
        LeaveType::create([
            'code' => LeaveType::CODE_TAHUNAN,
            'name' => 'Cuti Tahunan',
            'requires_balance' => true,
        ]);
        $service = app(LeaveBalanceService::class);

        $service->recordAnnualRecap($user, 2019, 6, 6, 0, $user);

        $balance = LeaveBalance::first();
        $this->assertSame(12, $balance->entitlement);
        $this->assertSame(6, $balance->carry_forward);
        $this->assertSame(18, $balance->remaining_balance);
        $this->assertSame(6, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2018'));
        $this->assertSame(0, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2017'));
        $this->assertFalse(data_get($balance->meta_json, 'annual_recap.unused_two_consecutive_years'));
    }

    public function testAnnualRecapAllowsTwoYearCarryOnlyWhenAnnualLeaveWasUnusedForTwoConsecutiveYears()
    {
        $user = User::create([
            'name' => 'Pegawai Uji Dua Tahun',
            'email' => 'pegawai-dua-tahun@example.test',
            'password' => bcrypt('password'),
        ]);
        LeaveType::create([
            'code' => LeaveType::CODE_TAHUNAN,
            'name' => 'Cuti Tahunan',
            'requires_balance' => true,
        ]);
        $service = app(LeaveBalanceService::class);

        $service->recordAnnualRecap($user, 2026, 6, 6, 0, $user, true);

        $balance = LeaveBalance::first();
        $this->assertSame(12, $balance->entitlement);
        $this->assertSame(12, $balance->carry_forward);
        $this->assertSame(24, $balance->remaining_balance);
        $this->assertSame(6, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2025'));
        $this->assertSame(6, data_get($balance->meta_json, 'annual_recap.carry_forward_by_year.2024'));
        $this->assertTrue(data_get($balance->meta_json, 'annual_recap.unused_two_consecutive_years'));
    }

    public function testAnnualBalanceWithoutHistoryDoesNotReceiveAutomaticCarryForward()
    {
        $user = User::create([
            'name' => 'Pegawai Tanpa Histori',
            'email' => 'pegawai-tanpa-histori@example.test',
            'password' => bcrypt('password'),
        ]);
        $leaveType = LeaveType::create([
            'code' => LeaveType::CODE_TAHUNAN,
            'name' => 'Cuti Tahunan',
            'requires_balance' => true,
        ]);
        $service = app(LeaveBalanceService::class);

        $snapshot = $service->getBalanceSnapshot($user, $leaveType, 2026);

        $this->assertSame(12, $snapshot['entitlement']);
        $this->assertSame(0, $snapshot['carry_forward']);
        $this->assertSame(12, $snapshot['remaining_balance']);
        $this->assertSame(0, $snapshot['carry_forward_by_year'][2025]);
        $this->assertSame(0, $snapshot['carry_forward_by_year'][2024]);
    }

    public function test_represented_employee_balance_uses_the_selected_year_and_does_not_write_balances(): void
    {
        require_once database_path('migrations/2024_01_01_000001_create_roles_table.php');
        (new \CreateRolesTable())->up();

        $admin = $this->balancePreviewUser('admin');
        $employee = $this->balancePreviewUser('employee');
        $inactive = $this->balancePreviewUser('inactive');
        $inactive->forceFill(['status_aktif_pegawai' => false])->save();
        $satker = $this->balancePreviewUser('satker');
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $satker->roles()->attach(Role::create(['name' => 'satker', 'display_name' => 'Satker']));
        $annual = LeaveType::create(['code' => LeaveType::CODE_TAHUNAN, 'name' => 'Cuti Tahunan', 'requires_balance' => true]);
        LeaveType::create(['code' => 'CS', 'name' => 'Cuti Sakit', 'requires_balance' => false]);
        LeaveType::create(['code' => 'NONAKTIF', 'name' => 'Cuti Nonaktif', 'requires_balance' => true, 'status' => 'inactive']);
        LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $annual->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 3, 'reserved_days' => 2, 'remaining_balance' => 7,
        ]);

        $url = route('cuti.represent.balance', ['employee_id' => $employee->id, 'year' => 2026]);
        $this->actingAs($employee)->getJson($url)->assertForbidden();
        $response = $this->actingAs($admin)->getJson($url)->assertOk()->assertExactJson([
            'year' => 2026, 'balances' => [['name' => 'Cuti Tahunan', 'remaining_days' => 7]],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->getJson(route('cuti.represent.balance', ['employee_id' => $employee->id, 'year' => 2027]))
            ->assertOk()->assertExactJson(['year' => 2027, 'balances' => [['name' => 'Cuti Tahunan', 'remaining_days' => 18]]]);
        $this->getJson(route('cuti.represent.balance', ['employee_id' => $employee->id]))
            ->assertOk()->assertJsonPath('year', now()->year);
        foreach ([$admin, $inactive, $satker] as $unavailable) {
            $this->getJson(route('cuti.represent.balance', ['employee_id' => $unavailable->id]))->assertNotFound();
        }
        $this->assertSame(1, LeaveBalance::count());
    }

    private function balancePreviewUser(string $name): User
    {
        $user = User::create(['name' => $name, 'email' => $name . '@example.test', 'password' => 'fixture']);
        $user->setRelation('activeJabatanDelegations', collect());

        return $user;
    }

    public function test_selected_leave_dates_warn_when_the_employees_balance_is_insufficient(): void
    {
        require_once database_path('migrations/2024_01_01_000001_create_roles_table.php');
        (new \CreateRolesTable())->up();
        $employee = $this->balancePreviewUser('pegawai');
        $admin = $this->balancePreviewUser('admin');
        $employee->roles()->attach(Role::create(['name' => 'pegawai', 'display_name' => 'Pegawai']));
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $annual = LeaveType::create(['code' => LeaveType::CODE_TAHUNAN, 'name' => 'Cuti Tahunan', 'requires_balance' => true]);
        LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $annual->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 8, 'reserved_days' => 2, 'remaining_balance' => 2,
        ]);

        // Jumat sampai Selasa mencakup tiga hari kerja.
        $dates = ['leave_type_id' => $annual->id, 'start_date' => '2026-12-11', 'end_date' => '2026-12-15'];
        $message = 'Saldo cuti tidak mencukupi. Pengajuan membutuhkan 3 hari, sedangkan saldo tersedia 2 hari.';
        $this->actingAs($employee)->getJson(route('cuti.balance.check', $dates))
            ->assertStatus(422)->assertJsonPath('errors.start_date.0', $message);
        $this->getJson(route('cuti.balance.check', $dates + ['travel_leave_requested' => 1, 'travel_leave_days' => 1]))
            ->assertNoContent();

        $represented = route('cuti.balance.check', $dates + ['employee_id' => $employee->id]);
        $this->getJson($represented)->assertForbidden();
        $this->actingAs($admin)->getJson($represented)->assertStatus(422)->assertJsonPath('errors.start_date.0', $message);
        $this->getJson(route('cuti.balance.check', $dates))->assertNoContent();
        $this->assertSame(1, LeaveBalance::count());
        $this->assertSame(2, LeaveBalance::first()->reserved_days);

        $leaveRequest = new LeaveRequest($dates);
        $leaveRequest->setRelation('user', $employee)->setRelation('leaveType', $annual);
        try {
            app(LeaveValidationService::class)->validateForSubmit($leaveRequest);
            $this->fail('Pengajuan dengan saldo kurang harus ditolak saat dikirim.');
        } catch (ValidationException $exception) {
            $this->assertSame([$message], $exception->errors()['start_date']);
        }
    }

    public function test_personnel_can_return_unused_reserved_days_without_releasing_active_requests(): void
    {
        require_once database_path('migrations/2024_01_01_000001_create_roles_table.php');
        require_once database_path('migrations/2026_04_19_000001_create_activity_audits_table.php');
        (new \CreateRolesTable())->up();
        (new \CreateActivityAuditsTable())->up();
        $employee = $this->balancePreviewUser('pegawai');
        $admin = $this->balancePreviewUser('admin');
        $employee->roles()->attach(Role::create(['name' => 'pegawai', 'display_name' => 'Pegawai']));
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $annual = LeaveType::create(['code' => LeaveType::CODE_TAHUNAN, 'name' => 'Cuti Tahunan', 'requires_balance' => true]);
        $balance = LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $annual->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 3, 'reserved_days' => 5, 'remaining_balance' => 4,
        ]);
        $leave = LeaveRequest::create([
            'user_id' => $employee->id, 'leave_type_id' => $annual->id, 'start_date' => '2026-12-16',
            'status' => LeaveRequest::STATUS_VERIFIED, 'requested_days' => 3, 'travel_leave_requested' => true,
        ]);

        $url = route('cuti.balances.release', $balance);
        $report = route('cuti.balances.index', ['year' => 2026]);
        $release = ['release_days' => 2, 'expected_reserved_days' => 5];
        $this->actingAs($employee)->post($url, $release)->assertForbidden();
        $this->actingAs($admin)->postJson($url, ['release_days' => 4, 'expected_reserved_days' => 5])
            ->assertStatus(422)->assertJsonValidationErrors('release_days');
        $this->from($report)->post($url, $release)->assertRedirect($report);
        $this->postJson($url, $release)->assertStatus(422)->assertJsonValidationErrors('release_days');
        $actingOfficial = $this->balancePreviewUser('plt-kepegawaian');
        $delegation = new UserJabatanDelegation(['delegation_type' => 'plt', 'is_active' => true]);
        $delegation->setRelation('jabatan', new Jabatan(['kode' => 'KASUBAG_KEPEG']));
        $actingOfficial->setRelation('activeJabatanDelegations', collect([$delegation]));
        $this->actingAs($actingOfficial)->post($url, ['release_days' => 1, 'expected_reserved_days' => 3])->assertRedirect($report);
        $this->postJson($url, ['release_days' => 1, 'expected_reserved_days' => 2])
            ->assertStatus(422)->assertJsonValidationErrors('release_days');
        $delegation->is_active = false;
        $this->post($url, ['release_days' => 1, 'expected_reserved_days' => 2])->assertForbidden();

        $balance->refresh();
        $this->assertSame(2, $balance->reserved_days);
        $this->assertSame(7, $balance->remaining_balance);
        $this->assertSame(3, $balance->used_days);
        $this->assertSame(LeaveRequest::STATUS_VERIFIED, $leave->fresh()->status);
        $this->assertSame(2, ActivityAudit::where('event', 'leave_reservation_released')->count());
        $this->assertDatabaseHas('activity_audits', ['event' => 'leave_reservation_released', 'actor_id' => $actingOfficial->id]);
    }
}
