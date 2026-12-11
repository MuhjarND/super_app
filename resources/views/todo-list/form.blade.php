@php
    $month = $task->period->format('Y-m');
    $selectedYear = substr((string) old('month', $month), 0, 4);
    $selectedRhk = (string) old('rhk_id', $task->todo_rhk_id);
@endphp

<div class="modal-content" data-todo-task-form>
    <div class="modal-header todo-drawer-header">
        <div>
            <h2 class="modal-title h5" id="todoDrawerTitle">{{ $task->exists ? 'Edit Tugas' : 'Tambah Tugas' }}</h2>
            <p class="text-muted small mb-0 mt-1">{{ $task->period->translatedFormat('F Y') }}</p>
        </div>
        <button type="button" class="todo-icon-button" data-dismiss="modal" aria-label="Tutup panel tugas"><i class="fas fa-times" aria-hidden="true"></i></button>
    </div>
    <form class="todo-drawer-form" method="POST" action="{{ $task->exists ? route('todo-list.update', $task->id) : route('todo-list.store') }}">
        @csrf
        @if($task->exists) @method('PUT') @endif
        @include('todo-list.return-fields')
        <div class="modal-body">
            @include('admin._alerts')
            <div class="form-group">
                <label for="taskTitle">Uraian tugas</label>
                <input id="taskTitle" class="form-control" name="title" value="{{ old('title', $task->title) }}" maxlength="500" required>
            </div>
            <div class="form-row">
                <div class="col-sm-6 form-group">
                    <label for="taskMonth">Bulan kerja</label>
                    <input id="taskMonth" class="form-control" type="month" name="month" value="{{ old('month', $month) }}" required>
                </div>
                <div class="col-sm-6 form-group">
                    <label for="taskStatus">Status</label>
                    <select id="taskStatus" class="form-control" name="status" required>
                        @foreach(\App\TodoTask::STATUSES as $value => $label)
                            <option value="{{ $value }}" {{ old('status', $task->status) === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <fieldset class="form-group">
                <legend class="h6 mb-2">Prioritas tugas</legend>
                <div class="todo-priority-picker">
                    @foreach(\App\TodoTask::PRIORITIES as $value => $style)
                        <label style="--priority-bg:{{ $style['background'] }};--priority-fg:{{ $style['text'] }}">
                            <input type="radio" name="priority" value="{{ $value }}" {{ old('priority', $task->priority) === $value ? 'checked' : '' }} required>
                            {{ $style['label'] }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="form-group">
                <label for="taskRhk">RHK SKP</label>
                <div class="input-group">
                    <select id="taskRhk" class="form-control" name="rhk_id" aria-describedby="taskRhkHelp">
                        <option value="">Tanpa RHK (tugas umum)</option>
                        <option value="new" {{ $selectedRhk === 'new' ? 'selected' : '' }}>Tambah RHK baru</option>
                        @foreach($rhks as $rhk)
                            <option value="{{ $rhk->id }}" data-year="{{ $rhk->year }}" {{ $selectedRhk === (string) $rhk->id ? 'selected' : '' }} {{ (string) $rhk->year !== $selectedYear ? 'hidden disabled' : '' }}>{{ $rhk->name }}</option>
                        @endforeach
                    </select>
                    <div class="input-group-append">
                        <button class="btn todo-light" type="button" id="addTaskRhk"><i class="fas fa-plus mr-1" aria-hidden="true"></i> Tambah RHK</button>
                    </div>
                </div>
                <small id="taskRhkHelp" class="form-text text-muted">Daftar RHK mengikuti tahun kerja. RHK baru disimpan bersama tugas.</small>
                <div id="taskRhkFields" class="mt-2" {{ $selectedRhk !== 'new' ? 'hidden' : '' }}>
                    <label for="taskRhkName">RHK baru</label>
                    <input id="taskRhkName" name="rhk_name" class="form-control" maxlength="255" value="{{ old('rhk_name') }}">
                </div>
            </div>
            <div class="form-group">
                <label for="taskUnit">Satuan</label>
                <input id="taskUnit" class="form-control" name="unit" value="{{ old('unit', $task->unit) }}" placeholder="Contoh: Dokumen" maxlength="50" required>
            </div>

            @foreach(['target' => 'Target', 'actual' => 'Realisasi'] as $prefix => $label)
                <fieldset class="todo-form-section">
                    <legend class="w-auto h6 px-2 mb-0">{{ $label }}</legend>
                    @if($prefix === 'actual')
                        <p class="small text-muted mb-2">Isi jumlah hasil pekerjaan. Masukkan mutu setelah mendapat nilai dari pejabat penilai.</p>
                    @endif
                    <div class="form-row">
                        <div class="col-sm-4 form-group mb-sm-0">
                            <label for="{{ $prefix }}Quantity">Jumlah {{ strtolower($label) }}</label>
                            <input id="{{ $prefix }}Quantity" class="form-control" type="number" name="{{ $prefix }}_quantity"
                                step="0.01" min="{{ $prefix === 'target' ? '0.01' : '0' }}" max="9999999999.99"
                                value="{{ old($prefix . '_quantity', $task->{$prefix . '_quantity'}) }}" {{ $prefix === 'target' ? 'required' : '' }}>
                        </div>
                        <div class="col-sm-4 form-group mb-sm-0">
                            <label for="{{ $prefix }}Quality">Mutu {{ strtolower($label) }} (%)</label>
                            <input id="{{ $prefix }}Quality" class="form-control" type="number" name="{{ $prefix }}_quality"
                                step="0.01" min="0" max="100"
                                value="{{ old($prefix . '_quality', $task->{$prefix . '_quality'}) }}" {{ $prefix === 'target' ? 'required' : '' }}>
                        </div>
                        <div class="col-sm-4 form-group mb-0">
                            <label for="{{ $prefix }}Credit">Angka kredit <small class="text-muted">(opsional)</small></label>
                            <input id="{{ $prefix }}Credit" class="form-control" type="number" name="{{ $prefix }}_credit" step="0.01" min="0" max="9999999999.99"
                                value="{{ old($prefix . '_credit', $task->{$prefix . '_credit'}) }}">
                        </div>
                    </div>
                </fieldset>
            @endforeach

            <div class="form-group mb-0">
                <label for="taskNotes">Catatan <small class="text-muted">(opsional)</small></label>
                <textarea id="taskNotes" class="form-control" name="notes" rows="3" maxlength="1000">{{ old('notes', $task->notes) }}</textarea>
            </div>
        </div>
        <div class="modal-footer todo-drawer-footer">
            <button class="btn todo-primary" type="submit">Simpan Tugas</button>
            <button class="btn todo-light" type="button" data-dismiss="modal">Batal</button>
            @if($task->exists)<button class="btn btn-outline-danger ml-auto" form="deleteTodoTask" type="submit">Hapus Tugas</button>@endif
        </div>
    </form>
    @if($task->exists)
        <form id="deleteTodoTask" method="POST" action="{{ route('todo-list.destroy', $task->id) }}" onsubmit="return confirm('Hapus tugas ini dari daftar kerja dan PKP bulan terkait?');">
            @csrf
            @method('DELETE')
            @include('todo-list.return-fields')
        </form>
    @endif
</div>
