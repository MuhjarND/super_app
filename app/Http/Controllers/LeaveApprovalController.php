<?php

namespace App\Http\Controllers;

use App\Events\LeaveRequestStatusChanged;
use App\Http\Requests\ApprovalActionRequest;
use App\Http\Requests\VerifyLeaveDocumentRequest;
use App\LeaveApproval;
use App\LeaveRequest;
use App\LeaveRequestDocument;
use App\Services\LeaveApprovalService;
use App\Services\LeaveExistingRequestSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LeaveApprovalController extends Controller
{
    protected $approvalService;
    protected $existingRequestSync;

    public function __construct(LeaveApprovalService $approvalService, LeaveExistingRequestSyncService $existingRequestSync)
    {
        $this->middleware('auth');
        $this->approvalService = $approvalService;
        $this->existingRequestSync = $existingRequestSync;
    }

    public function index()
    {
        $user = auth()->user();
        abort_unless($user->canAccessLeaveApproval(), 403);
        if (!$this->moduleReady()) { return response()->view('cuti.setup', ['title' => 'Approval Cuti Belum Diaktifkan', 'message' => 'Tabel modul cuti belum dijalankan.']); }
        $approvals = LeaveApproval::with(['leaveRequest.user', 'leaveRequest.leaveType'])
            ->forUncancelledRequests()
            ->where('status', 'pending')
            ->whereIn('approver_id', $user->effectiveAssignmentUserIds())
            ->orderBy('step_no')
            ->paginate(20);
        return view('cuti.approval.index', compact('approvals'));
    }

    public function show(LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        $leaveApproval->load(['leaveRequest.user', 'leaveRequest.leaveType', 'leaveRequest.documents.verifier', 'leaveRequest.approvals.approver', 'leaveRequest.audits.actor']);
        if ($leaveApproval->leaveRequest->status === LeaveRequest::STATUS_CANCELLED) {
            return redirect()->route('cuti.approval.index')->with('warning', 'Pengajuan cuti sudah dibatalkan.');
        }

        return view('cuti.show', ['leaveRequest' => $leaveApproval->leaveRequest, 'leaveApproval' => $leaveApproval]);
    }

    public function approve(ApprovalActionRequest $request, LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        $oldStatus = $leaveApproval->leaveRequest->status;
        $this->approvalService->approve(
            $leaveApproval,
            auth()->user(),
            $request->note,
            null,
            $request->boolean('grant_travel_leave')
        );
        event(new LeaveRequestStatusChanged($leaveApproval->leaveRequest->fresh(), auth()->user(), $oldStatus, $leaveApproval->leaveRequest->fresh()->status, 'approved'));
        return back()->with('success', 'Approval cuti berhasil diproses.');
    }

    public function reject(ApprovalActionRequest $request, LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        $request->validate(['note' => 'required|string|max:2000']);
        $oldStatus = $leaveApproval->leaveRequest->status;
        $this->approvalService->reject($leaveApproval, auth()->user(), $request->note);
        event(new LeaveRequestStatusChanged($leaveApproval->leaveRequest->fresh(), auth()->user(), $oldStatus, $leaveApproval->leaveRequest->fresh()->status, 'rejected'));
        return back()->with('success', 'Pengajuan cuti ditolak.');
    }

    public function change(ApprovalActionRequest $request, LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ], [
            'note.required' => 'Catatan perubahan wajib diisi.',
        ]);
        $oldStatus = $leaveApproval->leaveRequest->status;
        $this->approvalService->requestChange($leaveApproval, auth()->user(), $request->note);
        event(new LeaveRequestStatusChanged($leaveApproval->leaveRequest->fresh(), auth()->user(), $oldStatus, $leaveApproval->leaveRequest->fresh()->status, 'changed'));
        return back()->with('success', 'Pengajuan cuti dikembalikan untuk perubahan.');
    }

    public function defer(ApprovalActionRequest $request, LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ], [
            'note.required' => 'Alasan penangguhan wajib diisi.',
        ]);
        $oldStatus = $leaveApproval->leaveRequest->status;
        $this->approvalService->defer($leaveApproval, auth()->user(), $request->note);
        event(new LeaveRequestStatusChanged($leaveApproval->leaveRequest->fresh(), auth()->user(), $oldStatus, $leaveApproval->leaveRequest->fresh()->status, 'deferred'));
        return back()->with('success', 'Pengajuan cuti ditangguhkan.');
    }

    public function verifyDocument(VerifyLeaveDocumentRequest $request, LeaveApproval $leaveApproval)
    {
        $this->abortUnlessCanAct($leaveApproval);
        DB::transaction(function () use ($request, $leaveApproval) {
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveApproval->leave_request_id);
            abort_if($leaveRequest->status === LeaveRequest::STATUS_CANCELLED, 409, 'Pengajuan cuti sudah dibatalkan.');

            $document = LeaveRequestDocument::where('leave_request_id', $leaveRequest->id)->findOrFail($request->document_id);
            $document->is_verified = (bool) $request->is_verified;
            $document->verification_note = $request->verification_note;
            $document->verified_by = auth()->id();
            $document->verified_at = now();
            $document->save();
        });

        return back()->with('success', 'Verifikasi dokumen cuti diperbarui.');
    }

    protected function abortUnlessCanAct(LeaveApproval $leaveApproval)
    {
        $user = auth()->user();

        abort_unless($user->canAccessLeaveApproval(), 403);
        abort_unless($user->isSuperAdmin() || $user->canActAsAssignedUser($leaveApproval->approver_id), 403);

        if ($leaveApproval->leaveRequest) {
            $this->existingRequestSync->syncRequest($leaveApproval->leaveRequest);
            $leaveApproval->unsetRelation('leaveRequest');
        }
    }

    protected function moduleReady() { return Schema::hasTable('leave_requests') && Schema::hasTable('leave_approvals'); }
}
