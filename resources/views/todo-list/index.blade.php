@extends('layouts.app')

@section('title', 'Todo List')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/todo-list.css') }}?v=6">
@endpush

@section('content')
@unless($panelTask) @include('admin._alerts') @endunless
@php
    $monthName = $period->translatedFormat('F Y');
    $monthKey = $period->format('Y-m');
    $total = $monthlyTasks->count();
    $progress = $total ? (int) round($done * 100 / $total) : 0;
    $plannerUrl = route('todo-list.index', ['month' => $monthKey, 'months' => $months]);
    $listUrl = route('todo-list.index', ['month' => $monthKey, 'months' => $months, 'view' => 'list']);
    $addUrl = route('todo-list.create', ['month' => $monthKey] + $panelLinks);
@endphp

<div class="todo-planner">
    <header class="todo-heading">
        <div>
            <h1>Todo List</h1>
            <p>{{ $showList ? $monthName : $monthName . ' – ' . $columns->last()->translatedFormat('F Y') }}</p>
        </div>
        <a class="btn todo-primary" href="{{ $addUrl }}" data-todo-panel><i class="fas fa-plus mr-1" aria-hidden="true"></i> Tambah Tugas</a>
    </header>

    <div class="todo-toolbar">
        <nav class="todo-tabs" aria-label="Tampilan Todo List">
            <a href="{{ $plannerUrl }}" @unless($showList) aria-current="page" @endunless>Matriks Bulanan</a>
            <a href="{{ $listUrl }}" @if($showList) aria-current="page" @endif>Daftar Tugas</a>
        </nav>
        <div class="todo-toolbar-actions">
            <a class="btn todo-light" href="{{ route('todo-list.desktop', ['month' => $monthKey, 'months' => $months]) }}" target="_blank" rel="noopener">
                <i class="fas fa-desktop mr-1" aria-hidden="true"></i> Matriks Desktop<span class="sr-only"> (tab baru)</span>
            </a>
            <button class="btn todo-export" type="submit" form="todoFilters" formaction="{{ route('todo-list.pkp') }}"><i class="far fa-file-excel mr-1" aria-hidden="true"></i> Unduh PKP Excel</button>
        </div>
    </div>

    <div class="todo-grid">
        <section class="todo-card todo-board" aria-labelledby="todoBoardTitle">
            <div class="todo-board-header">
                <h2 id="todoBoardTitle">{{ $showList ? 'Tugas Bulan Ini' : 'Jadwal Tugas' }}</h2>
                <form method="GET" action="{{ route('todo-list.index') }}" class="todo-filters" id="todoFilters">
                    @if($showList)
                        <input type="hidden" name="view" value="list">
                        <input type="hidden" name="months" value="{{ $months }}">
                    @else
                        <label class="sr-only" for="todoMonths">Rentang</label>
                        <select class="form-control form-control-sm" name="months" id="todoMonths">
                            @foreach([3, 6, 12] as $option)
                                <option value="{{ $option }}" {{ $months === $option ? 'selected' : '' }}>{{ $option }} bulan</option>
                            @endforeach
                        </select>
                    @endif
                    <label class="sr-only" for="todoMonth">Bulan kerja</label>
                    <input type="month" class="form-control form-control-sm" id="todoMonth" name="month" value="{{ $monthKey }}" required>
                    <button class="btn todo-light btn-sm" type="submit">Tampilkan</button>
                </form>
            </div>
            @include($showList ? 'todo-list.list' : 'todo-list.matrix')
            @unless($showList)
                <ul class="todo-legend" aria-label="Keterangan warna prioritas">
                    @foreach(\App\TodoTask::PRIORITIES as $style)
                        <li><span style="background:{{ $style['text'] }}" aria-hidden="true"></span>{{ $style['label'] }}</li>
                    @endforeach
                </ul>
            @endunless
        </section>

        <aside class="todo-summary" aria-label="Ringkasan tugas bulan terpilih">
            <section class="todo-card todo-summary-card">
                <h2>Ringkasan Bulan</h2>
                <p class="todo-muted mb-3">{{ $monthName }}</p>
                <div class="todo-progress-value">{{ $progress }}<span>%</span></div>
                <div class="todo-progress" role="progressbar" aria-label="Persentase tugas selesai" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progress }}">
                    <span style="width:{{ $progress }}%"></span>
                </div>
                <dl class="todo-summary-counts">
                    <div><dt><span class="todo-dot planned"></span> Direncanakan</dt><dd>{{ $total - $done - $inProgress }}</dd></div>
                    <div><dt><span class="todo-dot in-progress"></span> Dikerjakan</dt><dd>{{ $inProgress }}</dd></div>
                    <div><dt><span class="todo-dot done"></span> Selesai</dt><dd>{{ $done }}</dd></div>
                </dl>
            </section>
            @if($urgent->isNotEmpty())
                <section class="todo-card todo-summary-card">
                    <h2>Tugas Mendesak</h2>
                    <ul class="todo-urgent-list">
                        @foreach($urgent as $task)
                            <li>
                                <a href="{{ route('todo-list.edit', ['id' => $task->id] + $panelLinks) }}" data-todo-panel>
                                    <span>{{ $task->title }}</span>
                                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </aside>
    </div>
</div>

<div class="modal fade todo-drawer" id="todoDrawer" tabindex="-1" role="dialog" aria-labelledby="todoDrawerTitle" data-close-url="{{ route('todo-list.index', $context) }}">
    <div class="modal-dialog modal-dialog-scrollable" role="document">
        @if($panelTask) @include('todo-list.form', ['task' => $panelTask]) @endif
    </div>
</div>
@endsection

@push('scripts')
@if(config('services.todo_drive.client_id') && config('services.todo_drive.api_key') && config('services.todo_drive.project_number'))
<script src="{{ asset('js/todo-drive.js') }}" id="todoDriveScript"
    data-client-id="{{ config('services.todo_drive.client_id') }}"
    data-api-key="{{ config('services.todo_drive.api_key') }}"
    data-project-number="{{ config('services.todo_drive.project_number') }}"></script>
@endif
<script src="{{ asset('js/todo-list.js') }}?v=2"></script>
@endpush
