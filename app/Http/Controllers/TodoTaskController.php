<?php

namespace App\Http\Controllers;

use App\Rules\GoogleDriveUrl;
use App\TodoTask;
use App\TodoRhk;
use App\Services\TodoPkpWorkbook;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TodoTaskController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(Schema::hasTable('todo_rhks'), 503, 'Todo List belum siap. Jalankan migrasi database terlebih dahulu.');

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        return $this->board($request, $this->period($request));
    }

    public function matrix(Request $request)
    {
        return $this->board($request, $this->period($request));
    }

    public function desktop(Request $request)
    {
        $period = $this->period($request);
        $months = $this->monthRange($request, 3);
        $monthKey = $period->format('Y-m');
        $desktopDisplay = true;
        $widget = $request->boolean('widget');

        return response()->view('todo-list.desktop', compact('period', 'months', 'monthKey', 'desktopDisplay', 'widget')
            + $this->matrixData($period, $months), 200, ['Cache-Control' => 'private, no-store']);
    }

    public function desktopShortcut()
    {
        return response("[InternetShortcut]\r\nURL=" . route('todo-list.desktop') . "\r\n", 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="Matriks Tugas PAPEDA.url"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function board(Request $request, Carbon $period, ?TodoTask $panelTask = null)
    {
        $context = $this->boardContext($request, $period);
        $period = $this->parseMonth($context['month']);
        $months = $context['months'];
        $showList = ($context['view'] ?? null) === 'list';
        $monthlyTasks = $this->tasksInMonths($period)->get();
        $done = $monthlyTasks->where('status', 'done')->count();
        $inProgress = $monthlyTasks->where('status', 'in_progress')->count();
        $urgent = $monthlyTasks->where('priority', 'urgent')->where('status', '!=', 'done')->take(3);
        $tasks = $showList ? $this->tasksInMonths($period)->paginate(25)->appends($context) : null;
        $matrix = $showList ? ['columns' => collect(), 'rows' => collect()] : $this->matrixData($period, $months);

        $rhks = $panelTask ? $this->rhks() : collect();
        $panelLinks = [
            'anchor' => $context['month'],
            'months' => $context['months'],
            'view' => $context['view'] ?? null,
        ];

        return view('todo-list.index', compact(
            'period', 'months', 'tasks', 'showList', 'monthlyTasks',
            'done', 'inProgress', 'urgent', 'panelTask', 'rhks', 'context', 'panelLinks'
        ) + $matrix);
    }

    private function matrixData(Carbon $period, int $months): array
    {
        $columns = collect(range(0, $months - 1))->map(function ($offset) use ($period) {
            return $period->copy()->addMonths($offset);
        });
        $rows = $this->tasksInMonths($period, $months)
            ->get()
            ->groupBy(function (TodoTask $task) {
                return $task->indicator ?: 'Tugas umum';
            })
            ->map(function ($tasks) {
                return $tasks->groupBy('title')->map(function ($sameTitle) {
                    return $sameTitle->groupBy(function (TodoTask $task) {
                        return $task->period->format('Y-m');
                    });
                });
            });

        return compact('columns', 'rows');
    }

    public function create(Request $request)
    {
        $period = $this->period($request);
        $task = new TodoTask([
            'period' => $period->toDateString(), 'status' => 'planned', 'priority' => 'medium',
            'unit' => 'Kegiatan', 'target_quantity' => 1, 'target_quality' => 100,
        ]);

        return $this->taskForm($request, $task);
    }

    public function store(Request $request)
    {
        $task = new TodoTask();
        $task->user_id = $request->user()->id;
        $this->saveTask($request, $task);

        return $this->backToMonth($request, $task, 'Tugas berhasil ditambahkan.');
    }

    public function edit(Request $request, $id)
    {
        $task = $this->tasks()->findOrFail($id);

        return $this->taskForm($request, $task);
    }

    public function update(Request $request, $id)
    {
        $task = $this->tasks()->findOrFail($id);
        $this->saveTask($request, $task);

        return $this->backToMonth($request, $task, 'Tugas berhasil diperbarui.');
    }

    public function destroy(Request $request, $id)
    {
        $task = $this->tasks()->findOrFail($id);
        $task->delete();

        return $this->backToMonth($request, $task, 'Tugas berhasil dihapus.');
    }

    public function printPkp(Request $request, TodoPkpWorkbook $workbook)
    {
        $period = $this->period($request);
        $user = $request->user()->loadMissing('jabatan', 'unit', 'atasanLangsung.jabatan', 'atasanLangsung.atasanLangsung.jabatan');
        $groups = $this->tasksInMonths($period)->whereNotNull('todo_rhk_id')->whereNotNull('actual_quantity')
            ->get()->groupBy('indicator');
        if ($groups->isEmpty()) {
            return redirect()->route('todo-list.index', $this->boardContext($request, $period))
                ->with('error', 'Belum ada tugas dengan RHK dan realisasi pada bulan yang dipilih.');
        }

        return response()->download($workbook->make($user, $period, $groups), 'PKP-Bulanan-' . $period->format('Y-m') . '.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function taskForm(Request $request, TodoTask $task)
    {
        if (!$request->ajax()) {
            return $this->board($request, $task->period, $task);
        }

        return view('todo-list.form', [
            'task' => $task,
            'rhks' => $this->rhks(),
            'context' => $this->boardContext($request, $task->period),
        ]);
    }

    private function rhks()
    {
        return TodoRhk::where('user_id', auth()->id())->orderByDesc('year')->orderBy('name')->get();
    }

    private function saveTask(Request $request, TodoTask $task): void
    {
        $data = $this->validateTask($request);
        DB::transaction(function () use ($data, $task) {
            $year = (int) substr($data['period'], 0, 4);
            $choice = $data['rhk_id'] ?? null;
            $rhk = null;
            if ($choice === 'new') {
                $key = ['user_id' => $task->user_id, 'year' => $year, 'name' => $data['rhk_name']];
                TodoRhk::query()->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
                $rhk = TodoRhk::where($key)->firstOrFail();
            } elseif ($choice !== null) {
                $rhk = TodoRhk::where('user_id', $task->user_id)->where('year', $year)->whereKey($choice)->first();
                if (!$rhk) {
                    throw ValidationException::withMessages(['rhk_id' => 'Pilih RHK milik Anda untuk tahun ' . $year . '.']);
                }
            }

            if ($rhk && array_key_exists('rhk_drive_folder_url', $data) && ($choice !== 'new' || $data['rhk_drive_folder_url'] !== null)) {
                $rhk->update(['drive_folder_url' => $data['rhk_drive_folder_url']]);
            }

            $task->fill($data);
            $task->rhk()->associate($rhk);
            $task->indicator = $rhk ? $rhk->name : '';
            $task->save();
        });
    }

    private function tasks()
    {
        return TodoTask::where('user_id', auth()->id())->orderBy('indicator')->orderBy('title')->orderBy('id');
    }

    private function tasksInMonths(Carbon $period, int $months = 1)
    {
        return $this->tasks()->where('period', '>=', $period->toDateString())
            ->where('period', '<', $period->copy()->addMonths($months)->toDateString());
    }

    private function period(Request $request): Carbon
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now('Asia/Jayapura')->format('Y-m');

        return $this->parseMonth($month);
    }

    private function parseMonth(string $month): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $month, 'Asia/Jayapura');
    }

    private function boardContext(Request $request, Carbon $period): array
    {
        $anchor = $request->input('anchor');
        $parameters = [
            'month' => is_string($anchor) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $anchor) ? $anchor : $period->format('Y-m'),
            'months' => $this->monthRange($request),
        ];
        if ($request->input('view') === 'list') {
            $parameters['view'] = 'list';
        }

        return $parameters;
    }

    private function monthRange(Request $request, int $default = 6): int
    {
        $months = $request->input('months');
        return in_array($months, [3, 6, 12, '3', '6', '12'], true) ? (int) $months : $default;
    }

    private function validateTask(Request $request): array
    {
        $quantity = 'regex:/^\d{1,10}(\.\d{1,2})?$/';
        $quality = 'regex:/^\d{1,3}(\.\d{1,2})?$/';
        $data = $request->validate([
            'month' => 'required|date_format:Y-m',
            'rhk_id' => ['nullable', 'required_with:rhk_drive_folder_url', 'regex:/^(?:new|[1-9][0-9]*)$/'],
            'rhk_name' => 'nullable|required_if:rhk_id,new|string|max:255',
            'rhk_drive_folder_url' => ['bail', 'nullable', 'string', 'max:2048', new GoogleDriveUrl(true)],
            'priority' => ['required', Rule::in(array_keys(TodoTask::PRIORITIES))],
            'title' => 'required|string|max:500',
            'unit' => 'required|string|max:50',
            'target_quantity' => ['required', 'numeric', 'gt:0', $quantity],
            'target_quality' => ['required', 'numeric', 'between:0,100', $quality],
            'target_credit' => ['nullable', 'numeric', $quantity],
            'actual_quantity' => ['nullable', 'required_if:status,done', 'required_with:actual_quality', 'numeric', $quantity],
            'actual_quality' => ['nullable', 'numeric', 'between:0,100', $quality],
            'actual_credit' => ['nullable', 'numeric', $quantity],
            'status' => ['required', Rule::in(array_keys(TodoTask::STATUSES))],
            'notes' => 'nullable|string|max:1000',
        ], [
            'month.date_format' => 'Pilih bulan kerja yang valid.',
            'rhk_id.regex' => 'Pilih RHK yang valid.',
            'rhk_id.required_with' => 'Pilih RHK untuk menyimpan tautan folder eviden.',
            'rhk_name.required_if' => 'Isi nama RHK baru.',
            'actual_quantity.required_if' => 'Isi jumlah realisasi untuk tugas yang selesai.',
            'actual_quantity.required_with' => 'Isi jumlah realisasi jika nilai mutu realisasi diisi.',
        ], [
            'month' => 'bulan kerja', 'rhk_name' => 'RHK SKP', 'title' => 'uraian tugas',
            'unit' => 'satuan', 'target_quantity' => 'jumlah target', 'target_quality' => 'mutu target',
            'target_credit' => 'angka kredit target', 'actual_quantity' => 'jumlah realisasi',
            'actual_quality' => 'mutu realisasi', 'actual_credit' => 'angka kredit realisasi', 'notes' => 'catatan',
            'rhk_drive_folder_url' => 'tautan folder eviden RHK',
        ]);
        $data['period'] = $data['month'] . '-01';
        unset($data['month']);

        return $data;
    }

    private function backToMonth(Request $request, TodoTask $task, string $message)
    {
        $parameters = ['month' => $task->period->format('Y-m')];
        if ($request->filled('anchor')) {
            $parameters = $this->boardContext($request, $task->period);
            $first = $this->parseMonth($parameters['month']);
            $end = $first->copy()->addMonths(isset($parameters['view']) ? 1 : $parameters['months']);
            if ($task->period->lt($first) || $task->period->gte($end)) {
                $parameters['month'] = $task->period->format('Y-m');
            }
        }

        return redirect()->route('todo-list.index', $parameters)->with('success', $message);
    }
}
