<?php

namespace App\Policies;

use App\LeaveRequest;
use App\User;

class LeaveRequestPolicy
{
    public function submitOnBehalf(User $user)
    {
        return $user->canSubmitLeaveOnBehalf();
    }

    public function view(User $user, LeaveRequest $leaveRequest)
    {
        $leaveRequest->loadMissing('user');

        return $user->isSuperAdmin()
            || (int) $leaveRequest->user_id === (int) $user->id
            || ((int) $leaveRequest->created_by === (int) $user->id
                && $leaveRequest->wasSubmittedOnBehalf() && $this->submitOnBehalf($user))
            || $user->isDirectSupervisorOf($leaveRequest->user)
            || $user->canApproveLeave();
    }

    public function update(User $user, LeaveRequest $leaveRequest) { return ((int) $leaveRequest->user_id === (int) $user->id) && in_array($leaveRequest->status, [LeaveRequest::STATUS_DRAFT, LeaveRequest::STATUS_CHANGED, LeaveRequest::STATUS_DEFERRED], true) && !$leaveRequest->isLocked(); }
    public function submit(User $user, LeaveRequest $leaveRequest) { return $this->update($user, $leaveRequest); }
    public function cancel(User $user, LeaveRequest $leaveRequest)
    {
        return $leaveRequest->status !== LeaveRequest::STATUS_CANCELLED
            && ($user->isSuperAdmin() || (((int) $leaveRequest->user_id === (int) $user->id) && in_array($leaveRequest->status, [LeaveRequest::STATUS_DRAFT, LeaveRequest::STATUS_SUBMITTED, LeaveRequest::STATUS_UNDER_REVIEW, LeaveRequest::STATUS_VERIFIED], true) && !$leaveRequest->isLocked()));
    }

    public function cancelFromReport(User $user, LeaveRequest $leaveRequest)
    {
        return $user->canAccessLeaveReports()
            && ($user->isSuperAdmin() || $user->hasRole('admin_kepegawaian'))
            && in_array($leaveRequest->status, [
                LeaveRequest::STATUS_SUBMITTED, LeaveRequest::STATUS_UNDER_REVIEW, LeaveRequest::STATUS_VERIFIED,
                LeaveRequest::STATUS_APPROVED, LeaveRequest::STATUS_COMPLETED,
                LeaveRequest::STATUS_CHANGED, LeaveRequest::STATUS_DEFERRED,
            ], true);
    }

    public function updateReportedDates(User $user, LeaveRequest $leaveRequest): bool
    {
        if ($leaveRequest->status === LeaveRequest::STATUS_CANCELLED) {
            return false;
        }

        return $user->isSuperAdmin()
            || ($leaveRequest->status === LeaveRequest::STATUS_APPROVED
                && $user->hasRole('admin_kepegawaian')
                && $user->canAccessLeaveReports());
    }
}
