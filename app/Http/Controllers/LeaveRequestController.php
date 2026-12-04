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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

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
        $leaveTypes = LeaveType::where('status', 'active')
            ->where('code', '!=', LeaveType::CODE_BERSAMA)
            ->orderBy('name')
            ->get();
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

        return view('cuti.index', compact('leaveRequests', 'leaveTypes', 'leaveBalanceSummaries', 'balanceYear'));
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
        $isSatker = auth()->user()->isSatker();
        $leaveRequest = LeaveRequest::create([
            'letter_number' => $isSatker ? trim((string) $request->letter_number) : null,
            'user_id' => auth()->id(),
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
            'contact_phone' => auth()->user()->no_hp,
            'status_asn_snapshot' => auth()->user()->status_asn ?? 'PNS',
            'unit_snapshot' => optional(auth()->user()->unit)->nama,
            'jabatan_snapshot' => auth()->user()->jabatan_keterangan,
            'created_by' => auth()->id(),
            'updated_by' => auth()->id(),
        ]);
        $leaveRequest->load('leaveType');
        $this->documentService->storeUploadedDocuments($leaveRequest, $request->file('documents', []));
        $this->documentService->storeTravelLeaveProof($leaveRequest, $request->file('travel_leave_proof'));
        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Draft cuti berhasil dibuat.');
    }

    public function show(LeaveRequest $leaveRequest)
    {
        $this->abortIfUnauthorized();
        if (!$this->moduleReady()) { return $this->setupResponse('Modul Cuti Belum Diaktifkan'); }
        $this->authorize('view', $leaveRequest);
        $this->existingRequestSync->syncRequest($leaveRequest);
        $leaveRequest = $leaveRequest->fresh();
        $leaveRequest->load(['leaveType', 'documents.verifier', 'approvals.approver', 'audits.actor']);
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
        $leaveRequest->load(['user', 'leaveType', 'documents']);
        $this->validator->validateForSubmit($leaveRequest);
        $leaveRequest->approved_days = $leaveRequest->requestedTotalDays();
        $leaveRequest->save();
        $this->approvalService->submit($leaveRequest);
        event(new LeaveRequestSubmitted($leaveRequest, auth()->user()));
        return redirect()->route('cuti.show', $leaveRequest)->with('success', 'Pengajuan cuti berhasil disubmit.');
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

        return back()->with('success', 'Pengajuan cuti pegawai berhasil dibatalkan.');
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
