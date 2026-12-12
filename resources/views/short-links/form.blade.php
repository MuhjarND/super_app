@php
    $destination = old('destination_url', $link->destination_url);
    $alias = old('alias', $link->alias);
    $active = in_array(old('is_active', $link->is_active), [1, '1', true], true);
@endphp
<form method="POST" action="{{ $link->exists ? route('short-links.update', $link->id) : route('short-links.store') }}">
    @csrf
    @if($link->exists) @method('PUT') @endif

    <div class="form-row">
        <div class="form-group col-md-7">
            <label for="destinationUrl">URL tujuan</label>
            <input type="url" class="form-control" id="destinationUrl" name="destination_url"
                value="{{ is_string($destination) ? $destination : '' }}" placeholder="https://contoh.go.id/agenda" maxlength="2048" required>
        </div>
        <div class="form-group col-md-5">
            <label for="shortLinkAlias">Nama tautan @unless($link->exists)<small class="text-muted">(opsional)</small>@endunless</label>
            <div class="input-group">
                <div class="input-group-prepend"><span class="input-group-text">/</span></div>
                <input type="text" class="form-control" id="shortLinkAlias" name="alias"
                    value="{{ is_string($alias) ? $alias : '' }}" placeholder="agenda-rapat" maxlength="64"
                    autocapitalize="none" spellcheck="false" aria-describedby="shortLinkAliasHelp" {{ $link->exists ? 'required' : '' }}>
            </div>
            <small class="form-text text-muted" id="shortLinkAliasHelp">
                {{ $link->exists ? 'Tautan yang sudah dibagikan perlu dikirim ulang jika namanya diganti.' : 'Gunakan huruf, angka, tanda hubung, atau garis bawah. Kosongkan untuk membuat kode otomatis.' }}
            </small>
        </div>
    </div>

    @if($link->exists)
        <div class="form-group">
            <label for="shortLinkStatus">Status</label>
            <select id="shortLinkStatus" name="is_active" class="form-control" required>
                <option value="1" {{ $active ? 'selected' : '' }}>Aktif</option>
                <option value="0" {{ $active ? '' : 'selected' }}>Nonaktif</option>
            </select>
        </div>
    @endif

    <button type="submit" class="btn btn-primary">{{ $link->exists ? 'Simpan Perubahan' : 'Buat Tautan Pendek' }}</button>
    @if($link->exists)
        <a href="{{ route('short-links.index') }}" class="btn btn-secondary">Batal</a>
    @endif
</form>
