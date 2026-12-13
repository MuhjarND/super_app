@php
    $isEdit = $mode === 'edit';
    $isRepresented = $mode === 'represent';
    $modalId = $mode . 'LeaveRequestModal';
    $formId = $mode . 'LeaveRequestForm';
    $title = $isEdit ? 'Edit Pengajuan Cuti' : ($isRepresented ? 'Ajukan Cuti atas Nama Pegawai' : 'Buat Pengajuan Cuti');
    $isSatkerApplicant = auth()->user()->isSatker();
    $restoreInput = !$isEdit && old('_leave_form_mode', $mode) === $mode;
@endphp

<div class="modal fade" id="{{ $modalId }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modalId }}Label" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <form
            id="{{ $formId }}"
            class="modal-content"
            action="{{ $isEdit ? '#' : route($isRepresented ? 'cuti.represent.store' : 'cuti.store') }}"
            method="POST"
            enctype="multipart/form-data"
            data-leave-balance-check="{{ route('cuti.balance.check') }}"
        >
                @csrf
                @if($isEdit)
                    @method('PUT')
                @endif
                <input type="hidden" name="_leave_form_mode" value="{{ $mode }}">
                <input type="hidden" name="_leave_request_id" value="{{ $isEdit ? old('_leave_request_id') : '' }}">

                <div class="modal-header">
                    <h5 class="modal-title" id="{{ $modalId }}Label">{{ $title }}</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <div class="modal-body">
                    @if($isRepresented)
                        @if(old('_leave_form_mode') === 'represent' && $errors->any())
                            <div class="alert alert-danger" role="alert">
                                <ul class="mb-0 pl-3">
                                    @foreach($errors->all() as $error)
                                        <li>{{ $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <div class="form-group">
                            <label for="representedLeaveEmployee">Pegawai yang Diwakili</label>
                            <select name="employee_id" id="representedLeaveEmployee" class="form-control" required>
                                <option value="">Pilih pegawai</option>
                                @foreach($representedEmployees as $employee)
                                    <option value="{{ $employee->id }}" {{ (string) old('employee_id') === (string) $employee->id ? 'selected' : '' }}>
                                        {{ $employee->name }}{{ $employee->nip ? ' · ' . $employee->nip : '' }}
                                    </option>
                                @endforeach
                            </select>
                            <small class="form-text text-muted">Dengan mengajukan cuti ini, Anda memverifikasi pengajuan dan lampirannya. Pengajuan diteruskan ke atasan langsung pegawai.</small>
                        </div>
                        <div class="form-group rounded border bg-light px-3 py-2 d-none" data-represented-balance="{{ route('cuti.represent.balance') }}">
                            <strong>Sisa saldo cuti pegawai</strong>
                            <div class="small" role="status" data-represented-balance-content></div>
                        </div>
                    @endif
                    @if($isSatkerApplicant)
                        <div class="form-group">
                            <label>Nomor Surat Satuan Kerja <span class="text-danger">*</span></label>
                            <input
                                type="text"
                                name="letter_number"
                                class="form-control"
                                value="{{ $restoreInput ? old('letter_number') : '' }}"
                                placeholder="xxx/KPA/Wxx-xx/KP5.3/xx/xxxx"
                                maxlength="150"
                                autocomplete="off"
                                data-satker-letter-number
                                required
                            >
                            <div class="mt-2 px-3 py-2 border rounded bg-light">
                                <small class="text-muted d-block">Pratinjau nomor surat</small>
                                <strong class="text-primary" data-satker-letter-preview>xxx/KPA/Wxx-xx/KP5.3/xx/xxxx</strong>
                            </div>
                        </div>
                    @endif

                    <div class="form-group">
                        <label>Jenis Cuti</label>
                        <select name="leave_type_id" class="form-control" required>
                            <option value="">-- Pilih --</option>
                            @foreach($leaveTypes as $leaveType)
                                <option value="{{ $leaveType->id }}" {{ $restoreInput && (string) old('leave_type_id') === (string) $leaveType->id ? 'selected' : '' }}>
                                    {{ $leaveType->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-3">
                            <label>Tanggal Mulai</label>
                            <input type="date" name="start_date" class="form-control" value="{{ $restoreInput ? old('start_date') : '' }}" required>
                        </div>
                        <div class="form-group col-md-3">
                            <label>Tanggal Selesai</label>
                            <input type="date" name="end_date" class="form-control" value="{{ $restoreInput ? old('end_date') : '' }}" required>
                        </div>
                    </div>

                    <div role="status">
                        <div class="alert alert-warning d-none" data-leave-balance-warning></div>
                    </div>

                    <div class="form-group">
                        <label>Tujuan / Pokok Permohonan</label>
                        <input type="text" name="purpose" class="form-control" value="{{ $restoreInput ? old('purpose') : '' }}" required>
                    </div>

                    <div class="form-group">
                        <label>Alamat Selama Menjalankan Cuti</label>
                        <input type="text" name="leave_address" class="form-control" value="{{ $restoreInput ? old('leave_address') : '' }}" required>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <div class="form-check mt-md-4 pt-md-2">
                                <input type="checkbox" name="is_abroad" value="1" class="form-check-input" id="{{ $modalId }}IsAbroad" {{ $restoreInput && old('is_abroad') ? 'checked' : '' }} data-leave-abroad-toggle>
                                <label class="form-check-label" for="{{ $modalId }}IsAbroad">Cuti dijalankan di luar negeri</label>
                            </div>
                        </div>
                        <div class="form-group col-md-8" data-leave-abroad-country>
                            <label>Negara Tujuan</label>
                            <input type="text" name="abroad_country" class="form-control" value="{{ $restoreInput ? old('abroad_country') : '' }}" placeholder="Contoh: Malaysia">
                            <small class="text-muted">Sesuai SE Sekma, cuti luar negeri diajukan paling lambat 1 bulan sebelum pelaksanaan.</small>
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="form-check">
                            <input type="checkbox" name="travel_leave_requested" value="1"
                                class="form-check-input" id="{{ $modalId }}TravelLeave"
                                {{ $restoreInput && old('travel_leave_requested') ? 'checked' : '' }}
                                data-leave-travel-toggle>
                            <label class="form-check-label" for="{{ $modalId }}TravelLeave">Ajukan cuti perjalanan</label>
                        </div>
                    </div>

                    <div class="form-group d-none" data-leave-travel-days>
                        <label>Jumlah Hari Cuti Perjalanan <span class="text-danger">*</span></label>
                        <input type="number" name="travel_leave_days" class="form-control" min="1" max="365"
                            value="{{ $restoreInput ? old('travel_leave_days', 1) : '' }}"
                            data-leave-travel-days-input>
                    </div>

                    <div class="form-group" data-leave-travel-proof>
                        <label>Bukti Cuti Perjalanan <span class="text-danger">*</span></label>
                        <input type="file" name="travel_leave_proof" class="form-control-file"
                            accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" data-has-existing-proof="0">
                        <small class="text-muted">Wajib jika cuti perjalanan diajukan. PDF/JPG/JPEG/PNG/DOC/DOCX, maksimal 10MB.</small>
                    </div>

                    <div class="form-group mb-0">
                        <label>Dokumen Pendukung</label>
                        <input type="file" name="documents[]" class="form-control-file" multiple>
                        <small class="text-muted">PDF/JPG/JPEG/PNG/DOC/DOCX, maksimal 10MB per file. Cuti sakit lebih dari 1 hari wajib surat dokter.</small>
                    </div>

                    @if($isEdit)
                        <div class="mt-3 d-none" id="editLeaveRequestExistingDocs">
                            <div class="font-weight-600 mb-2">Dokumen Saat Ini</div>
                            <div id="editLeaveRequestExistingDocsList" class="small"></div>
                        </div>
                    @endif
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-dismiss="modal">Tutup</button>
                    <button type="submit" class="btn btn-primary btn-sm">{{ $isRepresented ? 'Ajukan dan Verifikasi' : 'Simpan Draft' }}</button>
                </div>
        </form>
    </div>
</div>
