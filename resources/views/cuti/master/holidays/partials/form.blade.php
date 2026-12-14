@php
    $holidayFieldsId = optional($item)->id ?? 'new';
    $category = old('category', optional($item)->category ?: 'cuti_bersama');
    $endDate = optional(optional($item)->range_end_date)->toDateString();
@endphp
<div class="form-row">
    <div class="form-group col-md-6">
        <label for="holidayStart{{ $holidayFieldsId }}">Tanggal Mulai</label>
        <input type="date" name="holiday_date" id="holidayStart{{ $holidayFieldsId }}" class="form-control"
            value="{{ old('holiday_date', optional(optional($item)->holiday_date)->toDateString()) }}" required>
    </div>
    <div class="form-group col-md-6">
        <label for="holidayEnd{{ $holidayFieldsId }}">Tanggal Selesai</label>
        <input type="date" name="holiday_end_date" id="holidayEnd{{ $holidayFieldsId }}" class="form-control"
            value="{{ old('holiday_end_date', $endDate) }}" aria-describedby="holidayEndHelp{{ $holidayFieldsId }}">
        <small class="form-text text-muted" id="holidayEndHelp{{ $holidayFieldsId }}">Kosongkan jika hanya satu hari.</small>
    </div>
</div>
<div class="form-group">
    <label for="holidayCategory{{ $holidayFieldsId }}">Kategori</label>
    <select name="category" id="holidayCategory{{ $holidayFieldsId }}" class="form-control" required>
        <option value="libur_nasional" {{ $category === 'libur_nasional' ? 'selected' : '' }}>Libur Nasional</option>
        <option value="cuti_bersama" {{ $category === 'cuti_bersama' ? 'selected' : '' }}>Cuti Bersama</option>
        <option value="internal" {{ $category === 'internal' ? 'selected' : '' }}>Internal</option>
    </select>
</div>
<div class="form-group"><label>Nama</label><input type="text" name="name" class="form-control" value="{{ old('name', optional($item)->name) }}" required></div>
<div class="form-row"><div class="form-group col-md-6"><label>Terkait Jenis Cuti</label><select name="leave_type_id" class="form-control"><option value="">Semua Jenis / Umum</option>@foreach($leaveTypes as $leaveType)<option value="{{ $leaveType->id }}" {{ (string) old('leave_type_id', optional($item)->leave_type_id) === (string) $leaveType->id ? 'selected' : '' }}>{{ $leaveType->name }}</option>@endforeach</select></div><div class="form-group col-md-6"><label>Potongan Hari</label><input type="number" min="0" name="deduction_days" class="form-control" value="{{ old('deduction_days', optional($item)->deduction_days ?: 0) }}"></div></div>
<div class="form-row"><div class="form-group col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="impacts_balance" id="impactsBalance{{ optional($item)->id ?: 'new' }}" {{ old('impacts_balance', optional($item)->impacts_balance) ? 'checked' : '' }}><label class="form-check-label" for="impactsBalance{{ optional($item)->id ?: 'new' }}">Kurangi Saldo</label></div></div><div class="form-group col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="is_national_holiday" id="isNational{{ optional($item)->id ?: 'new' }}" {{ old('is_national_holiday', optional($item)->is_national_holiday) ? 'checked' : '' }}><label class="form-check-label" for="isNational{{ optional($item)->id ?: 'new' }}">Libur Nasional</label></div></div><div class="form-group col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="is_collective_leave" id="isCollective{{ optional($item)->id ?: 'new' }}" {{ old('is_collective_leave', optional($item)->is_collective_leave) ? 'checked' : '' }}><label class="form-check-label" for="isCollective{{ optional($item)->id ?: 'new' }}">Cuti Bersama</label></div></div><div class="form-group col-md-3"><div class="form-check mt-4"><input class="form-check-input" type="checkbox" name="is_active" id="isActiveHoliday{{ optional($item)->id ?: 'new' }}" {{ old('is_active', optional($item)->is_active ?? true) ? 'checked' : '' }}><label class="form-check-label" for="isActiveHoliday{{ optional($item)->id ?: 'new' }}">Aktif</label></div></div></div>
