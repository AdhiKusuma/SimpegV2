# SIMPEG

SIMPEG adalah aplikasi pengelolaan data kepegawaian yang mempertahankan tabel, relasi, dan alur kerja dari aplikasi legacy. Versi migrasi memakai Laravel 13, Inertia.js, React, Tailwind CSS, dan MySQL.

## Struktur aplikasi

```text
.
├── app/                 # Controller, middleware, service, model, dan policy
├── bootstrap/           # Bootstrap Laravel
├── config/              # Konfigurasi aplikasi
├── database/            # Migration, factory, dan seeder
├── public/              # Document root, aset publik, dan hasil build
├── resources/
│   ├── css/              # Stylesheet aplikasi
│   ├── js/               # React, Inertia, komponen, dan halaman
│   ├── templates/        # Template XLSX payroll
│   └── views/            # Shell Blade
├── routes/               # Route web dan console
├── storage/              # Log, cache, session, dan file aplikasi
├── tests/                # Test fitur dan unit
├── artisan
├── composer.json
├── package.json
└── vite.config.js
```

SIMPEG adalah aplikasi mandiri berbasis Laravel 13, Inertia.js, React, Tailwind CSS, dan MySQL. Aplikasi mengikuti struktur standar Laravel dari root project; source React berada di `resources/js`. Database SIMPEG tetap dipetakan oleh model Laravel tanpa mengganti tabel atau alur bisnis.

## Fitur sistem

### Autentikasi dan hak akses

- Login memakai ID user atau ID pegawai.
- Login lokal memakai data `tb_user` dan dapat meningkatkan hash password legacy secara bertahap.
- Integrasi SSO tersedia secara opsional melalui `app/Services/Sso/SsoClient.php`.
- Role yang didukung adalah `admin`, `superadmin`, `kepala`, dan `user`.
- Middleware memeriksa status aktif, role, ID user, ID pegawai, dan konteks kantor sebelum route dibuka.
- Matriks akses RBAC dapat diatur berdasarkan role, jabatan, atau ID pegawai.
- Aturan yang lebih spesifik mengalahkan aturan role, sehingga pengecualian akses tidak perlu mengubah kode menu.
- Logout menghapus session dan mengembalikan pengguna ke halaman login.

### Dashboard

- Dashboard admin dan superadmin.
- Dashboard kepala berdasarkan kantor atau unit kerja.
- Ringkasan pegawai aktif dan nonaktif.
- Komposisi gender.
- Jenjang pendidikan.
- Status kepegawaian.
- Tren pelanggaran.
- Distribusi masa kerja.
- Statistik kepegawaian berdasarkan jabatan.
- Daftar pensiun tahun berjalan.
- Ketersediaan jabatan eksekutif dan struktural.
- Kuota jabatan dapat dikonfigurasi per kode cabang dan jabatan dari menu admin.
- Dashboard menghitung kuota sesuai kantor/wilayah yang dipilih; kepala hanya melihat wilayah pada sesi akunnya.

Data dashboard berasal dari query backend dan database MySQL lokal.

### Data pegawai

- Daftar pegawai dengan pencarian, filter kantor, tab status, pagination, dan detail.
- Tambah dan ubah data pegawai sesuai hak akses.
- Import data pegawai melalui template `Template_Import_Pegawai_V2.xlsx` dengan tahap preview.
- Akses foto pegawai dari penyimpanan lokal.
- Pengangkatan pegawai.
- Penonaktifan atau mutasi pegawai.
- Pengelolaan ID pegawai terbaru dengan tetap mempertahankan nilai lama untuk kebutuhan relasi legacy.
- Import Diklat dan kegiatan pendidikan menggunakan template XLSX dengan preview sebelum penyimpanan.
- Ekspor laporan nominatif, formasi, diklat, biaya pendidikan, dan keadaan pegawai tersedia dalam format XLSX.

### Profil dan data personal

- Profil Saya untuk seluruh role yang memiliki akses ke profil.
- Data biodata, kontak, jabatan, kantor, dan informasi kepegawaian.
- Pendidikan terakhir.
- Diklat.
- Sertifikasi.
- Pelanggaran.
- Penghargaan, penugasan, dan pengangkatan sesuai data yang tersedia.

### Keluarga

- Data pasangan.
- Data anak.
- Data orang tua.
- Tambah, ubah, lihat, dan hapus mengikuti role serta kepemilikan data.

### Master data dan riwayat

- Jabatan dan master jabatan.
- Pendidikan dan referensi sekolah.
- Diklat dan biaya pendidikan.
- Sertifikasi.
- Golongan dan eselon.
- Mutasi.
- Cuti.
- Bahasa.
- DP3.
- Latihan jabatan.
- Penghargaan, penugasan, dan seminar.
- Kantor atau unit kerja.
- Pelanggaran dan hukuman.

### Laporan

- Laporan nominatif pegawai.
- Laporan keadaan pegawai.
- Laporan formasi jabatan.
- Rekap biaya diklat.
- Rekap biaya pendidikan.
- Export dan tampilan cetak untuk laporan yang tersedia.
- Payroll per tahun, bulan, dan kantor dengan rekap kantor serta rincian pegawai.
- Import payroll dari workbook XLSX melalui preview dan validasi sebelum penyimpanan.

### Administrasi aplikasi

- Manajemen user.
- Matriks akses user dengan ringkasan jumlah user, role, jabatan, dan aturan khusus.
- Pengaturan aplikasi dan logo.
- Pengaturan kuota jabatan dengan tiga input: kode_cabang, jabatan_id, dan kuota_pegawai.
- Notifikasi.
- Otorisasi atau approval perubahan data.
- Riwayat pengajuan milik pengguna yang sedang login.
- Pembatasan aksi edit, import, dan hapus untuk role read-only.

### Payroll

- Membaca komponen gaji pegawai dari sheet `SDM` dan rekap kantor/kredit dari `REKAP`.
- Menyimpan setiap periode sebagai batch terpisah; impor ulang membuat batch baru dan mempertahankan batch sebelumnya sebagai riwayat.
- Membatasi rincian payroll menurut izin matriks akses dan cakupan kantor akun.
- Membutuhkan migration payroll baru sebelum menu dapat digunakan. Migration disiapkan, tetapi belum dijalankan.

### Antarmuka

- React dan Inertia.js untuk halaman berbasis data.
- Tailwind CSS dengan komponen UI lokal bergaya shadcn/ui.
- Ikon `lucide-react`.
- Mode light dan dark.
- Layout responsif untuk desktop, tablet, dan mobile.
- Combobox pencarian untuk pilihan data yang panjang.
- Tabel mobile memakai container scroll agar halaman tidak melebar.
- State loading, kosong, error, validasi, dan feedback mengikuti response backend.

## Hak akses ringkas

| Role | Akses utama |
| --- | --- |
| `admin` | Mengelola data operasional, master data, laporan, user, dan pengaturan sesuai route yang tersedia. |
| `superadmin` | Melihat dashboard dan data sesuai kebijakan read-only yang diterapkan pada UI dan backend. |
| `kepala` | Melihat dashboard cabang, data pegawai, dan laporan dalam konteks kantor atau unit kerja. |
| `user` | Melihat Profil Saya dan data personal yang tersedia untuk akun tersebut. |

Route tetap memakai nama dan URL yang sudah berjalan di aplikasi migrasi. Perubahan layout tidak mengubah proses bisnis, nama tabel, relasi, atau data tersimpan.

## Menjalankan di lokal

Gunakan database MySQL lokal. Jangan arahkan `.env` ke database production.

Terminal 1, backend:

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Terminal 2, frontend:

```bash
npm ci
npm run dev
```

Buka `http://localhost:8000`.

Untuk build aset frontend:

```bash
npm run build
```

Untuk menjalankan test backend:

```bash
php artisan test
```

## Konfigurasi lokal

Pasang dependency dari root project, salin `.env.example` menjadi `.env`, lalu isi `APP_KEY` dan koneksi MySQL lokal.

```bash
composer install
npm ci
cp .env.example .env
php artisan key:generate
```

Nilai penting:

```dotenv
APP_ENV=local
APP_URL=http://localhost:8000
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=masq2971_simpeg_dummy
DB_USERNAME=root
DB_PASSWORD=
SSO_ENABLED=false
```

SSO hanya aktif jika `SSO_ENABLED=true` dan `SSO_BASE_URL` diarahkan ke service yang memang disediakan untuk environment lokal. Jangan menyimpan token, password, atau credential production di repository.

## Database

Backend memetakan model Eloquent ke tabel legacy, termasuk tabel seperti:

- `tb_pegawai`
- `tb_user`
- `tb_jabatan`
- `tb_kantor`
- `tb_suamiistri`
- `tb_anak`
- `tb_ortu`
- `tb_pendidikan`
- `tb_diklat`
- `tb_sertifikasi`
- `tb_mutasi`
- `tb_hukuman`
- `tb_config`
- `tb_notifikasi`
- `tb_edit_pending`

Jangan menjalankan `migrate:fresh`, `db:wipe`, truncate, drop table, atau migration destruktif pada database legacy. Schema dan data dipertahankan.

RBAC memakai tabel tambahan `rbac_permissions` dan `rbac_access_rules`. Tabel legacy tidak diubah. Setelah meninjau migration dan memastikan backup database tersedia, jalankan migration tambahan dari root project:

    php artisan migrate

Konfigurasi kuota memakai tabel tambahan kuota_jabatan. Tabel ini tidak menambah atau mengubah kolom pada tb_master_jabatan; setiap baris menyimpan kombinasi unik kode_cabang + jabatan_id serta kuota_pegawai. Dashboard memakai konfigurasi baru ini jika tersedia dan tetap memakai kuota master untuk jabatan yang belum dikonfigurasi.

Matriks dapat dibuka dari menu Data User > Matriks akses. Aturan dapat disimpan untuk role, jabatan, atau ID pegawai. Jika tabel RBAC belum dimigrasikan, aplikasi tetap memakai hak akses legacy sebagai fallback.

Import pegawai tersedia dari menu Data Pegawai > Import Excel. Gunakan template resmi di `public/templates/Template_Import_Pegawai_V2.xlsx`; aplikasi menerima file `.xlsx`, memvalidasi 18 nama kolom, menampilkan preview, lalu menyimpan setelah dikonfirmasi. Menu import lain dan seluruh tombol ekspor laporan juga menggunakan `.xlsx` agar format file konsisten.

## Pemeriksaan sebelum perubahan

1. Pastikan `.env` memakai MySQL lokal.
2. Pastikan service MySQL lokal aktif.
3. Jalankan `php artisan test` dari root project.
4. Jalankan `npm run build` dari root project.
5. Uji login dan route sesuai role.
6. Uji perubahan data pada salinan atau database lokal, bukan production.

Repository ini berisi aplikasi SIMPEG Refactor mandiri; deploy dengan document root diarahkan ke folder `public/`.

## Efisiensi template payroll dan pembersihan preview

Template import payroll menulis baris worksheet melalui file sementara, sehingga seluruh baris dan salinan sheet contoh tidak ditahan di RAM sekaligus. File sementara dibersihkan setelah workbook selesai dibuat, termasuk saat proses gagal. Dropdown, formula, header, dan referensi database tetap mengikuti alur import yang sama.

Statistik masa kerja dan pendidikan dashboard dihitung dengan agregasi SQL. Hasilnya tetap membaca database terbaru dan mengikuti filter kantor; tidak ada penundaan pembaruan akibat cache lintas request.

Upload foto pegawai/profil baru otomatis diperkecil maksimal 600 piksel pada sisi terpanjang dan dikompres ke WebP jika GD server mendukungnya. Server tanpa encoder WebP tetap menyimpan JPEG; `PROFILE_PHOTO_FORMAT=jpeg` juga tersedia sebagai mode kompatibilitas. JPG, PNG, GIF, dan WebP diterima sebagai input. Foto lama tetap dapat dibaca dan tidak dikonversi massal. Pengajuan perubahan foto tetap mengikuti proses persetujuan yang sama.

Scheduler menjalankan `imports:prune-previews --execute --hours=24 --batch=500` setiap hari pukul 03.30 menurut zona waktu aplikasi. Pastikan cron Laravel `schedule:run` yang sudah digunakan server tetap aktif. Pembersihan hanya mencakup file XLSX bernama UUID di direktori preview import yang ditentukan; file kurang dari 24 jam, subdirektori, dokumen pegawai, dan riwayat payroll tidak dihapus. Tidak ada migration tambahan untuk perubahan ini.

Untuk memeriksa kandidat tanpa menghapus file:

```bash
php artisan imports:prune-previews
```

## Deploy

Deployment menggunakan release terpisah dan symlink `current`. Dengan pola ini, folder repository bukan document root, file `.env` dan data runtime tidak ikut tertimpa, serta release baru tidak diaktifkan sebelum dependency dan struktur Laravel lolos pemeriksaan.

Jalankan perintah berikut di server melalui SSH, bukan di terminal Mac lokal. Jangan menjalankan `git clone ... .` di dalam folder aplikasi yang sudah berisi file. Script akan menyimpan clone Git di folder internal `.deploy/repository` dan membuat release di `.deploy/releases`.

### Prasyarat server

- PHP `8.4.1` atau lebih baru; branch `main` saat ini mensyaratkan PHP `^8.4.1`. PHP `8.3.6` belum kompatibel.
- Extension PHP: `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo`, `pdo_mysql`, `session`, `tokenizer`, `xml`, dan `zip`.
- Composer, Node.js/npm, Git, dan akses clone ke repository.
- Database MySQL aktif dan `.env` server sudah berisi konfigurasi database yang benar.

Siapkan folder data bersama satu kali. Jika folder aplikasi sudah berisi deployment lama, jangan dihapus sebelum backup dan verifikasi; buat folder `shared` di sampingnya:

```bash
mkdir -p /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/public/uploads
cp /path/backup/.env /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/.env
chmod 640 /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/.env
```

Jika `.env` masih berada di folder deployment lama, salin file tersebut ke `shared/.env` setelah memastikan isinya benar. Jangan commit `.env` ke GitHub.

### Deploy manual yang aman

Di server:

```bash
cd /tmp
git clone --branch main --single-branch https://github.com/AdhiKusuma/SimpegV2.git simpegv2-deploy
cd simpegv2-deploy

# Ganti PHP_BIN dengan binary PHP 8.4 milik server aaPanel.
APP_DIR=/www/wwwroot/devsimpeg.bkkjateng.co.id \
PHP_BIN=/www/server/php/84/bin/php \
DEPLOY_BRANCH=main \
bash deploy/server-deploy.sh
```

Jika path PHP 8.4 berbeda, cari dari aaPanel atau jalankan `command -v php` setelah memilih versi PHP untuk site tersebut. Composer juga harus menggunakan runtime PHP yang sama; jika Composer global masih memakai PHP 8.3, gunakan `COMPOSER_BIN` yang sesuai, misalnya wrapper Composer yang dijalankan dengan PHP 8.4.

Script akan berhenti sebelum switch `current` apabila PHP belum sesuai, extension kurang, `.env` tidak ada, `vendor/autoload.php` tidak terbentuk, build frontend gagal, atau database tidak dapat diakses. Script hanya menjalankan migration biasa dengan `--force`; jangan gunakan `migrate:fresh` atau `db:wipe`. Backup database sebelum migration tetap wajib.

Setelah deploy berhasil, pastikan file inti ada:

```bash
test -f /www/wwwroot/devsimpeg.bkkjateng.co.id/current/public/index.php && echo 'public OK'
test -f /www/wwwroot/devsimpeg.bkkjateng.co.id/current/vendor/autoload.php && echo 'vendor OK'
```

Atur document root domain di aaPanel tepat ke:

```text
/www/wwwroot/devsimpeg.bkkjateng.co.id/current/public
```

Jangan arahkan domain ke `/www/wwwroot/devsimpeg.bkkjateng.co.id`, `backend`, atau folder repository. Error `public/../vendor/autoload.php` sebelumnya terjadi karena document root menunjuk ke deployment lama yang belum memiliki `vendor`, bukan ke release Laravel yang sudah dibangun.

Untuk pemeriksaan lokal sebelum push:

```bash
composer check-platform-reqs
php artisan test
git diff --check
```

Build asset lokal jika diperlukan:

```bash
npm ci --no-audit --no-fund
npm run build
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### Otomasi pull dan deploy branch `main`

Repository menyediakan workflow `.github/workflows/deploy-main.yml`. Setiap push ke branch `main` akan:

1. memvalidasi source dan lock file;
2. mengambil commit branch `main` di server;
3. membuat release baru secara terpisah;
4. menjalankan `composer install --no-dev`, `npm ci`, dan `npm run build`;
5. menjalankan migration Laravel dengan `--force` tanpa perintah destruktif;
6. membersihkan dan membangun cache Laravel; lalu
7. mengganti symlink `current` secara atomic.

Runtime data tetap berada di `shared`, sehingga `.env`, foto/logo di `public/uploads`, session, log, dan cache tidak ikut tertimpa saat pull. Workflow tidak menyimpan password server atau password database di repository.

Karena `10.0.2.2` adalah alamat private/LAN, workflow menggunakan runner `self-hosted` di server atau jaringan yang sama. GitHub-hosted runner (`ubuntu-latest`) tidak dapat membuka SSH ke alamat tersebut. Jangan mengubahnya menjadi runner publik hanya untuk mengatasi masalah jaringan; pasang GitHub Actions Runner pada server/jaringan internal dengan user non-root, lalu gunakan label `self-hosted`, `linux`, dan `x64`.

#### Persiapan satu kali di server

Jalankan sebagai root atau melalui terminal aaPanel, bukan dari user aplikasi biasa:

```bash
mkdir -p /www/wwwroot/devsimpeg.bkkjateng.co.id/shared
cp /path/backup/.env /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/.env
mkdir -p /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/public/uploads
chown -R adi:www /www/wwwroot/devsimpeg.bkkjateng.co.id
chmod 640 /www/wwwroot/devsimpeg.bkkjateng.co.id/shared/.env
```

Atur document root domain ke:

```text
/www/wwwroot/devsimpeg.bkkjateng.co.id/current/public
```

Pastikan server memiliki PHP yang sesuai `composer.json` (saat ini PHP `^8.4.1`), Composer, Node.js/npm, Git, dan akses read-only ke repository GitHub. Jika repository private, pasang deploy key GitHub di server atau gunakan `DEPLOY_REPO_URL` yang sudah memiliki akses; jangan menaruh token di file yang di-commit. Deploy akan gagal dengan pesan yang jelas bila versi PHP server masih di bawah `8.4.1`.

#### Secrets GitHub yang wajib

Tambahkan pada repository settings → Secrets and variables → Actions:

- `DEPLOY_SSH_KEY`: private key khusus deploy, tanpa passphrase interaktif;
- `DEPLOY_KNOWN_HOSTS`: output host key server yang sudah diverifikasi, bukan hasil `ssh-keyscan` tanpa pemeriksaan.

Workflow menggunakan host `10.0.2.2`, user `adi`, path `/www/wwwroot/devsimpeg.bkkjateng.co.id`, dan branch `main`. Jangan memasukkan password SSH atau database ke YAML. Jika runner berada langsung di server, SSH tetap harus menggunakan key khusus deploy dan user non-root.

Push normal:

```bash
git push origin main
```

Untuk production, buat workflow terpisah dengan approval environment dan backup database wajib sebelum migration.

### Sinkronisasi status setelah pengangkatan

Jalankan `php artisan migrate --force` saat memasang perubahan ini. Migration hanya menambah tabel `employee_appointment_statuses` untuk menyimpan status sebelum sinkronisasi; tidak mengubah status pegawai lama.

Tambah/import pengangkatan dan koreksi TMT menyinkronkan `tb_pegawai.status_kepeg` secara transaksional berdasarkan pengangkatan terbaru dengan TMT yang sudah berlaku. TMT mendatang menunggu tanggal berlakunya. Jadwal `employees:sync-appointment-status --tracked --execute` berjalan pukul 00.05 melalui scheduler Laravel dan hanya memproses pegawai yang sudah dilacak. Pastikan cron `schedule:run` aktif. Berakhirnya kontrak tidak otomatis menonaktifkan pegawai atau mengembalikannya menjadi Outsourcing; keputusan penonaktifan tetap melalui alur yang sudah ada.

Untuk memperbaiki data lama, periksa preview per pegawai terlebih dahulu, misalnya:

```bash
php artisan employees:sync-appointment-status --employee=138-056
```

Jika hasil preview benar, simpan perubahan:

```bash
php artisan employees:sync-appointment-status --employee=138-056 --execute
```

Untuk seluruh pegawai, hilangkan opsi `--employee`. Preview menampilkan ID dan status sebelum/sesudah hanya untuk pegawai yang perlu berubah:

```bash
php artisan employees:sync-appointment-status
```

Setelah daftar perubahan ditinjau, jalankan sinkronisasi massal:

```bash
php artisan employees:sync-appointment-status --execute
```

Pemrosesan dilakukan per 200 pegawai. Pegawai tanpa riwayat pengangkatan tetap memakai status yang ada. Pengangkatan mendatang belum mengubah status, tetapi saat eksekusi massal didaftarkan untuk ditangani scheduler ketika TMT tiba. Pegawai yang statusnya sudah sesuai tidak dihitung sebagai perubahan.

Menghapus pengangkatan memilih kembali riwayat efektif sebelumnya, atau status asli yang telah disimpan jika tidak ada lagi riwayat efektif. Koreksi manual yang berbeda dari status terakhir hasil sinkronisasi tidak dipulihkan secara paksa saat tidak ada riwayat efektif. ID pegawai, TMT kerja awal, kantor, data payroll, dan status aktif/nonaktif tidak diubah oleh sinkronisasi ini.
