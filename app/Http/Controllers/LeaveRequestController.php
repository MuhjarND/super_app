<?php

namespace App\Http\Controllers;

use App\Events\LeaveRequestStatusChanged;
use App\Events\LeaveRequestSubmitted;
use App\LeaveRequestDocument;
use App\Http\Requests\StoreLeaveRequest;
use App\Http\Requests\UpdateLeaveRequest;
use App\LeaveRequest;
use App\LeaveType;
use App\Services\LeaveApprovalService;
use App\Services\LeaveBalanceService;
use App\Services\LeaveDocumentService;
use App\Services\LeaveExistingRequestSyncService;
use App\Services\LeaveValidationService;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    protected $validator;
    protected $approvalService;
    protected $balanceService;
    protected $documentService;
    protected $existingRequestSync;

    public function __construct(LeaveValidationService $validator, LeaveApprovalService $approvalService, LeaveBalanceService $balanceService, LeaveDocumentService $documentService, LeaveExistingRequestSyncService $existingRequestSync)
    {
        $this->middleware('auth');
        $this->validator = $validator;
        $this->approvalService = $approvalService;
        $this->balanceService = $balanceService;
        $this->documentService = $documentService;
        $this->existingRequestSync = $existingRequestSync;
    }

    public function index()
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $visibleUserIds = collect([auth()->id()])
            ->merge(auth()->user()->directSubordinateIds())
            ->unique()
            ->values();
        $leaveRequests = LeaveRequest::with(['user.jabatan', 'leaveType', 'approvals.approver', 'audits.actor', 'documents'])
            ->whereIn('user_id', $visibleUserIds)
            ->latest('id')
            ->paginate(15);
        $leaveTypes = $this->requestableLeaveTypes()->get();
        $balanceYear = (int) request('balance_year', now()->year);
        $leaveBalanceSummaries = $leaveTypes
            ->where('requires_balance', true)
            ->map(function ($leaveType) use ($balanceYear) {
                $balance = $this->balanceService->getBalanceSnapshot(auth()->user(), $leaveType, $balanceYear);
                $carryForwardByYear = (array) ($balance['carry_forward_by_year'] ?? []);
                $previousYear = $balanceYear - 1;
                $twoYearsAgo = $balanceYear - 2;
                $totalBalance = (int) ($balance['opening_balance'] ?? 0)
                    + (int) ($balance['entitlement'] ?? 0)
                    + (int) ($balance['carry_forward'] ?? 0)
                    + (int) ($balance['adjustment_plus'] ?? 0)
                    - (int) ($balance['adjustment_minus'] ?? 0);

                return [
                    'leave_type' => $leaveType,
                    'year' => $balanceYear,
                    'opening_balance' => (int) ($balance['opening_balance'] ?? 0),
                    'entitlement' => (int) ($balance['entitlement'] ?? 0),
                    'carry_forward' => (int) ($balance['carry_forward'] ?? 0),
                    'carry_forward_by_year' => $carryForwardByYear,
                    'carry_forward_previous_year' => (int) ($carryForwardByYear[$previousYear] ?? $carryForwardByYear[(string) $previousYear] ?? 0),
                    'carry_forward_two_years_ago' => (int) ($carryForwardByYear[$twoYearsAgo] ?? $carryForwardByYear[(string) $twoYearsAgo] ?? 0),
                    'adjustment_plus' => (int) ($balance['adjustment_plus'] ?? 0),
                    'adjustment_minus' => (int) ($balance['adjustment_minus'] ?? 0),
                    'used_days' => (int) ($balance['used_days'] ?? 0),
                    'reserved_days' => (int) ($balance['reserved_days'] ?? 0),
                    'remaining_balance' => (int) ($balance['remaining_balance'] ?? 0),
                    'total_balance' => $totalBalance,
                ];
            })
            ->values();

        $actor = auth()->user();
        $representedEmployees = $actor->can('submitOnBehalf', LeaveRequest::class)
            ? $this->representedEmployees($actor)->orderBy('name')->get(['id', 'name', 'nip'])
            : null;

        return view('cuti.index', compact('leaveRequests', 'leaveTypes', 'leaveBalanceSummaries', 'balanceYear', 'representedEmployees'));
    }

    public function create()
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        return redirect()->route('cuti.index', ['open' => 'create']);
    }

    public function store(StoreLeaveRequest $request)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $actor = $request->user();
        $onBehalf = $request->routeIs('cuti.represent.store');
        $leaveRequest = new LeaveRequest([
            'leave_type_id' => $request->leave_type_id,
            'status' => LeaveRequest::STATUS_DRAFT,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'purpose' => $request->purpose,
            'leave_address' => $request->leave_address,
            'is_abroad' => $request->boolean('is_abroad'),
            'abroad_country' => $request->boolean('is_abroad') ? $request->abroad_country : null,
            'travel_leave_requested' => $request->boolean('travel_leave_requested'),
            'travel_leave_days' => $request->boolean('travel_leave_requested') ? (int) $request->input('travel_leave_days', 1) : 0,
            'travel_leave_granted' => false,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        try {
            DB::transaction(function () use ($request, $actor, $onBehalf, $leaveRequest) {
                $employee = $actor;
                if ($onBehalf) {
                    $employee = $this->representedEmployees($actor)->whereKey($request->employee_id)->lockForUpdate()->first();
                    if (!$employee) {
                        throw ValidationException::withMessages(['employee_id' => 'Pilih pegawai internal yang aktif dan dapat diwakili.']);
                    }
                }

                $leaveRequest->fill([
                    'letter_number' => $employee->isSatker() ? trim((string) $request->letter_number) : null,
                    'contact_phone' => $employee->no_hp,
                    'status_asn_snapshot' => $employee->status_asn ?? 'PNS',
                    'unit_snapshot' => optional($employee->unit)->nama,
                    'jabatan_snapshot' => $employee->jabatan_keterangan,
                ]);
                $leaveRequest->user()->associate($employee);
                $leaveRequest->save();
                $leaveRequest->load('leaveType');
                $this->documentService->storeUploadedDocuments($leaveRequest, $request->file('documents', []));
                $this->documentService->storeTravelLeaveProof($leaveRequest, $request->file('travel_leave_proof'));

                if ($onBehalf) {
                    $this->validateAndSubmit($leaveRequest, $actor);
                }
            });
        } catch (\Throwable $exception) {
            if ($leaveRequest->id && ($request->hasFile('documents') || $request->hasFile('travel_leave_proof'))) {
                $disk = Storage::disk('public');
                $disk->delete($disk->files('cuti/documents/' . $leaveRequest->id));
            }
            throw $exception;
        }

        if ($onBehalf) {
            event(new LeaveRequestSubmitted($leaveRequest, $actor));

            return redirect()->route('cuti.show', $leaveRequest)
                ->with('success', 'Cuti atas nama ' . $leaveRequest->user->name . ' berhasil diajukan, terverifikasi Kepegawaian, dan diteruskan ke atasan langsung.');
        }

        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Draft cuti berhasil dibuat.');
    }

    private function representedEmployees(User $actor)
    {
        return User::active()->whereKeyNot($actor->id)
            ->whereDoesntHave('roles', function ($query) {
                $query->where('name', 'satker');
            });
    }

    public function representedBalance(Request $request)
    {
        $this->authorize('submitOnBehalf', LeaveRequest::class);
        abort_unless($this->moduleReady() && Schema::hasTable('leave_balances'), 503);

        $data = $request->validate([
            'employee_id' => 'required|integer|min:1',
            'year' => 'nullable|integer|between:1,9999',
        ]);
        $employee = $this->representedEmployees($request->user())->findOrFail($data['employee_id']);
        $year = (int) ($data['year'] ?? now()->year);
        $balances = $this->requestableLeaveTypes()->where('requires_balance', true)->get()
            ->map(function (LeaveType $leaveType) use ($employee, $year) {
                return [
                    'name' => $leaveType->name,
                    'remaining_days' => $this->balanceService->previewRemainingBalance($employee, $leaveType, $year),
                ];
            });

        return response()->json(['year' => $year, 'balances' => $balances], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function checkBalance(Request $request)
    {
        $this->abortIfUnauthorized();
        abort_unless($this->moduleReady() && Schema::hasTable('leave_balances'), 503);
        if ($request->filled('employee_id')) {
            $this->authorize('submitOnBehalf', LeaveRequest::class);
        }

        $data = $request->validate([
            'employee_id' => 'nullable|integer|min:1',
            'leave_type_id' => 'required|integer',
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'travel_leave_requested' => 'nullable|boolean',
            'travel_leave_days' => 'nullable|required_if:travel_leave_requested,1|integer|min:1|max:365',
        ]);
        $employee = isset($data['employee_id'])
            ? $this->representedEmployees($request->user())->findOrFail($data['employee_id'])
            : $request->user();
        $leaveType = $this->requestableLeaveTypes()->findOrFail($data['leave_type_id']);
        $leaveRequest = new LeaveRequest($data);
        $leaveRequest->setRelation('user', $employee)->setRelation('leaveType', $leaveType);
        $leaveRequest->requested_days = $this->validator->validateRequestedDates($leaveRequest);
        $this->validator->validateRequestedBalance($leaveRequest);

        return response()->noContent(204, ['Cache-Control' => 'private, no-store']);
    }

    private function requestableLeaveTypes()
    {
        return LeaveType::where('status', 'active')
            ->where('code', '!=', LeaveType::CODE_BERSAMA)
            ->orderBy('name');
    }

    public function show(LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('view', $leaveRequest);
        $this->existingRequestSync->syncRequest($leaveRequest);
        $leaveRequest = $leaveRequest->fresh();
        $leaveRequest->load(['leaveType', 'creator', 'documents.verifier', 'approvals.approver', 'audits.actor']);
        return view('cuti.show', compact('leaveRequest'));
    }

    public function edit(LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('update', $leaveRequest);
        return redirect()->route('cuti.index', ['edit' => $leaveRequest->id]);
    }

    public function update(UpdateLeaveRequest $request, LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('update', $leaveRequest);
        $leaveRequest->fill($request->only(['leave_type_id', 'start_date', 'end_date', 'purpose', 'leave_address', 'revision_note']));
        if (auth()->user()->isSatker()) {
            $leaveRequest->letter_number = trim((string) $request->letter_number);
        }
        $leaveRequest->is_abroad = $request->boolean('is_abroad');
        $leaveRequest->abroad_country = $leaveRequest->is_abroad ? $request->abroad_country : null;
        $leaveRequest->travel_leave_requested = $request->boolean('travel_leave_requested');
        $leaveRequest->travel_leave_days = $leaveRequest->travel_leave_requested
            ? (int) $request->input('travel_leave_days', 1)
            : 0;
        $leaveRequest->travel_leave_granted = false;
        $leaveRequest->contact_phone = auth()->user()->no_hp;
        $leaveRequest->updated_by = auth()->id();
        $leaveRequest->save();
        $leaveRequest->load('leaveType');
        $this->documentService->storeUploadedDocuments($leaveRequest, $request->file('documents', []));
        $this->documentService->storeTravelLeaveProof($leaveRequest, $request->file('travel_leave_proof'));
        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Draft cuti diperbarui.');
    }

    public function submit(Request $request, LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('submit', $leaveRequest);
        DB::transaction(function () use ($leaveRequest) {
            User::whereKey($leaveRequest->user_id)->lockForUpdate()->firstOrFail();
            $current = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            $this->authorize('submit', $current);
            $this->validateAndSubmit($current);
        });
        $leaveRequest->refresh();
        event(new LeaveRequestSubmitted($leaveRequest, auth()->user()));
        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Pengajuan cuti berhasil disubmit.');
    }

    private function validateAndSubmit(LeaveRequest $leaveRequest, ?User $representative = null): void
    {
        $leaveRequest->loadMissing(['user', 'leaveType']);
        $this->validator->validateForSubmit($leaveRequest);
        $this->approvalService->submit($leaveRequest, $representative);
    }

    public function cancel(LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->cancelRequest($leaveRequest, 'cancel');

        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Pengajuan cuti dibatalkan.');
    }

    public function cancelFromReport(Request $request, LeaveRequest $leaveRequest)
    {
        $this->authorize('cancelFromReport', $leaveRequest);
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }

        $validated = $request->validate([
            'cancellation_reason' => 'required|string|max:500',
        ], [
            'cancellation_reason.required' => 'Alasan pembatalan wajib diisi.',
            'cancellation_reason.string' => 'Alasan pembatalan harus berupa teks.',
            'cancellation_reason.max' => 'Alasan pembatalan maksimal 500 karakter.',
        ]);

        $this->cancelRequest($leaveRequest, 'cancelFromReport', $validated['cancellation_reason']);

        return redirect()->route('cuti.reports.index', ['status' => LeaveRequest::STATUS_CANCELLED])
            ->with('success', 'Pengajuan cuti pegawai berhasil dibatalkan.');
    }

    private function cancelRequest(LeaveRequest $leaveRequest, string $ability, ?string $reason = null): void
    {
        [$leaveRequest, $oldStatus, $filePaths] = DB::transaction(function () use ($leaveRequest, $ability, $reason) {
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            $this->authorize($ability, $leaveRequest);
            $oldStatus = $leaveRequest->status;
            $leaveRequest->status = LeaveRequest::STATUS_CANCELLED;
            $leaveRequest->cancelled_at = now();
            $leaveRequest->updated_by = auth()->id();
            if ($reason !== null) {
                $leaveRequest->cancellation_reason = $reason;
            }
            $leaveRequest->save();

            if (in_array($oldStatus, [LeaveRequest::STATUS_SUBMITTED, LeaveRequest::STATUS_UNDER_REVIEW, LeaveRequest::STATUS_VERIFIED], true)) {
                $this->balanceService->restore($leaveRequest);
            } elseif (in_array($oldStatus, [LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_COMPLETED], true)) {
                $this->balanceService->restore($leaveRequest, true);
            }

            $leaveRequest->approvals()->whereIn('status', ['pending', 'waiting'])->update([
                'status' => 'cancelled',
                'action' => 'cancelled',
                'acted_at' => $leaveRequest->cancelled_at,
            ]);

            return [$leaveRequest, $oldStatus, $this->documentService->removeCancelledLetterArtifacts($leaveRequest)];
        });

        if ($filePaths && !Storage::disk('public')->delete($filePaths)) {
            Log::warning('File surat cuti yang dibatalkan gagal dihapus.', ['leave_request_id' => $leaveRequest->id]);
        }
        event(new LeaveRequestStatusChanged($leaveRequest, auth()->user(), $oldStatus, $leaveRequest->status, 'cancelled'));
    }

    public function requestRevision(LeaveRequest $leaveRequest, Request $request)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        DB::transaction(function () use ($leaveRequest, $request) {
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            $this->authorize('update', $leaveRequest);
            $leaveRequest->status = LeaveRequest::STATUS_DRAFT;
            $leaveRequest->revision_number = (int) $leaveRequest->revision_number + 1;
            $leaveRequest->revision_note = $request->input('revision_note');
            $leaveRequest->updated_by = auth()->id();
            $leaveRequest->save();
        });
        return redirect()->route('cuti.index', ['edit' => $leaveRequest->id])->with('success', 'Pengajuan dibuka untuk revisi.');
    }

    public function surat(LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('view', $leaveRequest);

        return $this->documentService->streamDecisionLetter($leaveRequest);
    }

    public function document(LeaveRequest $leaveRequest, LeaveRequestDocument $document)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('view', $leaveRequest);
        abort_unless((int) $document->leave_request_id === (int) $leaveRequest->id, 404);
        abort_unless(Storage::disk('public')->exists($document->file_path), 404);

        return response()->file(Storage::disk('public')->path($document->file_path));
    }

    protected function abortIfUnauthorized() { abort_unless(auth()->check() && auth()->user()->canAccessLeaveModule(), 403); }
    protected function moduleReady() { return Schema::hasTable('leave_requests') && Schema::hasTable('leave_types'); }
    protected function setupResponse($title) { return response()->view('cuti.setup', ['title' => $title, 'message' => 'Schema dan data referensi cuti sudah disiapkan di kode, tetapi belum dijalankan pada database.']); }
}
