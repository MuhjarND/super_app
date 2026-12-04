<div class="form-group custom-control custom-checkbox">
    <input type="checkbox" class="custom-control-input" name="pta_announcement" value="1" id="{{ $inputId }}"
        aria-describedby="{{ $inputId }}Help">
    <label class="custom-control-label" for="{{ $inputId }}">Publikasikan sebagai pengumuman di web PTA</label>
    <small class="form-text text-muted" id="{{ $inputId }}Help">
        Hanya untuk surat Biasa. Perihal (maks. 255 karakter) akan terlihat publik, tanpa lampiran.
    </small>
</div>
