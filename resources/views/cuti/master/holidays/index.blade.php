@extends('layouts.app')

@section('title', 'Cuti Bersama')

@section('content')
@include('admin._alerts')
<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <h3 class="mb-1">Cuti Bersama / Libur</h3>
        <p class="text-muted mb-0">Hari libur dan cuti bersama untuk kalkulasi hari kerja cuti.</p>
    </div>
    <button type="button" class="btn app-create-btn" data-toggle="modal" data-target="#createLeaveHolidayModal">
        <i class="fas fa-plus" aria-hidden="true"></i> Tambah Tanggal
    </button>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header">
        <form method="GET" action="{{ route('cuti.master.holidays.index') }}">
            <div class="row">
                <div class="col-md-3 form-group mb-md-0">
                    <input type="number" name="year" class="form-control" value="{{ $filters['year'] ?? now()->year }}" placeholder="Tahun" aria-label="Tahun">
                </div>
                <div class="col-md-3 form-group mb-md-0">
                    <select name="category" class="form-control" aria-label="Kategori">
                        <option value="">Semua Kategori</option>
                        <option value="libur_nasional" {{ ($filters['category'] ?? '') === 'libur_nasional' ? 'selected' : '' }}>Libur Nasional</option>
                        <option value="cuti_bersama" {{ ($filters['category'] ?? '') === 'cuti_bersama' ? 'selected' : '' }}>Cuti Bersama</option>
                        <option value="internal" {{ ($filters['category'] ?? '') === 'internal' ? 'selected' : '' }}>Internal</option>
                    </select>
                </div>
                <div class="col-md-4 form-group mb-md-0">
                    <input type="text" name="search" class="form-control" value="{{ $filters['search'] ?? '' }}" placeholder="Cari nama hari libur" aria-label="Cari nama hari libur">
                </div>
                <div class="col-md-2 d-flex" style="gap:6px;">
                    <button type="submit" class="btn btn-primary btn-block">Filter</button>
                    <a href="{{ route('cuti.master.holidays.index') }}" class="btn btn-outline-secondary">Reset</a>
                </div>
            </div>
        </form>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Nama</th>
                        <th>Kategori</th>
                        <th>Dampak Saldo</th>
                        <th>Status</th>
                        <th class="text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($holidays as $holiday)
                        @php($isRange = $holiday->range_end_date && !$holiday->range_end_date->isSameDay($holiday->holiday_date))
                        <tr>
                            <td>
                                {{ $holiday->holiday_date->translatedFormat('d F Y') }}
                                @if($isRange)
                                    – {{ $holiday->range_end_date->translatedFormat('d F Y') }}
                                @endif
                            </td>
                            <td>{{ $holiday->name }}</td>
                            <td>{{ $holiday->category_label }}</td>
                            <td>{{ $holiday->impacts_balance ? 'Potong ' . $holiday->deduction_days . ' hari' : 'Tidak' }}</td>
                            <td><span class="badge badge-{{ $holiday->is_active ? 'success' : 'secondary' }}">{{ $holiday->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                            <td class="app-action-cell">
                                <div class="app-action-group">
                                    <button type="button" class="app-icon-btn edit" data-toggle="modal" data-target="#editLeaveHolidayModal{{ $holiday->id }}" aria-label="{{ $isRange ? 'Edit rentang tanggal' : 'Edit tanggal' }}">
                                        <i class="fas fa-pen" aria-hidden="true"></i>
                                    </button>
                                    <form method="POST" action="{{ route('cuti.master.holidays.destroy', $holiday) }}" class="d-inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="app-icon-btn delete" aria-label="{{ $isRange ? 'Hapus rentang tanggal' : 'Hapus tanggal' }}" onclick="return confirm('{{ $isRange ? 'Hapus seluruh tanggal dalam rentang ini?' : 'Hapus tanggal ini?' }}')">
                                            <i class="fas fa-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">Belum ada data cuti bersama/libur.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer clearfix">{{ $holidays->links() }}</div>
</div>

@foreach(collect([null])->concat($holidays->items()) as $holiday)
    @php($modalId = $holiday ? 'editLeaveHolidayModal' . $holiday->id : 'createLeaveHolidayModal')
    <div class="modal fade" id="{{ $modalId }}" tabindex="-1" aria-labelledby="{{ $modalId }}Title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable">
            <form method="POST" class="modal-content" action="{{ $holiday ? route('cuti.master.holidays.update', $holiday) : route('cuti.master.holidays.store') }}">
                @csrf
                @if($holiday)
                    @method('PUT')
                @endif
                <div class="modal-header">
                    <h5 class="modal-title" id="{{ $modalId }}Title">{{ $holiday ? 'Edit Cuti Bersama / Libur' : 'Tambah Cuti Bersama / Libur' }}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body">
                    @include('cuti.master.holidays.partials.form', ['item' => $holiday, 'leaveTypes' => $leaveTypes])
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </div>
    </div>
@endforeach
@endsection
