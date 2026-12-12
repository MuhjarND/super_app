@extends('layouts.app')

@section('title', 'Shorten Link')

@section('content')
<div class="container-fluid">
    <h1 class="h3 mt-3 mb-3">Shorten Link</h1>
    @include('admin._alerts')

    <section class="card" aria-labelledby="createShortLinkTitle">
        <div class="card-header"><h2 id="createShortLinkTitle" class="h5 mb-0">Buat tautan pendek</h2></div>
        <div class="card-body">@include('short-links.form')</div>
    </section>

    <section class="card" aria-labelledby="myShortLinksTitle">
        <div class="card-header d-flex flex-wrap align-items-center">
            <h2 id="myShortLinksTitle" class="h5 mb-0 mr-3">Tautan saya</h2>
            <small id="shortLinkCopyStatus" class="text-muted" role="status"></small>
        </div>
        <ul class="list-group list-group-flush">
            @forelse($links as $item)
                @php($url = route(isset($reservedAliases[$item->alias]) ? 'short-links.legacy' : 'short-links.open', ['alias' => $item->alias]))
                <li class="list-group-item d-flex flex-column flex-lg-row justify-content-between align-items-lg-center">
                    <div class="mr-lg-4">
                        @if($item->is_active)
                            <a class="font-weight-bold text-break" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a>
                        @else
                            <span class="font-weight-bold text-break">{{ $url }}</span>
                        @endif
                        <span class="badge {{ $item->is_active ? 'badge-success' : 'badge-secondary' }} ml-1">{{ $item->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                        <div class="small text-muted text-break mt-1">{{ $item->destination_url }}</div>
                    </div>
                    <div class="d-flex align-items-center flex-shrink-0 mt-2 mt-lg-0">
                        @if($item->is_active)
                            <button type="button" class="btn btn-sm btn-primary mr-2" data-copy-short-link="{{ $url }}">Salin<span class="sr-only"> tautan {{ $item->alias }}</span></button>
                        @endif
                        <a href="{{ route('short-links.edit', $item->id) }}" class="btn btn-sm btn-secondary">Edit<span class="sr-only"> tautan {{ $item->alias }}</span></a>
                    </div>
                </li>
            @empty
                <li class="list-group-item text-muted">Belum ada tautan pendek.</li>
            @endforelse
        </ul>
        @if($links->hasPages())
            <div class="card-footer">{{ $links->links() }}</div>
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
    document.querySelectorAll('[data-copy-short-link]').forEach(button => {
        button.addEventListener('click', async () => {
            const url = button.dataset.copyShortLink;
            try {
                await navigator.clipboard.writeText(url);
                document.getElementById('shortLinkCopyStatus').textContent = 'Tautan disalin.';
            } catch (_) {
                window.prompt('Salin tautan pendek berikut.', url);
            }
        });
    });
</script>
@endpush
