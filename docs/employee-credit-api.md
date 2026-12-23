# Fasilitas kredit pegawai

Detail pegawai memuat fasilitas kredit melalui deferred prop Inertia, setelah pemeriksaan akses pegawai lokal (administrator/cakupan kantor). Halaman utama tidak menunggu API. Tidak ada pemanggilan API dari browser, penyimpanan data kredit di database, atau data dummy.

GET `https://devsso.bkkjateng.co.id/api/simpeg/pegawai/{id_peg}/kredit`

Konfigurasi `.env` opsional:

```dotenv
CREDIT_API_BASE_URL=https://devsso.bkkjateng.co.id
CREDIT_API_ENABLED=true
CREDIT_API_USE_SSO_SESSION=false
```

Jika tidak ditentukan, enabled mengikuti `SSO_ENABLED`, header `App` mengikuti `SSO_APP`, dan header `X-App-Token` mengikuti `SSO_APP_TOKEN`. `SSO_BASE_URL` untuk login tidak diubah. Jika token aplikasi API kredit berbeda, atur `CREDIT_API_APP_TOKEN` pada server saja. Jangan simpan token pada Git/frontend.

Autentikasi header App/X-App-Token mengikuti integrasi SSO yang sudah ada dan masih perlu diverifikasi dengan API asli. Jika penyedia mewajibkan Bearer token pengguna SSO, aktifkan `CREDIT_API_USE_SSO_SESSION=true`; request akan menyertakan session `sso_token` pengguna yang sedang login, bukan token atau ID pegawai lain. Jangan menebak token dari data pegawai.

Request HTTPS, verifikasi sertifikat aktif, redirect dinonaktifkan, connect timeout 3 detik, timeout total 8 detik, tanpa retry otomatis. Kegagalan API tidak mematahkan halaman profil. Penolakan 401/403 ditampilkan sebagai masalah izin/token; payload error/kredensial tidak ditampilkan atau dicatat. Data respons disaring berdasarkan ID pegawai yang diminta. Tanggal snapshot dan fallback ditampilkan, nilai kosong tidak diganti nominal dummy. Status kolektibilitas bukan status aktif/lunas kredit, sehingga keduanya tidak disamakan.

Setelah deploy/build, jalankan `php artisan optimize:clear` dan muat ulang detail pegawai. Tidak ada migrasi baru. Pengujian memakai Http::fake; belum ada uji koneksi API asli dengan kredensial produksi.
