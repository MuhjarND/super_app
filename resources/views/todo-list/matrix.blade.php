@php
    $desktopDisplay = $desktopDisplay ?? false;
    $taskTag = $desktopDisplay ? 'div' : 'a';
@endphp
<div class="todo-scroll" tabindex="0" role="region" aria-label="Matriks rencana kerja per bulan">
    <table class="todo-timeline">
        <thead>
            <tr>
                <th class="todo-activity" scope="col">RHK / Tugas</th>
                @foreach($columns as $month)
                    @php($key = $month->format('Y-m'))
                    <th scope="col" class="{{ $key === $monthKey ? 'todo-active-month' : '' }}">
                        <div class="todo-month-heading">
                            @if($desktopDisplay)
                                <div>
                                    <strong>{{ $month->translatedFormat('M') }}</strong>
                                    <small>{{ $month->year }}</small>
                                </div>
                            @else
                                <a href="{{ route('todo-list.index', ['month' => $key, 'months' => $months, 'view' => 'list']) }}">
                                    <strong>{{ $month->translatedFormat('M') }}</strong>
                                    <small>{{ $month->year }}</small>
                                </a>
                                <a class="todo-month-add" href="{{ route('todo-list.create', ['month' => $key] + $panelLinks) }}"
                                    data-todo-panel aria-label="Tambah tugas {{ $month->translatedFormat('F Y') }}" title="Tambah tugas {{ $month->translatedFormat('F Y') }}">
                                    <span aria-hidden="true">+</span>
                                </a>
                            @endif
                        </div>
                    </th>
                @endforeach
            </tr>
        </thead>
        @forelse($rows as $indicator => $activities)
            <tbody>
                <tr class="todo-group-row">
                    <th class="todo-activity" scope="rowgroup">{{ $indicator }}</th>
                    @foreach($columns as $month)<td class="{{ $month->format('Y-m') === $monthKey ? 'todo-active-month' : '' }}"></td>@endforeach
                </tr>
                @foreach($activities as $title => $byMonth)
                    <tr>
                        <th class="todo-activity todo-task-label" scope="row">{{ $title }}</th>
                        @foreach($columns as $month)
                            @php($key = $month->format('Y-m'))
                            <td class="{{ $key === $monthKey ? 'todo-active-month' : '' }}">
                                @foreach($byMonth->get($key, []) as $task)
                                    @php($style = $task->priority_style)
                                    <{{ $taskTag }} class="todo-task-bar" style="--task-bg:{{ $style['background'] }};--task-fg:{{ $style['text'] }}"
                                        @unless($desktopDisplay)
                                            href="{{ route('todo-list.edit', ['id' => $task->id] + $panelLinks) }}" data-todo-panel
                                            aria-label="Edit {{ $task->title }}, {{ $month->translatedFormat('F Y') }}, prioritas {{ $style['label'] }}"
                                        @endunless>
                                        <span class="todo-bar-marker" title="{{ $style['label'] }}" aria-hidden="true"></span>
                                        <span class="todo-bar-content">
                                            <strong>@if($task->actual_quantity !== null){{ $task->actual_quantity + 0 }} / @endif{{ $task->target_quantity + 0 }} {{ $task->unit }}</strong>
                                            <small>{{ $task->status_label }}@if($desktopDisplay) · {{ $style['label'] }}@endif</small>
                                        </span>
                                    </{{ $taskTag }}>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        @empty
            <tbody><tr><td class="todo-empty" colspan="{{ $months + 1 }}">Belum ada tugas dalam rentang ini.</td></tr></tbody>
        @endforelse
    </table>
</div>
