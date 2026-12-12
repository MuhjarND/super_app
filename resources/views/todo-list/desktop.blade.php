<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Matriks Pengerjaan Tugas · PAPEDA</title>
    <link rel="icon" href="{{ asset('icons/logo-app-192.png') }}">
    <link rel="stylesheet" href="{{ asset('css/todo-list.css') }}?v=6">
    <script defer src="{{ asset('js/todo-desktop.js') }}?v=2"></script>
</head>
<body class="todo-desktop" @if($widget) data-desktop-widget @endif>
    <main class="todo-planner">
        <div class="todo-heading">
            <form class="todo-filters" action="{{ route('todo-list.desktop') }}" method="GET" aria-label="Periode matriks">
                @if($widget)
                    <input type="hidden" name="widget" value="1">
                @endif
                <input class="form-control" type="month" name="month" aria-label="Bulan awal" value="{{ $monthKey }}" required>
                <select class="form-control" name="months" aria-label="Rentang bulan">
                    @foreach([3, 6, 12] as $option)
                        <option value="{{ $option }}" {{ $option === $months ? 'selected' : '' }}>{{ $option }} bulan</option>
                    @endforeach
                </select>
                <button class="btn todo-light" type="submit">Tampilkan</button>
            </form>
            @unless($widget)
            <div class="todo-desktop-actions">
                <a class="btn todo-light" href="{{ route('todo-list.matrix', ['month' => $monthKey, 'months' => $months]) }}">Buka Todo List</a>
                <a class="btn todo-light" href="{{ route('todo-list.desktop-shortcut') }}">Unduh Pintasan Windows</a>
                <button class="btn todo-primary" type="button" id="todoFloat" hidden>Jendela Mengambang</button>
            </div>
            @endunless
        </div>
        <section class="todo-card todo-board" data-desktop-matrix aria-label="Matriks pengerjaan tugas">
            <div class="todo-board-header">
                <div>
                    <h1>Matriks Pengerjaan Tugas</h1>
                    <p data-desktop-period>{{ $period->translatedFormat('F Y') }} – {{ $columns->last()->translatedFormat('F Y') }}</p>
                </div>
                <p data-desktop-status role="status"></p>
            </div>
            <div data-desktop-grid>
                @include('todo-list.matrix')
            </div>
        </section>
    </main>
</body>
</html>
