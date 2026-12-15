<?php

namespace App\Services;

use App\LeaveBalance;
use App\LeaveRequest;
use App\LeaveType;
use App\User;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Optional;
use Illuminate\Validation\ValidationException;

class LeaveBalanceService
{
    protected const ANNUAL_ENTITLEMENT_DAYS = 12;
    protected const ANNUAL_CARRY_FORWARD_MAX_DAYS = 6;
    protected const ANNUAL_LONG_CARRY_FORWARD_MAX_DAYS = 12;

    public function getBalanceSnapshot(User $user, LeaveType $leaveType, $year)
    {
        $year = $year ?: now()->year;

        $balance = $this->ensureBalance($user, $leaveType, $year);

        $snapshot = $balance->toArray();
        $snapshot['carry_forward_by_year'] = $this->annualCarryForwardBreakdown($snapshot, $year);

        return $snapshot;
    }

    public function previewRemainingBalance(User $user, LeaveType $leaveType, int $year): int
    {
        return $this->remainingDays($this->prepareBalance($user, $leaveType, $year));
    }

    public function recordAnnualRecap(User $user, $year, $previousYearCarryForward, $twoYearsAgoCarryForward, $usedDays, User $actor, $unusedTwoConsecutiveYears = false)
    {
        return DB::transaction(function () use ($user, $year, $previousYearCarryForward, $twoYearsAgoCarryForward, $usedDays, $actor, $unusedTwoConsecutiveYears) {
            $year = (int) $year;
            $previousYear = $year - 1;
            $twoYearsAgo = $year - 2;
            $unusedTwoConsecutiveYears = (bool) $unusedTwoConsecutiveYears;

            if ($unusedTwoConsecutiveYears
                && ((int) $previousYearCarryForward < self::ANNUAL_CARRY_FORWARD_MAX_DAYS
                    || (int) $twoYearsAgoCarryForward < self::ANNUAL_CARRY_FORWARD_MAX_DAYS)) {
                throw ValidationException::withMessages([
                    'unused_two_consecutive_years' => 'Hak 24 hari hanya berlaku jika cuti tahunan tidak digunakan sama sekali pada dua tahun sebelumnya.',
                ]);
            }

            $carryForwardByYear = $this->normalizeAnnualCarryForwardByYear(
                $year,
                $previousYearCarryForward,
                $twoYearsAgoCarryForward,
                $unusedTwoConsecutiveYears
            );
            $carryForward = array_sum($carryForwardByYear);
            $leaveType = LeaveType::where('code', LeaveType::CODE_TAHUNAN)
                ->where('requires_balance', true)
                ->firstOrFail();
            $balance = $this->ensureBalance($user, $leaveType, $year);
            $totalBalance = self::ANNUAL_ENTITLEMENT_DAYS + $carryForward;

            if ($carryForward > self::ANNUAL_LONG_CARRY_FORWARD_MAX_DAYS) {
                throw ValidationException::withMessages([
                    'carry_forward_previous_year' => 'Total sisa cuti dari dua tahun sebelumnya maksimal 12 hari.',
                ]);
            }

            if ((int) $usedDays > $totalBalance) {
                throw ValidationException::withMessages([
                    'used_days' => 'Jumlah terpakai tidak boleh melebihi total hak ' . $totalBalance . ' hari.',
                ]);
            }

            $meta = (array) ($balance->meta_json ?: []);
            $meta['annual_recap'] = [
                'manual_carry_forward' => true,
                'carry_forward_by_year' => $carryForwardByYear,
                'unused_two_consecutive_years' => $unusedTwoConsecutiveYears,
                'input_by' => $actor->id,
                'input_at' => now()->toIso8601String(),
            ];

            $balance->entitlement = self::ANNUAL_ENTITLEMENT_DAYS;
            $balance->carry_forward = $carryForward;
            $balance->used_days = (int) $usedDays;
            $balance->meta_json = $meta;

            return $this->recalculateRemaining($balance);
        });
    }

    public function annualCarryForwardBreakdown($balanceData, $year)
    {
        $year = (int) ($year ?: now()->year);
        $previousYear = $year - 1;
        $twoYearsAgo = $year - 2;
        $totalCarryForward = (int) data_get($balanceData, 'carry_forward', 0);
        $meta = data_get($balanceData, 'meta_json', []);

        if (is_string($meta)) {
            $meta = json_decode($meta, true) ?: [];
        }

        $storedBreakdown = (array) data_get($meta, 'annual_recap.carry_forward_by_year', []);
        $unusedTwoConsecutiveYears = (bool) data_get($meta, 'annual_recap.unused_two_consecutive_years', false);
        $breakdown = $this->normalizeAnnualCarryForwardByYear(
            $year,
            $storedBreakdown[(string) $previousYear] ?? $storedBreakdown[$previousYear] ?? 0,
            $storedBreakdown[(string) $twoYearsAgo] ?? $storedBreakdown[$twoYearsAgo] ?? 0,
            $unusedTwoConsecutiveYears
        );

        if (!empty($storedBreakdown)) {
            return $breakdown;
        }

        $recordedTotal = array_sum($breakdown);
        if ($recordedTotal > $totalCarryForward) {
            $overflow = $recordedTotal - $totalCarryForward;
            $fromTwoYearsAgo = min($overflow, $breakdown[$twoYearsAgo]);
            $breakdown[$twoYearsAgo] -= $fromTwoYearsAgo;
            $overflow -= $fromTwoYearsAgo;
            $breakdown[$previousYear] = max(0, $breakdown[$previousYear] - $overflow);
            $recordedTotal = array_sum($breakdown);
        }

        $remaining = max(0, $totalCarryForward - $recordedTotal);

        if ($remaining > 0) {
            $previousCapacity = max(0, self::ANNUAL_CARRY_FORWARD_MAX_DAYS - $breakdown[$previousYear]);
            $fromPreviousYear = min($remaining, $previousCapacity);
            $breakdown[$previousYear] += $fromPreviousYear;
            $remaining -= $fromPreviousYear;
            $breakdown[$twoYearsAgo] += $remaining;
        }

        return $breakdown;
    }

    protected function normalizeAnnualCarryForwardByYear($year, $previousYearCarryForward, $twoYearsAgoCarryForward, $unusedTwoConsecutiveYears = false)
    {
        $year = (int) ($year ?: now()->year);
        $previousYear = $year - 1;
        $twoYearsAgo = $year - 2;
        $previous = min(max((int) $previousYearCarryForward, 0), self::ANNUAL_CARRY_FORWARD_MAX_DAYS);
        $twoYears = min(max((int) $twoYearsAgoCarryForward, 0), self::ANNUAL_CARRY_FORWARD_MAX_DAYS);

        if (!$unusedTwoConsecutiveYears || $previous < self::ANNUAL_CARRY_FORWARD_MAX_DAYS) {
            $twoYears = 0;
        }

        return [
            $previousYear => $previous,
            $twoYearsAgo => $twoYears,
        ];
    }

    public function reserve(LeaveRequest $leaveRequest)
    {
        if (!$leaveRequest->leaveType || !$leaveRequest->leaveType->requires_balance) { return; }
        DB::transaction(function () use ($leaveRequest) {
            $year = $this->yearFromLeaveRequest($leaveRequest);
            $balance = $this->ensureBalance($leaveRequest->user, $leaveRequest->leaveType, $year);
            $days = $leaveRequest->requestedBalanceDays();
            $balance->reserved_days += $days;
            $this->recalculateRemaining($balance);
        });
    }

    public function consume(LeaveRequest $leaveRequest)
    {
        if (!$leaveRequest->leaveType || !$leaveRequest->leaveType->requires_balance) { return; }
        DB::transaction(function () use ($leaveRequest) {
            $balance = LeaveBalance::where('user_id', $leaveRequest->user_id)
                ->where('leave_type_id', $leaveRequest->leave_type_id)
                ->where('year', $this->yearFromLeaveRequest($leaveRequest))
                ->first();
            if (!$balance) { return; }
            $reservedDays = $leaveRequest->requestedBalanceDays();
            $approvedDays = $leaveRequest->approvedBalanceDays();
            $balance->reserved_days = max(0, (int) $balance->reserved_days - $reservedDays);
            $balance->used_days += $approvedDays;
            $this->recalculateRemaining($balance);
        });
    }

    public function validateFinalBalance(LeaveRequest $leaveRequest)
    {
        if (!$leaveRequest->leaveType || !$leaveRequest->leaveType->requires_balance) {
            return;
        }

        $balance = $this->getBalanceSnapshot(
            $leaveRequest->user,
            $leaveRequest->leaveType,
            $this->yearFromLeaveRequest($leaveRequest)
        );
        $availableForThisRequest = (int) ($balance['remaining_balance'] ?? 0)
            + $leaveRequest->requestedBalanceDays();
        $approvedBalanceDays = $leaveRequest->approvedBalanceDays();

        if ($availableForThisRequest < $approvedBalanceDays) {
            throw ValidationException::withMessages([
                'grant_travel_leave' => sprintf(
                    'Cuti perjalanan harus diberikan agar pengajuan ini dapat disetujui. Saldo tersedia untuk pengajuan ini %d hari, sedangkan tanpa cuti perjalanan dibutuhkan %d hari.',
                    $availableForThisRequest,
                    $approvedBalanceDays
                ),
            ]);
        }
    }

    public function restore(LeaveRequest $leaveRequest, bool $wasConsumed = false)
    {
        if (!$leaveRequest->leaveType || !$leaveRequest->leaveType->requires_balance) { return; }
        DB::transaction(function () use ($leaveRequest, $wasConsumed) {
            $balance = LeaveBalance::where('user_id', $leaveRequest->user_id)
                ->where('leave_type_id', $leaveRequest->leave_type_id)
                ->where('year', $this->yearFromLeaveRequest($leaveRequest))
                ->lockForUpdate()
                ->first();
            if (!$balance) { return; }

            if ($wasConsumed) {
                $balance->used_days = max(0, $balance->used_days - $leaveRequest->approvedBalanceDays());
            } else {
                $balance->reserved_days = max(0, $balance->reserved_days - $leaveRequest->requestedBalanceDays());
            }
            $this->recalculateRemaining($balance);
        });
    }

    public function releaseReservation(LeaveBalance $balance, int $days, int $expectedReserved, User $actor, array $requestIds): int
    {
        $cancellationService = app(LeaveCancellationService::class);
        [$released, $cancellations] = DB::transaction(function () use ($balance, $days, $expectedReserved, $actor, $requestIds, $cancellationService) {
            User::whereKey($balance->user_id)->lockForUpdate()->firstOrFail();
            $requests = LeaveRequest::reservingBalance()->where('user_id', $balance->user_id)
                ->where('leave_type_id', $balance->leave_type_id)->whereYear('start_date', $balance->year)
                ->orderBy('id')->lockForUpdate()->get();
            $selected = $requests->whereIn('id', $requestIds)->filter(function (LeaveRequest $leaveRequest) {
                return $leaveRequest->requestedBalanceDays() > 0;
            });
            if ($selected->count() !== count($requestIds)) {
                throw ValidationException::withMessages(['cancel_request_ids' => 'Pilihan pengajuan sudah berubah. Pilih ulang pengajuan aktif yang akan dibatalkan.']);
            }

            $countDays = function (LeaveRequest $leaveRequest) {
                return $leaveRequest->requestedBalanceDays();
            };
            $activeDays = $requests->sum($countDays);
            $selectedDays = $selected->sum($countDays);
            $current = LeaveBalance::lockForUpdate()->findOrFail($balance->id);
            if ($current->reserved_days !== $expectedReserved) {
                throw ValidationException::withMessages([
                    'release_days' => 'Saldo tertahan sudah berubah. Buka kembali formulir untuk melihat jumlah terbaru.',
                ]);
            }

            $available = max(0, $current->reserved_days - $activeDays);
            if ($days < 0 || $days > $available || ($days === 0 && $selected->isEmpty())) {
                throw ValidationException::withMessages([
                    'release_days' => 'Saldo tertahan lepas maksimal ' . $available . ' hari. Pilih pengajuan yang akan dibatalkan untuk melepaskan saldonya.',
                ]);
            }

            $released = $days + min($selectedDays, max(0, $current->reserved_days - ($activeDays - $selectedDays)));
            $cancellations = $selected->map(function (LeaveRequest $leaveRequest) use ($actor, $cancellationService) {
                return $cancellationService->cancelLocked($leaveRequest, $actor, 'Pengajuan dibatalkan saat pengembalian saldo tertahan di Rekap Saldo Cuti.', true);
            });

            $oldValues = $current->only(['reserved_days', 'remaining_balance']);
            $current->reserved_days -= $released;
            $this->recalculateRemaining($current);

            app(ActivityAuditService::class)->log('cuti', 'leave_reservation_released', $current, [
                'subject_type' => 'leave_balance',
                'subject_id' => $current->id,
                'target_user_id' => $current->user_id,
                'old_values_json' => $oldValues,
                'new_values_json' => $current->only(['reserved_days', 'remaining_balance']),
                'metadata_json' => ['cancelled_request_ids' => $selected->modelKeys()],
            ], $actor);

            return [$released, $cancellations];
        }, 3);

        foreach ($cancellations as $cancellation) {
            $cancellationService->finish($cancellation, $actor, true);
        }

        return $released;
    }

    protected function ensureBalance(User $user = null, LeaveType $leaveType, $year)
    {
        return $this->recalculateRemaining($this->prepareBalance($user, $leaveType, $year));
    }

    private function prepareBalance(?User $user, LeaveType $leaveType, $year): LeaveBalance
    {
        if (!$user) {
            throw new \InvalidArgumentException('User wajib tersedia untuk menghitung saldo cuti.');
        }

        $year = (int) ($year ?: now()->year);
        $isAnnual = $leaveType->code === LeaveType::CODE_TAHUNAN;

        $balance = LeaveBalance::firstOrNew([
            'user_id' => $user->id,
            'leave_type_id' => $leaveType->id,
            'year' => $year,
        ]);

        if (!$balance->exists) {
            $balance->opening_balance = 0;
            $balance->entitlement = $isAnnual ? self::ANNUAL_ENTITLEMENT_DAYS : 0;
            $balance->carry_forward = $isAnnual ? $this->resolveAnnualCarryForward($user, $leaveType, $year) : 0;
            $balance->adjustment_plus = 0;
            $balance->adjustment_minus = 0;
            $balance->used_days = 0;
            $balance->reserved_days = 0;
        } elseif ($isAnnual) {
            $balance->entitlement = self::ANNUAL_ENTITLEMENT_DAYS;
            $annualRecap = (array) data_get($balance->meta_json, 'annual_recap', []);
            if (empty($annualRecap['manual_carry_forward'])) {
                $balance->carry_forward = $this->resolveAnnualCarryForward($user, $leaveType, $year);
            } else {
                $breakdown = $this->annualCarryForwardBreakdown($balance->toArray(), $year);
                $balance->carry_forward = array_sum($breakdown);
            }
        }

        return $balance;
    }

    protected function resolveAnnualCarryForward(User $user = null, LeaveType $leaveType, $year)
    {
        if (!$user || $year <= 1) {
            return 0;
        }

        $previousYear = (int) $year - 1;
        $twoYearsAgo = (int) $year - 2;
        $previousBalance = LeaveBalance::where('user_id', $user->id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $previousYear)
            ->first();

        if ($this->hasAnnualLeaveHistory($user, $leaveType, $previousYear)
            && $this->hasAnnualLeaveHistory($user, $leaveType, $twoYearsAgo)
            && $this->annualLeaveUnused($user, $leaveType, $previousYear)
            && $this->annualLeaveUnused($user, $leaveType, $twoYearsAgo)) {
            return self::ANNUAL_LONG_CARRY_FORWARD_MAX_DAYS;
        }

        if (!$previousBalance) {
            return $this->inferAnnualCarryForwardFromRequests($user, $leaveType, $previousYear);
        }

        return min(max((int) $previousBalance->remaining_balance, 0), self::ANNUAL_CARRY_FORWARD_MAX_DAYS);
    }

    protected function hasAnnualLeaveHistory(User $user, LeaveType $leaveType, $year)
    {
        if ($year <= 0) {
            return false;
        }

        if (LeaveBalance::where('user_id', $user->id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $year)
            ->exists()) {
            return true;
        }

        return LeaveRequest::where('user_id', $user->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereYear('start_date', $year)
            ->whereNotIn('status', [
                LeaveRequest::STATUS_DRAFT,
                LeaveRequest::STATUS_REJECTED,
                LeaveRequest::STATUS_CHANGED,
                LeaveRequest::STATUS_DEFERRED,
                LeaveRequest::STATUS_CANCELLED,
            ])
            ->exists();
    }

    protected function annualLeaveUnused(User $user, LeaveType $leaveType, $year)
    {
        if ($year <= 0) {
            return false;
        }

        $balance = LeaveBalance::where('user_id', $user->id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $year)
            ->first();

        if ($balance) {
            return (int) $balance->used_days === 0 && (int) $balance->reserved_days === 0;
        }

        return $this->annualLeaveUsedDaysFromRequests($user, $leaveType, $year) === 0;
    }

    protected function inferAnnualCarryForwardFromRequests(User $user, LeaveType $leaveType, $previousYear)
    {
        if (!$this->hasAnnualLeaveHistory($user, $leaveType, $previousYear)) {
            return 0;
        }

        $usedDays = $this->annualLeaveUsedDaysFromRequests($user, $leaveType, $previousYear);
        $previousRemaining = self::ANNUAL_ENTITLEMENT_DAYS - (int) $usedDays;

        return min(max($previousRemaining, 0), self::ANNUAL_CARRY_FORWARD_MAX_DAYS);
    }

    protected function annualLeaveUsedDaysFromRequests(User $user, LeaveType $leaveType, $year)
    {
        return (int) LeaveRequest::where('user_id', $user->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereYear('start_date', $year)
            ->whereNotIn('status', [
                LeaveRequest::STATUS_DRAFT,
                LeaveRequest::STATUS_REJECTED,
                LeaveRequest::STATUS_CHANGED,
                LeaveRequest::STATUS_DEFERRED,
                LeaveRequest::STATUS_CANCELLED,
            ])
            ->get()
            ->sum(function (LeaveRequest $request) {
                return $request->balanceDaysForCurrentStatus();
            });
    }

    protected function recalculateRemaining(LeaveBalance $balance)
    {
        $balance->remaining_balance = $this->remainingDays($balance);
        $balance->save();

        return $balance;
    }

    private function remainingDays(LeaveBalance $balance): int
    {
        return (int) $balance->opening_balance
            + (int) $balance->entitlement
            + (int) $balance->carry_forward
            + (int) $balance->adjustment_plus
            - (int) $balance->adjustment_minus
            - (int) $balance->used_days
            - (int) $balance->reserved_days;
    }

    protected function yearFromLeaveRequest(LeaveRequest $leaveRequest)
    {
        $date = $this->normalizeDate($leaveRequest->start_date);

        return $date ? $date->year : now()->year;
    }

    protected function normalizeDate($value)
    {
        if ($value instanceof Optional) {
            $value = $value->toDateString() ?: $value->toDateTimeString() ?: null;
        }

        if ($value instanceof Carbon) {
            return $value->copy();
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value);
    }
}
