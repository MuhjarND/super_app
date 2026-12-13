<?php

namespace App\Events;

use App\LeaveRequest;
use App\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LeaveRequestStatusChanged
{
    use Dispatchable, SerializesModels;

    public const DATES_UPDATED = 'dates_updated';

    public $leaveRequest;
    public $actor;
    public $oldStatus;
    public $newStatus;
    public $eventName;
    public $note;

    public function __construct(LeaveRequest $leaveRequest, User $actor, $oldStatus, $newStatus, $eventName, ?string $note = null)
    {
        $this->leaveRequest = $leaveRequest;
        $this->actor = $actor;
        $this->oldStatus = $oldStatus;
        $this->newStatus = $newStatus;
        $this->eventName = $eventName;
        $this->note = $note;
    }
}
