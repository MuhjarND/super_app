@extends('layouts.app')

@section('title', 'Laporan Pengajuan Cuti')

@section('content')
@include('admin._alerts')
@php
    $cancellableIds = $leaveRequests->getCollection()->filter(function ($leaveRequest) {
        return auth()->user()->can('cancelFromReport', $leaveRequest);
    })->modelKeys();
    $editableDateIds = $leaveRequests->getCollection()->filter(function ($leaveRequest) {
        return auth()->user()->can('updateReportedDates', $leaveRequest);
    })->modelKeys();
@endphp
<div class="d-flex justify-content-between align-items-center mb-3">
    <div><h3 class="mb-1">Laporan Pengajuan Cuti</h3><p class="text-muted mb-0">Rekap pengajuan, approval, dan status dokumen final cuti.</p></div>
    <div class="app-action-group">
        @can('submitOnBehalf', \App\LeaveRequest::class)
            <a href="{{ route('cuti.index', ['open' => 'represent']) }}" class="btn btn-primary btn-sm">
                <i class="fas fa-user-plus" aria-hidden="true"></i> Ajukan atas Nama Pegawai
            </a>
        @endcan
        <a href="{{ route('cuti.reports.pdf', request()->query()) }}" class="app-icon-btn pdf"><i class="fas fa-file-pdf"></i></a>
        <a href="{{ route('cuti.reports.excel', request()->query()) }}" class="app-icon-btn download"><i class="fas fa-file-excel"></i></a>
    </div>
</div>
<div class="card border-0 shadow-sm mb-3"><div class="card-body"><form method="GET" action="{{ route('cuti.reports.index') }}"><div class="row"><div class="col-md-2 form-group mb-md-0"><select name="status" class="form-control"><option value="">Semua Status</option>@foreach(['draft'=>'Draft','submitted'=>'Diajukan','under_review'=>'Ditinjau','verified'=>'Terverifikasi','approved'=>'Disetujui','rejected'=>'Ditolak','cancelled'=>'Dibatalkan','completed'=>'Selesai'] as $value => $label)<option value="{{ $value }}" {{ ($filters['status'] ?? '') === $value ? 'selected' : '' }}>{{ $label }}</option>@endforeach</select></div><div class="col-md-2 form-group mb-md-0"><select name="leave_type_id" class="form-control"><option value="">Semua Jenis</option>@foreach($leaveTypes as $leaveType)<option value="{{ $leaveType->id }}" {{ (string) ($filters['leave_type_id'] ?? '') === (string) $leaveType->id ? 'selected' : '' }}>{{ $leaveType->name }}</option>@endforeach</select></div><div class="col-md-2 form-group mb-md-0"><select name="unit_id" class="form-control"><option value="">Semua Unit</option>@foreach($units as $unit)<option value="{{ $unit->id }}" {{ (string) ($filters['unit_id'] ?? '') === (string) $unit->id ? 'selected' : '' }}>{{ $unit->nama }}</option>@endforeach</select></div><div class="col-md-2 form-group mb-md-0"><input type="date" name="date_from" class="form-control" value="{{ $filters['date_from'] ?? '' }}"></div><div class="col-md-2 form-group mb-md-0"><input type="date" name="date_to" class="form-control" value="{{ $filters['date_to'] ?? '' }}"></div><div class="col-md-2 form-group mb-md-0"><input type="text" name="search" class="form-control" value="{{ $filters['search'] ?? '' }}" placeholder="Nomor / nama"></div></div><div class="row mt-2"><div class="col-md-12 d-flex justify-content-end" style="gap:6px;"><button type="submit" class="btn btn-primary btn-sm">Filter</button><a href="{{ route('cuti.reports.index') }}" class="btn btn-outline-secondary btn-sm">Reset</a></div></div></form></div></div>
<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Nomor</th><th>Pegawai</th><th>Jenis</th><th>Periode</th><th>Hari</th><th>Status</th><th>Approval</th><th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($leaveRequests as $leaveRequest)
                        <tr>
                            <td>{{ $leaveRequest->display_number }}</td>
                            <td>{{ optional($leaveRequest->user)->name }}<br><small class="text-muted">{{ optional(optional($leaveRequest->user)->unit)->nama ?: '-' }}</small></td>
                            <td>{{ optional($leaveRequest->leaveType)->name }}</td>
                            <td>{{ $leaveRequest->period_label }}</td>
                            <td>
                                {{ $leaveRequest->requested_days }} hari
                                @if($leaveRequest->showsTravelLeaveInDocument())
                                    <br><small class="text-info">Termasuk {{ $leaveRequest->documentTravelLeaveDays() }} hari cuti perjalanan</small>
                                @endif
                            </td>
                            <td>
                                {!! $leaveRequest->status_badge !!}
                                @if($leaveRequest->cancellation_reason)
                                    <div class="small text-muted mt-1">{{ $leaveRequest->cancellation_reason }}</div>
                                @endif
                            </td>
                            <td>
                                @if($leaveRequest->status === \App\LeaveRequest::STATUS_CANCELLED)
                                    <span class="badge badge-dark app-status-badge">Dihentikan</span>
                                @else
                                    <small class="text-muted">{{ $leaveRequest->approvals->where('status','approved')->count() }}/{{ $leaveRequest->approvals->count() }} selesai</small>
                                @endif
                            </td>
                            <td class="app-action-cell">
                                <div class="app-action-group">
                                    @if(in_array($leaveRequest->status, ['approved','rejected']))
                                        @can('view', $leaveRequest)
                                            <a href="{{ route('cuti.surat', $leaveRequest) }}" target="_blank" class="app-icon-btn file" title="Buka PDF cuti"><i class="fas fa-file-alt"></i></a>
                                        @endcan
                                    @endif
                                    @if(in_array($leaveRequest->id, $editableDateIds, true))
                                        <button type="button" class="btn btn-primary btn-sm text-nowrap js-edit-reported-dates"
                                            aria-label="Ubah cuti {{ optional($leaveRequest->user)->name }}"
                                            data-toggle="modal" data-target="#reportedDatesModal"
                                            data-update-url="{{ route('cuti.reports.dates.update', $leaveRequest) }}"
                                            data-leave-request-id="{{ $leaveRequest->id }}"
                                            data-user-name="{{ optional($leaveRequest->user)->name }}"
                                            data-leave-type-name="{{ optional($leaveRequest->leaveType)->name }}"
                                            data-start-date="{{ optional($leaveRequest->start_date)->toDateString() }}"
                                            data-end-date="{{ optional($leaveRequest->end_date)->toDateString() }}"
                                            data-travel-editable="{{ in_array($leaveRequest->status, ['approved', 'completed'], true) ? 1 : 0 }}"
                                            data-travel-days="{{ $leaveRequest->approvedTravelLeaveDays() }}">
                                            <i class="fas fa-calendar-alt mr-1" aria-hidden="true"></i> Ubah cuti
                                        </button>
                                    @endif
                                    @if(in_array($leaveRequest->id, $cancellableIds, true))
                                        <button type="button" class="app-icon-btn delete js-cancel-reported-leave"
                                            title="Batalkan cuti" aria-label="Batalkan cuti {{ optional($leaveRequest->user)->name }}"
                                            data-toggle="modal" data-target="#reportedLeaveCancelModal"
                                            data-cancel-url="{{ route('cuti.reports.cancel', $leaveRequest) }}"
                                            data-leave-request-id="{{ $leaveRequest->id }}"
                                            data-employee-name="{{ optional($leaveRequest->user)->name }}"
                                            data-period="{{ $leaveRequest->period_label }}">
                                            <i class="fas fa-ban" aria-hidden="true"></i>
                                        </button>
                                    @elseif(!in_array($leaveRequest->status, ['approved','rejected']) && !in_array($leaveRequest->id, $editableDateIds, true))
                                        <span class="text-muted">-</span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4">Belum ada data pengajuan cuti.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer clearfix">{{ $leaveRequests->links() }}</div>
</div>

@if($editableDateIds)
<div class="modal fade" id="reportedDatesModal" tabindex="-1" aria-labelledby="reportedDatesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="reportedDatesModalLabel">Ubah Cuti</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <form method="POST" enctype="multipart/form-data" id="reportedDatesForm" action="{{ old('edit_leave_request_id') ? route('cuti.reports.dates.update', old('edit_leave_request_id')) : '#' }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="edit_leave_request_id" id="reportedDatesLeaveRequestId" value="{{ old('edit_leave_request_id') }}">
                <input type="hidden" name="edit_employee_name" id="reportedDatesEmployeeNameInput" value="{{ old('edit_employee_name') }}">
                <input type="hidden" name="edit_leave_type_name" id="reportedDatesLeaveTypeNameInput" value="{{ old('edit_leave_type_name') }}">
                <div class="modal-body">
                    <div class="alert alert-light border">
                        <strong id="reportedDatesEmployeeName">-</strong><br>
                        <span id="reportedDatesLeaveTypeName">-</span>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label for="reportedStartDate">Tanggal Mulai</label>
                            <input type="date" name="start_date" id="reportedStartDate" class="form-control @error('start_date') is-invalid @enderror" value="{{ old('start_date') }}" required>
                            @error('start_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6 form-group">
                            <label for="reportedEndDate">Tanggal Selesai</label>
                            <input type="date" name="end_date" id="reportedEndDate" class="form-control @error('end_date') is-invalid @enderror" value="{{ old('end_date') }}" required>
                            @error('end_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <fieldset id="reportedTravelFields" class="d-none" disabled>
                        <p class="small text-muted d-none" id="reportedExistingTravelDays"></p>
                        <div class="form-group" id="reportedTravelOption">
                            <div class="form-check">
                                <input type="checkbox" name="grant_travel_leave" value="1" id="reportedGrantTravel"
                                    class="form-check-input @error('grant_travel_leave') is-invalid @enderror"
                                    aria-describedby="reportedTravelHelp" {{ old('grant_travel_leave') ? 'checked' : '' }}>
                                <label class="form-check-label" for="reportedGrantTravel">Tambahkan 1 hari cuti perjalanan</label>
                                @error('grant_travel_leave')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <small id="reportedTravelHelp" class="form-text text-muted">Satu hari dalam rentang cuti ini tidak mengurangi saldo.</small>
                        </div>
                        <div class="form-group d-none" id="reportedTravelProofField">
                            <label for="reportedTravelProof">Bukti Cuti Perjalanan</label>
                            <input type="file" name="travel_leave_proof" id="reportedTravelProof" class="form-control-file @error('travel_leave_proof') is-invalid @enderror" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" aria-describedby="reportedTravelProofHelp" disabled>
                            @error('travel_leave_proof')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <small id="reportedTravelProofHelp" class="form-text text-muted">Opsional, maksimal 10 MB per file.</small>
                        </div>
                    </fieldset>
                    <div class="form-group mb-0">
                        <label for="reportedDatesNote">Alasan Perubahan</label>
                        <textarea name="change_note" id="reportedDatesNote" class="form-control @error('change_note') is-invalid @enderror" rows="3" maxlength="500" required>{{ old('change_note') }}</textarea>
                        @error('change_note')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <small class="form-text text-muted">
                            Jumlah hari efektif dan saldo cuti akan dihitung ulang otomatis.
                            @unless(auth()->user()->isSuperAdmin())
                                Perubahan langsung berlaku dan pegawai akan diberi tahu.
                            @endunless
                        </small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if($cancellableIds)
<div class="modal fade" id="reportedLeaveCancelModal" tabindex="-1" aria-labelledby="reportedLeaveCancelTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="reportedLeaveCancelTitle">Batalkan Cuti Pegawai</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <form method="POST" id="reportedLeaveCancelForm">
                @csrf
                <input type="hidden" name="cancel_leave_request_id" id="reportedLeaveCancelId">
                <div class="modal-body">
                    <p><strong id="reportedLeaveCancelEmployee"></strong><br><span id="reportedLeaveCancelPeriod"></span></p>
                    <div class="form-group mb-0">
                        <label for="reportedLeaveCancelReason">Alasan pembatalan</label>
                        <textarea name="cancellation_reason" id="reportedLeaveCancelReason" class="form-control" rows="3" maxlength="500" required></textarea>
                        <small class="form-text text-muted">Surat cuti yang diterbitkan PAPEDA akan dihapus dari Surat Keluar. Notifikasi pembatalan dikirim ke WhatsApp pegawai.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Kembali</button>
                    <button type="submit" class="btn btn-danger">Batalkan Cuti</button>
                </div>
            </form>
        </div>
    </div>
</div>
@push('scripts')
<script>
    $(function () {
        const $form = $('#reportedLeaveCancelForm');
        const $reason = $('#reportedLeaveCancelReason');
        $('.js-cancel-reported-leave').on('click', function () {
            $form.attr('action', this.dataset.cancelUrl);
            $('#reportedLeaveCancelId').val(this.dataset.leaveRequestId);
            $('#reportedLeaveCancelEmployee').text(this.dataset.employeeName);
            $('#reportedLeaveCancelPeriod').text(this.dataset.period);
            $reason.val('');
        });

        @if($errors->has('cancellation_reason'))
            const rejectedId = @json(old('cancel_leave_request_id'));
            $('.js-cancel-reported-leave').filter(function () {
                return this.dataset.leaveRequestId === rejectedId;
            }).first().trigger('click');
            const previousReason = @json(old('cancellation_reason'));
            if (typeof previousReason === 'string') {
                $reason.val(previousReason);
            }
        @endif
    });
</script>
@endpush
@endif
@endsection

@if($editableDateIds)
@push('scripts')
<script>
    $(function () {
        var $grantTravel = $('#reportedGrantTravel');

        function toggleTravelProof() {
            var visible = $grantTravel.is(':checked') && !$grantTravel.is(':disabled');
            $('#reportedTravelProofField').toggleClass('d-none', !visible);
            $('#reportedTravelProof').prop('disabled', !visible);
        }

        function configureTravelFields($button) {
            var editable = $button.data('travel-editable') === 1;
            var days = $button.data('travel-days') || 0;
            $('#reportedTravelFields').toggleClass('d-none', !editable).prop('disabled', !editable);
            $('#reportedExistingTravelDays').toggleClass('d-none', !days).text('Cuti perjalanan sudah diberikan sebanyak ' + days + ' hari.');
            $('#reportedTravelOption').toggleClass('d-none', days > 0);
            $grantTravel.prop('disabled', days > 0);
            toggleTravelProof();
        }

        $grantTravel.on('change', toggleTravelProof);
        $('.js-edit-reported-dates').on('click', function () {
            var $button = $(this);
            var employeeName = $button.data('user-name') || '-';
            var leaveTypeName = $button.data('leave-type-name') || '-';
            $('#reportedDatesForm').attr('action', $button.data('update-url'));
            $('#reportedDatesLeaveRequestId').val($button.data('leave-request-id'));
            $('#reportedDatesEmployeeNameInput').val(employeeName);
            $('#reportedDatesLeaveTypeNameInput').val(leaveTypeName);
            $('#reportedDatesEmployeeName').text(employeeName);
            $('#reportedDatesLeaveTypeName').text(leaveTypeName);
            $('#reportedStartDate').val($button.data('start-date'));
            $('#reportedEndDate').val($button.data('end-date'));
            $grantTravel.prop('checked', false);
            $('#reportedTravelProof').val('');
            configureTravelFields($button);
            $('#reportedDatesNote').val('');
        });

        @if(old('edit_leave_request_id') && $errors->any())
            var previousId = @json(old('edit_leave_request_id'));
            var $previousButton = $('.js-edit-reported-dates').filter(function () {
                return this.dataset.leaveRequestId === String(previousId);
            }).first();
            configureTravelFields($previousButton);
            $('#reportedDatesEmployeeName').text(@json(old('edit_employee_name', 'Pegawai')));
            $('#reportedDatesLeaveTypeName').text(@json(old('edit_leave_type_name', 'Jenis cuti')));
            $('#reportedDatesModal').modal('show');
        @endif
    });
</script>
@endpush
@endif
