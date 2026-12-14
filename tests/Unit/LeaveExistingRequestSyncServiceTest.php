<?php

namespace Tests\Unit;

use App\Http\Controllers\LeaveHolidayManagementController;
use App\LeaveBalance;
use App\LeaveHoliday;
use App\LeaveRequest;
use App\LeaveType;
use App\Role;
use App\User;
use App\Services\LeaveExistingRequestSyncService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LeaveExistingRequestSyncServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('leave_types', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code', 20)->unique();
            $table->string('name');
            $table->boolean('requires_balance')->default(false);
            $table->timestamps();
        });
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('leave_type_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedInteger('requested_days')->default(0);
            $table->unsignedInteger('approved_days')->default(0);
            $table->unsignedInteger('workday_count')->default(0);
            $table->boolean('travel_leave_requested')->default(false);
            $table->boolean('travel_leave_granted')->default(false);
            $table->string('purpose')->default('Keperluan');
            $table->string('status', 30)->default('draft');
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        Schema::create('leave_holidays', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('holiday_date')->unique();
            $table->string('name');
            $table->string('category', 30);
            $table->boolean('impacts_balance')->default(false);
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->unsignedInteger('deduction_days')->default(0);
            $table->boolean('is_national_holiday')->default(false);
            $table->boolean('is_collective_leave')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        require_once database_path('migrations/2026_12_14_000001_add_range_key_to_leave_holidays.php');
        (new \AddRangeKeyToLeaveHolidays())->up();
        Schema::create('leave_balances', function (Blueprint $table) {
            $table->bigIncrements('id');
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
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('leave_balances');
        Schema::dropIfExists('leave_holidays');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_types');
        parent::tearDown();
    }

    public function test_verified_request_and_reserved_balance_are_corrected(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_VERIFIED, 4);
        $balance = $this->createBalance($leaveType, 0, 4);
        $this->createCollectiveLeave();

        $this->assertSame(1, app(LeaveExistingRequestSyncService::class)->syncAll());

        $leaveRequest->refresh();
        $balance->refresh();
        $this->assertSame(3, $leaveRequest->requested_days);
        $this->assertSame(3, $leaveRequest->approved_days);
        $this->assertSame(3, $leaveRequest->workday_count);
        $this->assertSame(3, $balance->reserved_days);
        $this->assertSame(9, $balance->remaining_balance);
    }

    public function test_approved_request_and_used_balance_are_corrected(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_APPROVED, 4);
        $balance = $this->createBalance($leaveType, 4, 0);
        $this->createCollectiveLeave();

        app(LeaveExistingRequestSyncService::class)->syncAll();

        $leaveRequest->refresh();
        $balance->refresh();
        $this->assertSame(3, $leaveRequest->requested_days);
        $this->assertSame(3, $balance->used_days);
        $this->assertSame(9, $balance->remaining_balance);
    }

    public function test_deleting_holiday_resynchronizes_old_request_back_to_full_period(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_SUBMITTED, 3);
        $balance = $this->createBalance($leaveType, 0, 3);
        $holiday = $this->createCollectiveLeave();
        $holiday->delete();

        $updated = app(LeaveExistingRequestSyncService::class)->syncOverlappingDates(['2026-08-25']);

        $this->assertSame(1, $updated);
        $this->assertSame(4, $leaveRequest->fresh()->requested_days);
        $this->assertSame(4, $balance->fresh()->reserved_days);
        $this->assertSame(8, $balance->fresh()->remaining_balance);
    }

    public function test_submitted_travel_leave_counts_travel_inside_total_and_outside_reserved_balance(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_VERIFIED, 4);
        $leaveRequest->travel_leave_requested = true;
        $leaveRequest->approved_days = 4;
        $leaveRequest->save();
        $balance = $this->createBalance($leaveType, 0, 3);
        $this->createCollectiveLeave();

        $this->assertSame(1, app(LeaveExistingRequestSyncService::class)->syncAll());

        $leaveRequest->refresh();
        $balance->refresh();
        $this->assertSame(3, $leaveRequest->requested_days);
        $this->assertSame(3, $leaveRequest->approved_days);
        $this->assertSame(2, $balance->reserved_days);
        $this->assertSame(10, $balance->remaining_balance);
    }

    public function test_superadmin_can_change_request_dates_and_reserved_balance_is_recalculated(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_VERIFIED, 3);
        $leaveRequest->travel_leave_requested = true;
        $leaveRequest->approved_days = 3;
        $leaveRequest->save();
        $balance = $this->createBalance($leaveType, 0, 2);
        $this->createCollectiveLeave();
        $actor = (new User())->forceFill(['id' => 99, 'name' => 'Superadmin']);
        $actor->setRelation('roles', collect([new Role(['name' => 'super_admin'])]));

        app(LeaveExistingRequestSyncService::class)->updateRequestDates(
            $leaveRequest,
            '2026-08-24',
            '2026-08-28',
            $actor,
            'Penyesuaian tanggal sesuai dokumen pegawai.'
        );

        $leaveRequest->refresh();
        $balance->refresh();
        $this->assertSame('2026-08-24', $leaveRequest->start_date->toDateString());
        $this->assertSame('2026-08-28', $leaveRequest->end_date->toDateString());
        $this->assertSame(4, $leaveRequest->requested_days);
        $this->assertSame(4, $leaveRequest->approved_days);
        $this->assertSame(4, $leaveRequest->workday_count);
        $this->assertSame(99, (int) $leaveRequest->updated_by);
        $this->assertSame(3, $balance->reserved_days);
        $this->assertSame(9, $balance->remaining_balance);
    }

    public function test_collective_leave_range_saves_each_date_and_recalculates_existing_leave(): void
    {
        [$leaveType, $leaveRequest] = $this->createAnnualRequest(LeaveRequest::STATUS_APPROVED, 4);
        $balance = $this->createBalance($leaveType, 4, 0);
        $actor = (new User())->forceFill(['id' => 99]);
        $actor->setRelation('roles', collect([new Role(['name' => 'super_admin'])]));
        $actor->setRelation('activeJabatanDelegations', collect());
        $url = route('cuti.master.holidays.store');
        $input = ['category' => 'cuti_bersama', 'name' => 'Cuti Bersama Uji', 'is_active' => 'on'];

        $this->actingAs($actor)->postJson($url, $input + [
            'holiday_date' => '2026-08-25', 'holiday_end_date' => '2026-08-24',
        ])->assertStatus(422)->assertJsonValidationErrors('holiday_end_date');
        $this->assertSame(0, LeaveHoliday::count());

        $this->post($url, $input + ['holiday_date' => '2026-08-25', 'holiday_end_date' => '2026-08-27'])
            ->assertRedirect(route('cuti.master.holidays.index'))
            ->assertSessionHas('success', 'Data cuti bersama/libur berhasil ditambahkan. 1 pengajuan cuti lama telah disinkronkan.');
        $this->assertSame(['2026-08-25', '2026-08-26', '2026-08-27'], LeaveHoliday::orderBy('holiday_date')->get()->map(function (LeaveHoliday $holiday) {
            return $holiday->holiday_date->toDateString();
        })->all());
        $this->assertSame(1, $leaveRequest->fresh()->approved_days);
        $this->assertSame(11, $balance->fresh()->remaining_balance);

        $this->postJson($url, $input + ['holiday_date' => '2026-08-24', 'holiday_end_date' => '2026-08-25'])
            ->assertStatus(422)->assertJsonValidationErrors('holiday_date');
        $this->assertSame(3, LeaveHoliday::count());
        $this->assertSame(1, $leaveRequest->fresh()->approved_days);

        $this->post($url, $input + ['holiday_date' => '2026-08-28'])->assertRedirect(route('cuti.master.holidays.index'));
        $this->assertSame(4, LeaveHoliday::count());

        $controller = app(LeaveHolidayManagementController::class);
        $indexUrl = route('cuti.master.holidays.index');
        $holidays = $controller->index(Request::create($indexUrl))->getData()['holidays'];
        $this->assertSame(2, $holidays->total());
        $range = $holidays->getCollection()->first();
        $this->assertSame('2026-08-25', $range->holiday_date->toDateString());
        $this->assertSame('2026-08-27', $range->range_end_date->toDateString());
        $form = view('cuti.master.holidays.partials.form', ['item' => $range, 'leaveTypes' => collect([$leaveType])])->render();
        $this->assertStringContainsString('value="2026-08-27"', $form);

        $editUrl = route('cuti.master.holidays.update', $range);
        $this->putJson($editUrl, $input + ['holiday_date' => '2026-08-26', 'holiday_end_date' => '2026-08-28'])
            ->assertStatus(422)
            ->assertJsonPath('errors.holiday_date.0', 'Tanggal 28-08-2026 sudah terdaftar. Periksa kembali rentang tanggal.');
        $this->assertSame(4, LeaveHoliday::count());
        $this->assertSame(1, $leaveRequest->fresh()->approved_days);

        $this->put($editUrl, ['name' => 'Cuti Bersama Diperbarui'] + $input + ['holiday_date' => '2026-08-24', 'holiday_end_date' => '2026-08-25'])
            ->assertRedirect($indexUrl);
        $this->assertSame(['2026-08-24', '2026-08-25'], LeaveHoliday::where('range_key', $range->range_key)
            ->orderBy('holiday_date')->get()->map(function (LeaveHoliday $holiday) {
                $this->assertSame('Cuti Bersama Diperbarui', $holiday->name);

                return $holiday->holiday_date->toDateString();
            })->all());
        $this->assertSame(2, $leaveRequest->fresh()->approved_days);
        $this->assertSame(10, $balance->fresh()->remaining_balance);

        $this->delete(route('cuti.master.holidays.destroy', $range))->assertRedirect($indexUrl);
        $this->assertSame(1, LeaveHoliday::count());
        $this->assertSame('2026-08-28', LeaveHoliday::firstOrFail()->holiday_date->toDateString());
        $this->assertSame(4, $leaveRequest->fresh()->approved_days);
        $this->assertSame(8, $balance->fresh()->remaining_balance);

        $this->post($url, $input + ['holiday_date' => '2026-12-31', 'holiday_end_date' => '2027-01-01'])
            ->assertRedirect($indexUrl);
        $filtered = $controller->index(Request::create($indexUrl, 'GET', ['year' => 2027]))->getData()['holidays'];
        $this->assertSame(1, $filtered->total());
        $this->assertSame('2026-12-31', $filtered->first()->holiday_date->toDateString());
        $this->assertSame('2027-01-01', $filtered->first()->range_end_date->toDateString());
    }

    protected function createAnnualRequest($status, $days)
    {
        $leaveType = LeaveType::create([
            'code' => LeaveType::CODE_TAHUNAN,
            'name' => 'Cuti Tahunan',
            'requires_balance' => true,
        ]);
        $leaveRequest = LeaveRequest::create([
            'user_id' => 10,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-08-24',
            'end_date' => '2026-08-27',
            'requested_days' => $days,
            'approved_days' => $days,
            'workday_count' => $days,
            'status' => $status,
        ]);

        return [$leaveType, $leaveRequest];
    }

    protected function createBalance(LeaveType $leaveType, $usedDays, $reservedDays)
    {
        return LeaveBalance::create([
            'user_id' => 10,
            'leave_type_id' => $leaveType->id,
            'year' => 2026,
            'entitlement' => 12,
            'used_days' => $usedDays,
            'reserved_days' => $reservedDays,
            'remaining_balance' => 12 - $usedDays - $reservedDays,
        ]);
    }

    protected function createCollectiveLeave()
    {
        return LeaveHoliday::create([
            'holiday_date' => '2026-08-25',
            'name' => 'Cuti Bersama',
            'category' => 'cuti_bersama',
            'is_collective_leave' => true,
            'is_active' => true,
        ]);
    }
}
