<?php

namespace App\Services;

use App\Events\LeaveRequestStatusChanged;
use App\LeaveRequest;
use App\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class LeaveCancellationService
{
    public function cancelLocked(LeaveRequest $leaveRequest, User $actor, ?string $reason = null, bool $fromBalance = false): array
    {
        $oldStatus = $leaveRequest->status;
        $leaveRequest->status = LeaveRequest::STATUS_CANCELLED;
        $leaveRequest->cancelled_at = now();
        $leaveRequest->updated_by = $actor->id;
        if ($reason !== null) {
            $leaveRequest->cancellation_reason = $reason;
        }
        $leaveRequest->save();

        $leaveRequest->approvals()->whereIn('status', ['pending', 'waiting'])->update([
            'status' => 'cancelled',
            'action' => 'cancelled',
            'acted_at' => $leaveRequest->cancelled_at,
        ]);

        if ($fromBalance) {
            $leaveRequest->audits()->create([
                'actor_id' => $actor->id,
                'event' => LeaveRequest::AUDIT_CANCELLED_FROM_BALANCE,
                'old_values_json' => ['status' => $oldStatus],
                'new_values_json' => ['status' => $leaveRequest->status],
                'note' => $reason,
                'created_at' => $leaveRequest->cancelled_at,
            ]);
        }

        return [$leaveRequest, $oldStatus, app(LeaveDocumentService::class)->removeCancelledLetterArtifacts($leaveRequest)];
    }

    public function finish(array $cancellation, User $actor, bool $fromBalance = false): void
    {
        [$leaveRequest, $oldStatus, $filePaths] = $cancellation;
        if ($filePaths && !Storage::disk('public')->delete($filePaths)) {
            Log::warning('File surat cuti yang dibatalkan gagal dihapus.', ['leave_request_id' => $leaveRequest->id]);
        }

        event(new LeaveRequestStatusChanged(
            $leaveRequest,
            $actor,
            $oldStatus,
            $leaveRequest->status,
            $fromBalance ? LeaveRequest::AUDIT_CANCELLED_FROM_BALANCE : 'cancelled'
        ));
    }
}
