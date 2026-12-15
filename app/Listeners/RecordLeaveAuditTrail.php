<?php

namespace App\Listeners;

use App\Events\LeaveRequestStatusChanged;
use App\Events\LeaveRequestSubmitted;
use App\LeaveAuditTrail;
use App\LeaveRequest;

class RecordLeaveAuditTrail
{
    public function handle($event)
    {
        if ($event instanceof LeaveRequestSubmitted) {
            $note = $event->leaveRequest->wasSubmittedOnBehalf()
                ? 'Cuti diajukan atas nama pegawai dan diverifikasi oleh Admin Kepegawaian.'
                : 'Pengajuan cuti disubmit.';
            $this->createAudit($event->leaveRequest->id, $event->actor->id, 'submitted', null, ['status' => $event->leaveRequest->status], $note);
        }
        if ($event instanceof LeaveRequestStatusChanged
            && !in_array($event->eventName, [LeaveRequestStatusChanged::DATES_UPDATED, LeaveRequest::AUDIT_CANCELLED_FROM_BALANCE], true)) {
            $note = $event->eventName === 'cancelled' ? $event->leaveRequest->cancellation_reason : null;
            $this->createAudit($event->leaveRequest->id, $event->actor->id, $event->eventName, ['status' => $event->oldStatus], ['status' => $event->newStatus], $note);
        }
    }
    protected function createAudit($leaveRequestId, $actorId, $event, $oldValues, $newValues, $note)
    {
        LeaveAuditTrail::create(['leave_request_id' => $leaveRequestId, 'actor_id' => $actorId, 'event' => $event, 'old_values_json' => $oldValues, 'new_values_json' => $newValues, 'note' => $note, 'ip_address' => request() ? request()->ip() : null, 'user_agent' => request() ? request()->userAgent() : null, 'created_at' => now()]);
    }
}
