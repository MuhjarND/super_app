<?php

namespace App;

use App\Services\LeaveDateService;
use Illuminate\Database\Eloquent\Model;

class LeaveRequest extends Model
{
    protected $fillable = ['request_number','letter_number','user_id','leave_type_id','delegate_approval_id','status_asn_snapshot','unit_snapshot','jabatan_snapshot','approver_chain_snapshot','start_date','end_date','requested_days','approved_days','workday_count','purpose','leave_address','is_abroad','abroad_country','travel_leave_requested','travel_leave_days','travel_leave_granted','contact_phone','needs_document_verification','needs_ppk_approval','is_deferred','deferred_reason','revision_number','revision_note','status','submitted_at','applicant_signature_path','applicant_signature_mime','applicant_signature_size','verified_at','approved_at','rejected_at','cancelled_at','completed_at','locked_at','created_by','updated_by'];
    protected $casts = ['approver_chain_snapshot' => 'array','start_date' => 'date','end_date' => 'date','requested_days' => 'integer','approved_days' => 'integer','workday_count' => 'integer','is_abroad' => 'boolean','travel_leave_requested' => 'boolean','travel_leave_days' => 'integer','travel_leave_granted' => 'boolean','needs_document_verification' => 'boolean','needs_ppk_approval' => 'boolean','is_deferred' => 'boolean','revision_number' => 'integer','submitted_at' => 'datetime','applicant_signature_size' => 'integer','verified_at' => 'datetime','approved_at' => 'datetime','rejected_at' => 'datetime','cancelled_at' => 'datetime','completed_at' => 'datetime','locked_at' => 'datetime'];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_UNDER_REVIEW = 'under_review';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_CHANGED = 'changed';
    public const STATUS_DEFERRED = 'deferred';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_COMPLETED = 'completed';
    public const AUDIT_CANCELLED_FROM_BALANCE = 'cancelled_from_balance';
    public const BALANCE_RESERVING_STATUSES = [self::STATUS_SUBMITTED, self::STATUS_UNDER_REVIEW, self::STATUS_VERIFIED];

    public function scopeReservingBalance($query)
    {
        return $query->whereIn('status', self::BALANCE_RESERVING_STATUSES);
    }

    public function scopeVisibleInEmployeeHistory($query)
    {
        return $query->whereDoesntHave('audits', function ($audits) {
            $audits->where('event', self::AUDIT_CANCELLED_FROM_BALANCE);
        });
    }

    public function user() { return $this->belongsTo(User::class); }
    public function leaveType() { return $this->belongsTo(LeaveType::class); }
    public function documents() { return $this->hasMany(LeaveRequestDocument::class); }
    public function approvals() { return $this->hasMany(LeaveApproval::class)->orderBy('step_no'); }
    public function audits() { return $this->hasMany(LeaveAuditTrail::class)->orderByDesc('id'); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    public function wasSubmittedOnBehalf(): bool
    {
        return (bool) ($this->approver_chain_snapshot[0]['submitted_on_behalf'] ?? false);
    }

    public function updater() { return $this->belongsTo(User::class, 'updated_by'); }
    public function delegateApproval() { return $this->belongsTo(User::class, 'delegate_approval_id'); }
    public function suratKeluar() { return $this->hasOne(SuratKeluar::class, 'nomor_surat', 'letter_number'); }
    public function isLocked() { return !is_null($this->locked_at); }
    public function getStatusLabelAttribute() { $map = [self::STATUS_DRAFT=>'Draft',self::STATUS_SUBMITTED=>'Diajukan',self::STATUS_UNDER_REVIEW=>'Ditinjau',self::STATUS_VERIFIED=>'Terverifikasi',self::STATUS_APPROVED=>'Disetujui',self::STATUS_REJECTED=>'Ditolak',self::STATUS_CHANGED=>'Perubahan',self::STATUS_DEFERRED=>'Ditangguhkan',self::STATUS_CANCELLED=>'Dibatalkan',self::STATUS_COMPLETED=>'Selesai']; return $map[$this->status] ?? ucfirst((string) $this->status); }
    public function getStatusBadgeAttribute() { $map = [self::STATUS_DRAFT=>['secondary','Draft'],self::STATUS_SUBMITTED=>['info','Diajukan'],self::STATUS_UNDER_REVIEW=>['warning','Ditinjau'],self::STATUS_VERIFIED=>['primary','Terverifikasi'],self::STATUS_APPROVED=>['success','Disetujui'],self::STATUS_REJECTED=>['danger','Ditolak'],self::STATUS_CHANGED=>['info','Perubahan'],self::STATUS_DEFERRED=>['warning','Ditangguhkan'],self::STATUS_CANCELLED=>['dark','Dibatalkan'],self::STATUS_COMPLETED=>['success','Selesai']]; $status = $map[$this->status] ?? ['secondary', ucfirst((string) $this->status)]; return '<span class="badge badge-' . $status[0] . ' app-status-badge">' . $status[1] . '</span>'; }
    public function getDisplayNumberAttribute() { return $this->letter_number ?: ($this->request_number ?: 'Draft belum bernomor'); }

    public function regularLeaveDays()
    {
        return (int) ($this->requested_days ?: $this->workday_count ?: 0);
    }

    /**
     * Data lama belum memiliki travel_leave_days, sehingga tetap dibaca
     * sebagai 1 hari agar perhitungan historis tidak berubah.
     */
    public function requestedTravelLeaveDays()
    {
        return $this->travel_leave_requested
            ? max(1, (int) ($this->travel_leave_days ?: 1))
            : 0;
    }

    public function approvedTravelLeaveDays()
    {
        return $this->travel_leave_granted
            ? $this->requestedTravelLeaveDays()
            : 0;
    }

    public function requestedBalanceDays()
    {
        return max(0, $this->regularLeaveDays() - $this->requestedTravelLeaveDays());
    }

    public function approvedBalanceDays()
    {
        return max(0, $this->regularLeaveDays() - $this->approvedTravelLeaveDays());
    }

    public function requestedTotalDays()
    {
        return $this->regularLeaveDays();
    }

    public function approvedTotalDays()
    {
        return $this->regularLeaveDays();
    }

    public function showsTravelLeaveInDocument()
    {
        return $this->documentTravelLeaveDays() > 0;
    }

    public function documentTravelLeaveDays(): int
    {
        if (in_array($this->status, [self::STATUS_APPROVED, self::STATUS_COMPLETED], true)) {
            return $this->approvedTravelLeaveDays();
        }

        if (in_array($this->status, [self::STATUS_REJECTED, self::STATUS_CANCELLED], true)) {
            return 0;
        }

        return $this->requestedTravelLeaveDays();
    }

    public function documentLeaveBalanceDays()
    {
        return max(0, $this->regularLeaveDays() - $this->documentTravelLeaveDays());
    }

    public function balanceDaysForCurrentStatus()
    {
        if (in_array($this->status, [self::STATUS_APPROVED, self::STATUS_COMPLETED], true)) {
            return $this->approvedBalanceDays();
        }

        if (in_array($this->status, self::BALANCE_RESERVING_STATUSES, true)) {
            return $this->requestedBalanceDays();
        }

        return $this->regularLeaveDays();
    }

    public function getPeriodLabelAttribute()
    {
        $leaveType = $this->relationLoaded('leaveType')
            ? $this->getRelation('leaveType')
            : $this->leaveType()->first();

        return app(LeaveDateService::class)->formatEffectiveDates(
            $this->start_date,
            $this->end_date,
            $leaveType
        );
    }
}
