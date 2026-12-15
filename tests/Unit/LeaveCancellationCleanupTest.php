<?php

namespace Tests\Unit;

use App\Http\Controllers\LeaveApprovalController;
use App\Http\Controllers\LeaveReportController;
use App\Http\Controllers\LeaveRequestController;
use App\Jabatan;
use App\LeaveBalance;
use App\LeaveRequest;
use App\LeaveRequestDocument;
use App\LeaveType;
use App\Notifications\LeaveWorkflowNotification;
use App\Role;
use App\Services\DocumentQrCodeService;
use App\Services\IntegratedCalendarService;
use App\Services\LeaveDocumentService;
use App\Services\PdfVerificationService;
use App\Services\WhatsAppNotificationService;
use App\SuratKeluar;
use App\SuratKeluarCalendarEvent;
use App\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class LeaveCancellationCleanupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->string('nama');
            $table->timestamps();
        });
        Schema::create('jabatans', function (Blueprint $table) {
            $table->id();
            $table->string('kode')->nullable();
            $table->string('nama')->nullable();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->unsignedBigInteger('atasan_langsung_id')->nullable();
            $table->boolean('status_aktif_pegawai')->default(true);
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('display_name');
            $table->timestamps();
        });
        Schema::create('role_user', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('role_id');
            $table->timestamps();
        });
        Schema::create('user_jabatan_delegations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('jabatan_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        require_once database_path('migrations/2026_03_23_000002_create_leave_management_tables.php');
        require_once database_path('migrations/2026_03_23_000003_add_leave_contact_fields_to_leave_requests_table.php');
        require_once database_path('migrations/2026_05_15_000001_create_pdf_verifications_table.php');
        require_once database_path('migrations/2026_08_17_000001_add_travel_leave_to_leave_requests_table.php');
        require_once database_path('migrations/2026_09_28_000001_add_travel_leave_days_to_leave_requests.php');
        require_once database_path('migrations/2026_12_03_000001_add_cancellation_reason_to_leave_requests.php');
        (new \CreateLeaveManagementTables())->up();
        (new \AddLeaveContactFieldsToLeaveRequestsTable())->up();
        (new \AddTravelLeaveToLeaveRequestsTable())->up();
        (new \AddTravelLeaveDaysToLeaveRequests())->up();
        (new \AddCancellationReasonToLeaveRequests())->up();
        Schema::create('surat_keluars', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_source_id')->nullable();
            $table->string('nomor_surat')->unique();
            $table->string('file_path')->nullable();
            $table->timestamps();
        });
        Schema::create('surat_keluar_penerima', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('surat_keluar_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
        });
        Schema::create('surat_keluar_calendar_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('surat_keluar_id')->unique();
            $table->string('type');
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        (new \CreatePdfVerificationsTable())->up();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('pdf_verifications');
        Schema::dropIfExists('surat_keluar_calendar_events');
        Schema::dropIfExists('surat_keluar_penerima');
        Schema::dropIfExists('surat_keluars');
        (new \CreateLeaveManagementTables())->down();
        Schema::dropIfExists('user_jabatan_delegations');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('users');
        Schema::dropIfExists('jabatans');
        Schema::dropIfExists('units');
        Mockery::close();

        parent::tearDown();
    }

    public function test_cancellation_cleanup_removes_generated_letter_and_calendar_event(): void
    {
        [$user, $leaveType] = $this->baseData();
        $number = '901/KPTA.W31-A/KP5.3/VII/2026';
        $leaveRequest = $this->leaveRequest($user, $leaveType, $number, LeaveRequest::STATUS_SUBMITTED);
        $suratKeluar = $this->suratKeluar($number);

        SuratKeluarCalendarEvent::create([
            'surat_keluar_id' => $suratKeluar->id,
            'type' => 'cuti',
            'start_date' => '2026-07-28',
        ]);

        $this->documentService()->removeCancelledLetterArtifacts($leaveRequest);

        $this->assertNull($leaveRequest->fresh()->letter_number);
        $this->assertDatabaseMissing('surat_keluars', ['id' => $suratKeluar->id]);
        $this->assertDatabaseMissing('surat_keluar_calendar_events', ['surat_keluar_id' => $suratKeluar->id]);
    }

    /** @dataProvider cancellableLeaveStatuses */
    public function test_personnel_admin_cancels_from_report_and_notifies_employee($status, $usedDays, $reservedDays): void
    {
        Notification::fake();
        Storage::fake('public');
        [$employee, $leaveType] = $this->baseData();
        $leaveType->update(['requires_balance' => true]);
        $number = '904/KPTA.W31-A/KP5.3/VII/2026';
        $leave = $this->leaveRequest($employee, $leaveType, $number, $status);
        $leave->update(['requested_days' => 3, 'approved_days' => 3]);
        $balance = LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => $usedDays, 'reserved_days' => $reservedDays,
            'remaining_balance' => 12 - $usedDays - $reservedDays,
        ]);
        $approval = $leave->approvals()->create(['step_no' => 1, 'role_name' => 'ppk', 'status' => 'pending']);
        $waitingApproval = $leave->approvals()->create(['step_no' => 2, 'role_name' => 'sekretaris_ma', 'status' => 'waiting']);
        $letter = $this->suratKeluar($number);
        $letter->update(['file_path' => 'letters/cuti.pdf']);
        $calendarEvent = SuratKeluarCalendarEvent::create([
            'surat_keluar_id' => $letter->id,
            'type' => 'cuti',
            'start_date' => '2026-07-28',
        ]);
        Storage::disk('public')->put('letters/cuti.pdf', 'uji');
        Storage::disk('public')->put('pdf-verifications/form-cuti.pdf', 'uji');
        DB::table('pdf_verifications')->insert([
            'module' => 'cuti', 'document_type' => 'formulir_cuti', 'document_id' => $leave->id,
            'token' => (string) Str::uuid(), 'title' => 'Formulir cuti uji',
            'file_path' => 'pdf-verifications/form-cuti.pdf',
        ]);

        $admin = User::create(['name' => 'Admin Kepegawaian Uji']);
        $role = Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']);
        $admin->roles()->attach($role);
        $reason = 'Pegawai mengajukan pembatalan karena jadwal berubah.';
        $this->mock(WhatsAppNotificationService::class)->shouldReceive('notifyLeaveRequestStatus')->once()
            ->withArgs(function ($request, $recipient, $title, $message, $actor, $note) use ($leave, $employee, $admin, $reason) {
                return $request->id === $leave->id && $request->status === LeaveRequest::STATUS_CANCELLED
                    && $recipient->id === $employee->id && $actor === $admin->name && $note === $reason;
            });

        $url = route('cuti.reports.cancel', $leave);
        $calendar = app(IntegratedCalendarService::class);
        $calendarFilters = [
            'start' => '2026-07-01',
            'end' => '2026-07-31',
            'modules' => ['cuti'],
        ];
        $calendarEventId = 'cuti-' . $leave->id;
        $this->actingAs($employee)->post($url, ['cancellation_reason' => $reason])->assertForbidden();
        $this->actingAs($admin)->from(route('cuti.reports.index'))->post($url, [])->assertSessionHasErrors('cancellation_reason');
        $this->assertSame($status, $leave->fresh()->status);
        $this->assertContains($calendarEventId, array_column($calendar->build($admin, $calendarFilters)['events'], 'id'));
        $reportUrl = route('cuti.reports.index', ['status' => LeaveRequest::STATUS_CANCELLED]);
        $this->post($url, ['cancellation_reason' => $reason])->assertRedirect($reportUrl);
        $this->post($url, ['cancellation_reason' => $reason])->assertForbidden();

        $this->assertDatabaseHas('leave_requests', [
            'id' => $leave->id, 'status' => LeaveRequest::STATUS_CANCELLED, 'letter_number' => null,
            'cancellation_reason' => $reason, 'updated_by' => $admin->id,
        ]);
        $this->assertDatabaseHas('leave_audit_trails', ['leave_request_id' => $leave->id, 'event' => 'cancelled', 'note' => $reason]);
        $this->assertSame('cancelled', $approval->fresh()->status);
        $this->assertSame('cancelled', $waitingApproval->fresh()->status);
        $report = app(LeaveReportController::class)->index(Request::create($reportUrl));
        $reportedLeaves = $report->getData()['leaveRequests']->getCollection();
        $this->assertSame([$leave->id], $reportedLeaves->modelKeys());
        $pdfContent = view('cuti.reports.pdf.requests', ['leaveRequests' => $reportedLeaves])->render();
        $this->assertStringContainsString('Dihentikan', $pdfContent);
        $this->get(route('cuti.reports.excel', ['status' => LeaveRequest::STATUS_CANCELLED]))
            ->assertOk()
            ->assertSee($leave->request_number)
            ->assertSee('Dibatalkan');
        $balance->refresh();
        $this->assertSame(2, $balance->used_days);
        $this->assertSame(1, $balance->reserved_days);
        $this->assertSame(9, $balance->remaining_balance);
        $this->assertNotContains($calendarEventId, array_column($calendar->build($admin, $calendarFilters)['events'], 'id'));
        $this->assertDatabaseMissing('surat_keluar_calendar_events', ['id' => $calendarEvent->id]);
        $this->assertDatabaseMissing('surat_keluars', ['id' => $letter->id]);
        $this->assertDatabaseMissing('pdf_verifications', ['module' => 'cuti', 'document_id' => $leave->id]);
        Storage::disk('public')->assertMissing(['letters/cuti.pdf', 'pdf-verifications/form-cuti.pdf']);
        $this->get(route('cuti.surat', $leave))->assertNotFound();
    }

    public function cancellableLeaveStatuses(): array
    {
        return [
            'approved balance is restored' => [LeaveRequest::STATUS_APPROVED, 5, 1],
            'completed balance is restored' => [LeaveRequest::STATUS_COMPLETED, 5, 1],
            'submitted balance is released' => [LeaveRequest::STATUS_SUBMITTED, 2, 4],
            'verified balance is released' => [LeaveRequest::STATUS_VERIFIED, 2, 4],
        ];
    }

    public function test_approved_leave_can_be_rescheduled_and_then_cancelled_without_reapproval(): void
    {
        Notification::fake();
        [$employee, $leaveType] = $this->baseData();
        $leaveType->update(['requires_balance' => true]);
        $admin = User::create(['name' => 'Admin Kepegawaian']);
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $officer = User::create(['name' => 'Kasubag Kepegawaian']);
        $officer->setRelation('jabatan', new Jabatan(['kode' => 'KASUBAG_KEPEG']));
        $number = '905/KPTA.W31-A/KP5.3/VII/2026';
        $leave = $this->leaveRequest($employee, $leaveType, $number, LeaveRequest::STATUS_APPROVED);
        $leave->update(['requested_days' => 3, 'approved_days' => 3, 'workday_count' => 3, 'locked_at' => now()]);
        $approval = $leave->approvals()->create(['step_no' => 1, 'role_name' => 'ppk', 'status' => 'approved']);
        $balance = LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 6, 'reserved_days' => 1, 'remaining_balance' => 5,
        ]);
        $letter = $this->suratKeluar($number);
        $agenda = SuratKeluarCalendarEvent::create([
            'surat_keluar_id' => $letter->id, 'type' => 'cuti', 'start_date' => '2026-07-28', 'end_date' => '2026-07-30',
        ]);
        $reason = 'Penyesuaian jadwal atas permintaan pegawai.';
        $this->mock(WhatsAppNotificationService::class)->shouldReceive('notifyLeaveRequestStatus')->once()
            ->withArgs(function ($request, $recipient, $title, $message, $actor, $note) use ($leave, $employee, $officer, $reason) {
                return $request->id === $leave->id && $request->status === LeaveRequest::STATUS_APPROVED
                    && $request->start_date->toDateString() === '2026-08-03'
                    && $recipient->id === $employee->id && $title === 'Jadwal cuti diperbarui'
                    && $actor === $officer->name && $note === $reason;
            });

        $url = route('cuti.reports.dates.update', $leave);
        $changes = ['start_date' => '2026-08-03', 'end_date' => '2026-08-04', 'change_note' => $reason];
        $this->actingAs($employee)->put($url, $changes)->assertForbidden();
        $pending = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_VERIFIED);
        $cancelled = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_CANCELLED);
        $this->actingAs($officer);
        $report = app(LeaveReportController::class)->index(Request::create(route('cuti.reports.index')));
        $this->assertSame([$leave->id], $report->getData()['leaveRequests']->getCollection()->modelKeys());
        $this->put(route('cuti.reports.dates.update', $pending), $changes)->assertForbidden();
        $this->put(route('cuti.reports.dates.update', $cancelled), $changes)->assertForbidden();
        $this->putJson($url, array_merge($changes, ['end_date' => '2026-08-19']))
            ->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->assertSame(6, $balance->fresh()->used_days);

        $reportUrl = route('cuti.reports.index');
        $this->from($reportUrl)->put($url, $changes)->assertRedirect($reportUrl);
        $this->put($url, $changes)->assertRedirect($reportUrl);
        $leave->refresh();
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->status);
        $this->assertSame($number, $leave->letter_number);
        $this->assertSame(2, $leave->approved_days);
        $this->assertSame(['approved'], $leave->approvals()->pluck('status')->all());
        $this->assertSame('approved', $approval->fresh()->status);
        $this->assertSame(5, $balance->fresh()->used_days);
        $this->assertSame(6, $balance->fresh()->remaining_balance);
        $this->assertSame('2026-08-03', $agenda->fresh()->start_date->toDateString());
        $this->assertSame('2026-08-04', $agenda->fresh()->end_date->toDateString());
        $this->assertSame(1, $leave->audits()->where('event', 'dates_updated')->where('note', $reason)->count());
        Notification::assertSentToTimes($employee, LeaveWorkflowNotification::class, 1);

        $this->mock(WhatsAppNotificationService::class)->shouldReceive('notifyLeaveRequestStatus')
            ->once()->withArgs(function ($request) {
                return $request->status === LeaveRequest::STATUS_CANCELLED;
            });
        $this->actingAs($admin)->post(route('cuti.reports.cancel', $leave), ['cancellation_reason' => 'Jadwal dibatalkan.'])->assertRedirect();
        $this->assertSame(3, $balance->fresh()->used_days);
        $this->assertDatabaseMissing('surat_keluar_calendar_events', ['id' => $agenda->id]);
    }

    /** @dataProvider travelProofOptions */
    public function test_one_travel_day_can_be_added_to_approved_leave_with_the_same_dates(bool $attachProof): void
    {
        Notification::fake();
        Storage::fake('public');
        [$employee, $leaveType] = $this->baseData();
        $leaveType->update(['requires_balance' => true]);
        $admin = User::create(['name' => 'Admin Kepegawaian']);
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $leave = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_APPROVED);
        $leave->update(['requested_days' => 3, 'approved_days' => 3, 'workday_count' => 3, 'locked_at' => now()]);
        $leave->approvals()->create(['step_no' => 1, 'role_name' => 'ppk', 'status' => 'approved']);
        $balance = LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 3, 'reserved_days' => 2, 'remaining_balance' => 7,
        ]);

        $url = route('cuti.reports.dates.update', $leave);
        $changes = ['start_date' => '2026-07-28', 'end_date' => '2026-07-30', 'change_note' => 'Penambahan hari perjalanan.'];
        $this->actingAs($admin)->putJson($url, $changes + ['grant_travel_leave' => 4])
            ->assertStatus(422)->assertJsonValidationErrors('grant_travel_leave');
        $this->assertSame(3, $balance->fresh()->used_days);

        $this->mock(WhatsAppNotificationService::class)->shouldReceive('notifyLeaveRequestStatus')->once()
            ->withArgs(function ($request, $recipient, $title, $message) use ($employee) {
                return $request->approvedTravelLeaveDays() === 1 && $recipient->id === $employee->id
                    && strpos($message, '1 hari cuti perjalanan') !== false;
            });
        $grant = $changes + ['_method' => 'PUT', 'grant_travel_leave' => '1'];
        if ($attachProof) {
            $grant['travel_leave_proof'] = UploadedFile::fake()->create('bukti-perjalanan.pdf', 30, 'application/pdf');
        }
        $this->post($url, $grant)->assertRedirect()->assertSessionHasNoErrors();
        $this->put($url, $changes + ['grant_travel_leave' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put($url, $changes)->assertRedirect()->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame(LeaveRequest::STATUS_APPROVED, $leave->status);
        $this->assertSame(['approved'], $leave->approvals()->pluck('status')->all());
        $this->assertSame(3, $leave->approved_days);
        $this->assertSame(1, $leave->approvedTravelLeaveDays());
        $this->assertSame(2, $balance->fresh()->used_days);
        $this->assertSame(8, $balance->fresh()->remaining_balance);
        $proofs = $leave->documents()->where('document_type', LeaveRequestDocument::TYPE_TRAVEL_LEAVE_PROOF)->get();
        $this->assertCount((int) $attachProof, $proofs);
        if ($attachProof) {
            $this->assertTrue($proofs->first()->is_verified);
            Storage::disk('public')->assertExists($proofs->first()->file_path);
        }
        $this->assertSame(1, $leave->audits()->count());
        $this->assertSame(1, $leave->audits()->firstOrFail()->new_values_json['travel_leave_days']);
        Notification::assertSentToTimes($employee, LeaveWorkflowNotification::class, 1);

        $this->get(route('cuti.reports.excel', ['status' => LeaveRequest::STATUS_APPROVED]))
            ->assertOk()
            ->assertSee('Hari Cuti Perjalanan')
            ->assertSee('<td>3</td><td>1</td>', false);
        $pdfReport = view('cuti.reports.pdf.requests', ['leaveRequests' => collect([$leave])])->render();
        $this->assertStringContainsString('Termasuk 1 hari cuti perjalanan', $pdfReport);

        if (!$attachProof) {
            $this->app->extend('dompdf.wrapper', function ($renderer) {
                $pdf = Mockery::mock($renderer);
                $pdf->shouldReceive('loadView')->once()->with('cuti.pdf.decision', Mockery::type('array'))
                    ->andReturnUsing(function ($view, $data) use ($renderer) {
                        $html = view($view, $data)->render();
                        $this->assertStringContainsString('+ 1 hari cuti perjalanan', $html);

                        return $renderer->loadHTML($html);
                    });

                return $pdf;
            });
            $letter = $this->get(route('cuti.surat', $leave))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $letter->getContent());
        }
    }

    public function travelProofOptions(): array
    {
        return ['without proof' => [false], 'with optional proof' => [true]];
    }

    public function test_balance_release_cancels_only_selected_requests_and_hides_them_from_employee_history(): void
    {
        require_once database_path('migrations/2026_04_19_000001_create_activity_audits_table.php');
        (new \CreateActivityAuditsTable())->up();
        Notification::fake();
        [$employee, $leaveType] = $this->baseData();
        $employee->roles()->attach(Role::create(['name' => 'pegawai', 'display_name' => 'Pegawai']));
        $admin = User::create(['name' => 'Admin Kepegawaian']);
        $admin->roles()->attach(Role::create(['name' => 'admin_kepegawaian', 'display_name' => 'Admin Kepegawaian']));
        $leaveType->update(['requires_balance' => true]);
        $selected = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_VERIFIED);
        $selected->update(['requested_days' => 3, 'travel_leave_requested' => true]);
        $selected->approvals()->create(['step_no' => 1, 'role_name' => 'ppk', 'status' => 'pending']);
        $other = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_SUBMITTED);
        $other->update(['requested_days' => 2]);
        $existingCancellation = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_CANCELLED);
        $balance = LeaveBalance::create([
            'user_id' => $employee->id, 'leave_type_id' => $leaveType->id, 'year' => 2026,
            'entitlement' => 12, 'used_days' => 3, 'reserved_days' => 5, 'remaining_balance' => 4,
        ]);
        $this->mock(WhatsAppNotificationService::class)->shouldReceive('notifyLeaveRequestStatus')->once()
            ->withArgs(function ($request, $recipient) use ($selected, $employee) {
                return $request->id === $selected->id && $recipient->id === $employee->id;
            });

        $this->actingAs($admin);
        $reportUrl = route('cuti.balances.index', ['year' => 2026]);
        $reportRequest = Request::create($reportUrl);
        $reportRequest->setUserResolver(function () use ($admin) { return $admin; });
        $rows = app(LeaveReportController::class)->balances($reportRequest)->getData()['balances']->getCollection();
        $row = $rows->firstWhere('user.id', $employee->id);
        $this->assertSame([$selected->id, $other->id], $row->active_reservations->pluck('id')->sort()->values()->all());
        $this->assertSame(1, $row->releasable_days);

        $url = route('cuti.balances.release', $balance);
        $changes = ['release_days' => 0, 'expected_reserved_days' => 5, 'cancel_request_ids' => [$selected->id]];
        $this->from($reportUrl)->post($url, $changes)->assertRedirect($reportUrl);
        $this->postJson($url, $changes)->assertStatus(422);
        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $selected->fresh()->status);
        $this->assertSame(['cancelled'], $selected->approvals()->pluck('status')->all());
        $this->assertSame(LeaveRequest::STATUS_SUBMITTED, $other->fresh()->status);
        $this->assertSame(3, $balance->fresh()->reserved_days);
        $this->assertSame(6, $balance->fresh()->remaining_balance);
        $this->assertSame(LeaveRequest::AUDIT_CANCELLED_FROM_BALANCE, $selected->audits()->firstOrFail()->event);
        Notification::assertSentToTimes($employee, LeaveWorkflowNotification::class, 1);

        $cancelledReport = app(LeaveReportController::class)->index(Request::create(route('cuti.reports.index', ['status' => 'cancelled'])));
        $this->assertContains($selected->id, $cancelledReport->getData()['leaveRequests']->getCollection()->modelKeys());
        $this->actingAs($employee);
        $history = app(LeaveRequestController::class)->index()->getData()['leaveRequests']->getCollection()->modelKeys();
        $this->assertNotContains($selected->id, $history);
        $this->assertContains($existingCancellation->id, $history);
        $this->assertContains($other->id, $history);
        $personalReport = app(LeaveReportController::class)->index(Request::create(route('cuti.reports.index')));
        $this->assertNotContains($selected->id, $personalReport->getData()['leaveRequests']->getCollection()->modelKeys());
    }

    public function test_cancelled_leave_with_stale_pending_approval_cannot_be_processed(): void
    {
        [$employee, $leaveType] = $this->baseData();
        $approver = User::create(['name' => 'Pejabat Persetujuan']);
        $cancelled = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_CANCELLED);
        $active = $this->leaveRequest($employee, $leaveType, null, LeaveRequest::STATUS_SUBMITTED);
        $attributes = ['step_no' => 1, 'role_name' => 'ppk', 'approver_id' => $approver->id, 'status' => 'pending'];
        $staleApproval = $cancelled->approvals()->create($attributes);
        $activeApproval = $active->approvals()->create($attributes);
        $document = $cancelled->documents()->create([
            'document_type' => 'dokumen_pendukung',
            'original_name' => 'dokumen.pdf',
            'file_path' => 'cuti/dokumen.pdf',
        ]);

        $this->actingAs($approver);
        $queue = app(LeaveApprovalController::class)->index()->getData()['approvals'];
        $this->assertSame([$activeApproval->id], $queue->getCollection()->modelKeys());
        $this->get(route('cuti.approval.show', $staleApproval))
            ->assertRedirect(route('cuti.approval.index'))
            ->assertSessionHas('warning', 'Pengajuan cuti sudah dibatalkan.');
        $this->postJson(route('cuti.approval.approve', $staleApproval))->assertStatus(422);
        $this->postJson(route('cuti.approval.verify-document', $staleApproval), [
            'document_id' => $document->id,
            'is_verified' => true,
        ])->assertStatus(409);
        $this->assertFalse($document->fresh()->is_verified);
    }

    public function test_satker_cancellation_clears_manual_number_without_deleting_an_existing_letter(): void
    {
        [$user, $leaveType] = $this->baseData();
        $role = Role::create(['name' => 'satker', 'display_name' => 'Satuan Kerja']);
        $user->roles()->attach($role->id);
        $number = '123/KPA/W25-A/KP5.3/07/2026';
        $leaveRequest = $this->leaveRequest($user, $leaveType, $number, LeaveRequest::STATUS_SUBMITTED);
        $suratKeluar = $this->suratKeluar($number);
        $calendarEvent = SuratKeluarCalendarEvent::create([
            'surat_keluar_id' => $suratKeluar->id,
            'type' => 'cuti',
            'start_date' => '2026-07-28',
        ]);

        $this->documentService()->removeCancelledLetterArtifacts($leaveRequest);

        $this->assertNull($leaveRequest->fresh()->letter_number);
        $this->assertDatabaseHas('surat_keluars', ['id' => $suratKeluar->id, 'nomor_surat' => $number]);
        $this->assertDatabaseMissing('surat_keluar_calendar_events', ['id' => $calendarEvent->id]);
    }

    public function test_cancelled_leave_is_not_returned_by_integrated_calendar(): void
    {
        [$user, $leaveType] = $this->baseData();
        $active = $this->leaveRequest($user, $leaveType, '902/KPTA.W31-A/KP5.3/VII/2026', LeaveRequest::STATUS_APPROVED);
        $cancelled = $this->leaveRequest($user, $leaveType, null, LeaveRequest::STATUS_CANCELLED);
        $user->setRelation('roles', collect());
        $user->setRelation('activeJabatanDelegations', collect());

        $result = (new IntegratedCalendarService())->build($user, [
            'start' => '2026-07-01',
            'end' => '2026-07-31',
            'modules' => ['cuti'],
        ]);
        $eventIds = collect($result['events'])->pluck('id');

        $this->assertTrue($eventIds->contains('cuti-' . $active->id));
        $this->assertFalse($eventIds->contains('cuti-' . $cancelled->id));
    }

    public function test_cancelled_leave_letter_calendar_event_is_not_returned(): void
    {
        [$user, $leaveType] = $this->baseData();
        $role = Role::create(['name' => 'super_admin', 'display_name' => 'Super Admin']);
        $user->roles()->attach($role->id);

        $number = '903/KPTA.W31-A/KP5.3/VII/2026';
        $cancelled = $this->leaveRequest($user, $leaveType, $number, LeaveRequest::STATUS_CANCELLED);
        $cancelled->cancelled_at = now();
        $cancelled->save();
        $suratKeluar = $this->suratKeluar($number);
        $calendarEvent = SuratKeluarCalendarEvent::create([
            'surat_keluar_id' => $suratKeluar->id,
            'type' => 'cuti',
            'start_date' => '2026-07-28',
        ]);

        $result = (new IntegratedCalendarService())->build($user->fresh(), [
            'start' => '2026-07-01',
            'end' => '2026-07-31',
            'modules' => ['cuti'],
        ]);
        $eventIds = collect($result['events'])->pluck('id');

        $this->assertFalse($eventIds->contains('cuti-' . $cancelled->id));
        $this->assertFalse($eventIds->contains('surat-keluar-calendar-' . $calendarEvent->id));
    }

    protected function baseData(): array
    {
        $user = User::create(['name' => 'Pegawai', 'unit_id' => null]);
        $leaveType = LeaveType::create(['code' => 'CT', 'name' => 'Cuti Tahunan']);

        return [$user, $leaveType];
    }

    protected function leaveRequest(User $user, LeaveType $leaveType, $number, $status): LeaveRequest
    {
        return LeaveRequest::create([
            'request_number' => 'CUTI-' . uniqid(),
            'letter_number' => $number,
            'user_id' => $user->id,
            'leave_type_id' => $leaveType->id,
            'status' => $status,
            'start_date' => '2026-07-28',
            'end_date' => '2026-07-30',
            'purpose' => 'Keperluan keluarga',
            'leave_address' => 'Manokwari',
        ]);
    }

    protected function suratKeluar($number): SuratKeluar
    {
        $suratKeluar = new SuratKeluar();
        $suratKeluar->forceFill([
            'nomor_surat' => $number,
            'file_path' => null,
        ]);
        $suratKeluar->save();

        return $suratKeluar;
    }

    protected function documentService(): LeaveDocumentService
    {
        return new LeaveDocumentService(
            Mockery::mock(DocumentQrCodeService::class),
            Mockery::mock(PdfVerificationService::class)
        );
    }
}
