# Eviden Google Drive di Todo List

Pegawai menempel tautan folder Drive pada RHK di panel Tambah atau Edit Tugas. Setelah menyimpan, buka tugas dan gunakan **Unggah ke Drive**. Saat Google meminta akses, masuk dengan akun yang memiliki izin menambah berkas dan pilih folder yang sama. **Tampilkan eviden** memuat berkas milik tugas tersebut.

Browser mengirim berkas langsung ke Google Drive. PAPEDA menyimpan tautan folder RHK. Google Drive menyimpan kaitan berkas dengan tugas sebagai properti privat aplikasi. Tautan eviden per tugas yang sudah ada tetap dapat dibuka. Jika folder RHK diganti, unggahan berikutnya masuk ke folder baru dan berkas sebelumnya tetap berada di folder lama.

## Aktivasi

1. Aktifkan Google Drive API dan Google Picker API di proyek Google Cloud instansi. Atur layar persetujuan OAuth untuk akun pegawai.
2. Buat OAuth Client ID bertipe **Web application**. Tambahkan origin yang dipakai, misalnya `https://papeda.pta-papuabarat.go.id` atau `http://localhost:8000`, ke **Authorized JavaScript origins**. PAPEDA meminta izin `https://www.googleapis.com/auth/drive.file`. [Panduan otorisasi Google](https://developers.google.com/identity/oauth2/web/guides/use-token-model)
3. Buat API key pada proyek yang sama. Batasi key ke origin PAPEDA dan API yang digunakan. Gunakan **nomor proyek** numerik untuk Picker. [Panduan Google Picker](https://developers.google.com/workspace/drive/picker/guides/web-picker)
4. Isi ketiga nilai di `.env` server, jalankan `php artisan migrate`, lalu perbarui cache konfigurasi Laravel jika dipakai. Client ID dan API key browser dapat dilihat di browser. Konfigurasi fitur ini hanya memakai ketiga nilai berikut.

```dotenv
TODO_DRIVE_CLIENT_ID=
TODO_DRIVE_API_KEY=
TODO_DRIVE_PROJECT_NUMBER=
```
