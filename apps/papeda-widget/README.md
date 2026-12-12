# Widget Matriks PAPEDA untuk Windows

## Penggunaan

1. Ekstrak paket Windows x64 ke folder tetap, misalnya `%LOCALAPPDATA%\PAPEDA\MatriksWidget`.
2. Buka `PapedaWidget.exe` dan masuk ke PAPEDA di dalam widget. Sesi aman milik widget mengikuti masa berlaku sesi PAPEDA.
3. Centang **Mulai saat masuk Windows**. Widget akan muncul setelah pengguna masuk ke akun Windows yang sama. Hapus centang untuk mematikan mulai otomatis.

Widget memakai halaman matriks PAPEDA dan mengikuti data tugas akun yang masuk. Pengaturan mulai otomatis berlaku untuk akun Windows saat ini. Sistem memerlukan Microsoft Edge WebView2 Runtime. [Panduan runtime Microsoft](https://learn.microsoft.com/en-us/microsoft-edge/webview2/concepts/distribution)

Widget membuka `https://papeda.pta-papuabarat.go.id/todo-list/desktop?widget=1`. Server PAPEDA harus sudah menjalankan versi yang menyediakan halaman ini.

## Build

Jalankan perintah berikut dari root proyek pada Windows dengan .NET SDK.

```powershell
dotnet build apps/papeda-widget/PapedaWidget.csproj -c Release -p:Platform=x64
```

Sertakan isi folder keluaran Release saat membagikan aplikasi. Untuk menguji dengan data terisolasi, jalankan `PapedaWidget.exe --test-url=http://127.0.0.1:8000/todo-list/desktop?widget=1`. Mode uji memakai profil WebView2 terpisah dan menyembunyikan opsi mulai otomatis.
