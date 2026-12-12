<div class="table-responsive">
    <table class="table todo-list-table mb-0">
        <thead>
            <tr>
                <th scope="col">Tugas dan RHK</th>
                <th scope="col">Prioritas</th>
                <th scope="col">Target</th>
                <th scope="col">Realisasi</th>
                <th scope="col">Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tasks as $task)
                <tr>
                    <td>
                        <a class="todo-list-task" href="{{ route('todo-list.edit', ['id' => $task->id] + $panelLinks) }}" data-todo-panel>{{ $task->title }}</a>
                        <div class="small todo-muted">{{ $task->indicator ?: 'Tugas umum' }}</div>
                        @if($task->drive_url)
                            <a class="small" href="{{ $task->drive_url }}" target="_blank" rel="noopener noreferrer">
                                <i class="fas fa-paperclip mr-1" aria-hidden="true"></i>Eviden Google Drive<span class="sr-only"> untuk {{ $task->title }} (tab baru)</span>
                            </a>
                        @endif
                    </td>
                    <td>@include('todo-list.priority')</td>
                    <td>{{ $task->target_quantity + 0 }} {{ $task->unit }}</td>
                    <td>{{ $task->actual_quantity === null ? '–' : ($task->actual_quantity + 0) . ' ' . $task->unit }}</td>
                    <td><span class="todo-status {{ str_replace('_', '-', $task->status) }}">{{ $task->status_label }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="todo-empty">Belum ada tugas pada bulan ini.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@if($tasks->hasPages())
    <div class="todo-pagination">{{ $tasks->links() }}</div>
@endif
