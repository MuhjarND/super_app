<?php

namespace App\Http\Controllers;

use App\LeaveHoliday;
use App\LeaveType;
use App\Services\LeaveExistingRequestSyncService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeaveHolidayManagementController extends Controller
{
    protected $existingRequestSync;

    public function __construct(LeaveExistingRequestSyncService $existingRequestSync)
    {
        $this->middleware('auth');
        $this->existingRequestSync = $existingRequestSync;
    }

    public function index(Request $request)
    {
        $this->abortIfUnauthorized();
        $this->ensureReady();

        $firstDayIds = LeaveHoliday::selectRaw('MIN(id)')->whereNotNull('range_key')->groupBy('range_key');
        $lastDay = DB::table('leave_holidays as range_days')->selectRaw('MAX(range_days.holiday_date)')
            ->whereColumn('range_days.range_key', 'leave_holidays.range_key');
        $query = LeaveHoliday::select('leave_holidays.*')->selectSub($lastDay, 'range_end_date')
            ->where(function ($representatives) use ($firstDayIds) {
                $representatives->whereNull('range_key')->orWhereIn('id', $firstDayIds);
            });

        if ($request->filled('year')) {
            $year = (int) $request->year;
            $rangesInYear = LeaveHoliday::select('range_key')->whereNotNull('range_key')->whereYear('holiday_date', $year);
            $query->where(function ($dates) use ($year, $rangesInYear) {
                $dates->whereYear('holiday_date', $year)->orWhereIn('range_key', $rangesInYear);
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where('name', 'like', "%{$search}%");
        }

        $holidays = $query->orderBy('holiday_date')->paginate(15)->appends($request->query());
        $leaveTypes = LeaveType::orderBy('name')->get();
        $filters = $request->only(['year', 'category', 'search']);

        return view('cuti.master.holidays.index', compact('holidays', 'leaveTypes', 'filters'));
    }

    public function store(Request $request)
    {
        $this->abortIfUnauthorized();
        $this->ensureReady();

        $updatedRequests = $this->saveDates($request);

        return redirect()->route('cuti.master.holidays.index')->with('success', $this->successMessage('ditambahkan', $updatedRequests));
    }

    public function update(Request $request, LeaveHoliday $leaveHoliday)
    {
        $this->abortIfUnauthorized();
        $this->ensureReady();

        $updatedRequests = $this->saveDates($request, $leaveHoliday);

        return redirect()->route('cuti.master.holidays.index')->with('success', $this->successMessage('diperbarui', $updatedRequests));
    }

    public function destroy(LeaveHoliday $leaveHoliday)
    {
        $this->abortIfUnauthorized();
        $this->ensureReady();

        $updatedRequests = DB::transaction(function () use ($leaveHoliday) {
            $current = LeaveHoliday::lockForUpdate()->findOrFail($leaveHoliday->id);
            $group = $this->holidayGroup($current);
            $period = $this->lockedPeriod($group);
            $group->delete();

            return $this->existingRequestSync->syncOverlappingPeriods([$period]);
        }, 3);

        return redirect()->route('cuti.master.holidays.index')->with('success', $this->successMessage('dihapus', $updatedRequests));
    }

    private function saveDates(Request $request, ?LeaveHoliday $holiday = null): int
    {
        $data = $this->validatedData($request);
        $period = $request->validate([
            'holiday_end_date' => 'nullable|date|after_or_equal:holiday_date',
        ], [
            'holiday_end_date.date' => 'Tanggal selesai harus berupa tanggal yang valid.',
            'holiday_end_date.after_or_equal' => 'Tanggal selesai harus sama dengan atau setelah tanggal mulai.',
        ]);
        $startDate = Carbon::parse($data['holiday_date'])->toDateString();
        $data['holiday_date'] = $startDate;
        $endDate = Carbon::parse($period['holiday_end_date'] ?? $startDate)->toDateString();

        try {
            return DB::transaction(function () use ($data, $startDate, $endDate, $holiday) {
                $periods = [[$startDate, $endDate]];
                $current = $holiday ? LeaveHoliday::lockForUpdate()->findOrFail($holiday->id) : null;
                $data['range_key'] = optional($current)->range_key ?? ($startDate !== $endDate ? (string) Str::uuid() : null);

                if ($current) {
                    $group = $this->holidayGroup($current);
                    $periods[] = $this->lockedPeriod($group);
                    $group->where('id', '!=', $current->id)->delete();
                    $current->update($data);
                }

                foreach (CarbonPeriod::create($startDate, $endDate) as $date) {
                    $day = $date->toDateString();
                    if ($current && $day === $startDate) {
                        continue;
                    }
                    $data['holiday_date'] = $day;
                    LeaveHoliday::create($data);
                }

                return $this->existingRequestSync->syncOverlappingPeriods($periods);
            }, 3);
        } catch (QueryException $exception) {
            if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw $exception;
            }

            $conflicts = LeaveHoliday::whereDate('holiday_date', '>=', $startDate)->whereDate('holiday_date', '<=', $endDate);
            if ($holiday && ($current = $holiday->fresh())) {
                $conflicts->whereNotIn('id', $this->holidayGroup($current)->select('id'));
            }
            $existing = $conflicts->orderBy('holiday_date')->first();
            if (!$existing) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'holiday_date' => 'Tanggal ' . $existing->holiday_date->format('d-m-Y') . ' sudah terdaftar. Periksa kembali rentang tanggal.',
            ]);
        }
    }

    private function holidayGroup(LeaveHoliday $holiday): Builder
    {
        return $holiday->range_key
            ? LeaveHoliday::where('range_key', $holiday->range_key)
            : LeaveHoliday::whereKey($holiday->id);
    }

    private function lockedPeriod(Builder $group): array
    {
        $dates = (clone $group)->orderBy('holiday_date')->lockForUpdate()->get(['holiday_date']);

        return [$dates->first()->holiday_date->toDateString(), $dates->last()->holiday_date->toDateString()];
    }

    protected function validatedData(Request $request)
    {
        $data = $request->validate([
            'holiday_date' => 'required|date',
            'name' => 'required|string|max:255',
            'category' => 'required|in:libur_nasional,cuti_bersama,internal',
            'leave_type_id' => 'nullable|exists:leave_types,id',
            'deduction_days' => 'nullable|integer|min:0',
            'impacts_balance' => 'nullable',
            'is_national_holiday' => 'nullable',
            'is_collective_leave' => 'nullable',
            'is_active' => 'nullable',
        ]);

        return [
            'holiday_date' => $data['holiday_date'],
            'name' => $data['name'],
            'category' => $data['category'],
            'leave_type_id' => $data['leave_type_id'] ?? null,
            'deduction_days' => $data['deduction_days'] ?? 0,
            'impacts_balance' => $request->has('impacts_balance'),
            'is_national_holiday' => $request->has('is_national_holiday'),
            'is_collective_leave' => $request->has('is_collective_leave'),
            'is_active' => $request->has('is_active'),
        ];
    }

    protected function abortIfUnauthorized()
    {
        abort_unless(auth()->check() && auth()->user()->canManageLeaveMasterData(), 403);
    }

    protected function ensureReady()
    {
        abort_unless(Schema::hasTable('leave_holidays'), 404);
        abort_unless(Schema::hasColumn('leave_holidays', 'range_key'), 503, 'Migrasi untuk rentang Cuti Bersama belum dijalankan.');
    }

    protected function successMessage($action, $updatedRequests)
    {
        $message = 'Data cuti bersama/libur berhasil ' . $action . '.';

        if ($updatedRequests > 0) {
            $message .= ' ' . $updatedRequests . ' pengajuan cuti lama telah disinkronkan.';
        }

        return $message;
    }
}
