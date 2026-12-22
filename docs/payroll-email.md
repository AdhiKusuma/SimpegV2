# Pengiriman email slip gaji

Buka **Payroll → Publikasi Slip → Pengiriman Email**. Pilih periode dan semua penerima dalam cakupan akses, beberapa kantor, beberapa pegawai, atau beberapa jabatan. Pemilihan kantor, pegawai, dan jabatan dilakukan melalui modal pencarian dengan checkbox; hasilnya diringkas di formulir utama. Edit pesan, periksa penerima dan pratinjau email, lalu konfirmasi untuk memasukkan ke antrean. Pengiriman menggunakan email pada master pegawai yang memiliki akun aktif.

## Perilaku

- Lampiran PDF memakai template, data, dan nominal slip gaji yang sama dengan Files. Tidak ada perhitungan gaji baru atau perubahan nilai payroll.
- Hanya payroll aktif yang sudah dipublikasikan/tersedia di Files yang dikirim. Pengiriman notifikasi SIMPEG yang sudah ada tetap terpisah.
- Satu PDF dibuat dalam memori untuk satu penerima, kemudian dilepas. Database menyimpan metadata antrean/status, bukan PDF. Tidak ada arsip PDF permanen.
- Semua batch dan worker memakai satu jalur pengiriman dengan jeda minimal enam detik, serta batas global maksimal 50 percobaan per jendela 300 detik. Kecepatan aktual dapat lebih lambat bergantung waktu pembuatan PDF dan respons SMTP.
- Email kosong/tidak valid, akun tidak aktif, dan email yang dipakai bersama beberapa pegawai dilewati. Email bersama perlu dikoreksi pada master terlebih dahulu agar slip rahasia tidak terkirim ke penerima yang ambigu.
- Penerima, alamat email, kantor, publikasi, izin pengirim, dan cakupan kantor diperiksa kembali saat worker memproses. Perubahan data dapat menyebabkan penerima dilewati.
- Subjek, pesan, tombol, dan tanda tangan disalin ke batch. Perubahan template default tidak mengubah batch yang telah dibuat.
- Duplikasi pegawai/periode dicegah untuk status menunggu, diproses, diterima SMTP, dan perlu diperiksa. Kirim ulang memerlukan pilihan eksplisit dan alasan.
- Status **Diterima SMTP** bukan konfirmasi email telah masuk inbox. Laporan gagal antar dapat dibaca lewat IMAP jika pemantauan bounce diaktifkan; tidak ada pelacakan baca/inbox.
- Jika SMTP timeout atau worker terhenti setelah mengklaim penerima, status menjadi **Perlu diperiksa**. Periksa log penyedia email terlebih dahulu; bila diperlukan buat batch kirim ulang dengan memilih pegawai terkait. Status tersebut tidak diulang otomatis. Penolakan permanen SMTP dengan kode enhanced status yang jelas ditandai **Gagal diantar**.
- **Ulangi yang gagal** hanya memproses kegagalan sebelum tahap SMTP, tidak mengulang email yang sudah diterima SMTP atau yang belum pasti hasilnya.
- Jeda/batal menghentikan penerima yang belum diproses; satu email yang sedang berjalan mungkin tetap selesai.
- Email uji juga masuk antrean global, menggunakan data contoh tanpa PDF/data gaji pegawai. Menekan tombol uji benar-benar mengirim satu email ke alamat uji yang dimasukkan.
- Riwayat menampilkan 30 batch terakhir; rincian penerima dipaginasi 50 baris. Progres diperbarui setiap 20 detik saat halaman aktif, dan tersedia tombol Perbarui.

## Retensi dan hapus riwayat

Scheduler yang sudah menjalankan `schedule:run` setiap menit otomatis memanggil `payroll:prune-email-history --days=90 --execute` setiap hari pukul 03:45 WIB. Tidak perlu menambahkan cron kedua.

- Detail batch terminal berumur lebih dari 90 hari dibersihkan maksimal 20 batch per eksekusi. Batch lain diproses pada eksekusi berikutnya. Penyalinan catatan ringkas memakai chunk 200 baris agar penggunaan memori terbatas.
- Batch menunggu, diproses, dijeda, memiliki penerima gagal yang masih dapat dicoba ulang, atau hasil SMTP belum pasti dilindungi. Batch dengan penerima yang masih diklaim worker atau percobaan kurang dari lima menit juga tidak dihapus, agar penghitung pembatas pengiriman tetap akurat.
- Penghapusan membuang metadata detail penerima dan snapshot template. Tabel `payroll_email_receipts` mempertahankan satu catatan kecil pegawai/periode yang telah diterima SMTP, tanpa nama, alamat email, isi pesan, atau PDF. Catatan ini dipakai untuk mencegah kirim ganda dan tetap dapat dilewati melalui mekanisme kirim ulang dengan alasan.
- Email uji, penerima yang dilewati, dan penerima yang dibatalkan tidak membuat catatan kirim berhasil.
- Tombol **Bersihkan riwayat** mendukung umur 30/90/180/365 hari. Ikon hapus per batch tersedia untuk batch yang aman dibersihkan; batch terminal yang baru selesai harus melewati lima menit terlebih dahulu.
- **Hapus khusus** tersedia per batch terminal dengan status **Perlu diperiksa**, setelah lima menit dan tidak sedang diklaim worker. Memerlukan pratinjau serta dua konfirmasi. Hasil belum pasti tetap disimpan sebagai penanda pegawai/periode dengan `accepted_at` kosong, sehingga tidak dianggap bukti berhasil dan tetap mencegah kirim ganda. Pembersihan otomatis/bulk tetap melindungi status ini; antrean aktif dan kegagalan yang bisa dicoba ulang tetap tidak dihapus.
- Penghapusan manual membutuhkan pratinjau jumlah batch/penerima dan konfirmasi. Hasil pratinjau yang berubah harus diperiksa ulang. Izin `payroll.email.history.clear` diberikan ke admin secara default; role lain tetap mengikuti matriks akses dan cakupan kantornya. Penghapusan detail bersifat permanen. Data payroll, publikasi, slip di Files, dan template default tidak dihapus.

Migrasi tambahan wajib diterapkan sebelum pembersihan tersedia:

```sh
php artisan migrate --path=database/migrations/2026_12_22_160000_create_payroll_email_receipts_table.php --force
```

Untuk memeriksa tanpa menghapus:

```sh
php artisan payroll:prune-email-history
```

Untuk menjalankan satu putaran pembersihan manual dari CLI:

```sh
php artisan payroll:prune-email-history --days=90 --execute
```

## Pengiriman berdasarkan jabatan

Pilih tujuan **Pilih jabatan**, cari dan centang satu atau beberapa jabatan aktif, lalu tekan **Gunakan pilihan**. Pegawai yang cocok dari jabatan-jabatan tersebut digabung tanpa menggandakan penerima. Jabatan mengikuti baris `tb_jabatan` berstatus Aktif dengan ID terbaru per pegawai, konsisten dengan resolver Files. Jabatan historis/nonaktif tidak dipakai untuk menentukan penerima.

Daftar jabatan dan jumlah pegawai berasal dari pegawai yang memiliki payroll aktif dalam cakupan akses. Penerima akhir tetap diperiksa untuk periode terpilih, publikasi slip, akun, dan email. Cakupan kantor tetap diterapkan; memilih jabatan tidak memperluas izin. Perubahan jabatan yang mengubah penerima setelah pratinjau mewajibkan pratinjau ulang. Batch menyimpan daftar penerima pada saat dikonfirmasi; pegawai baru yang kemudian berpindah ke jabatan tersebut tidak otomatis ditambahkan ke batch lama.

## Editor template

Tombol **Edit template** membuka modal dengan dokumen di kiri dan panel format di kanan. Subjek, isi, dan tanda tangan dapat diubah di modal. Sakelar **Tombol dalam email** mengatur apakah tautan ke Files ditampilkan. Kondisi awal nonaktif, termasuk template lama tanpa nilai `button_enabled`. Saat diaktifkan, teks tombol dapat diubah dan terlihat pada dokumen editor. Pilihan berlaku pada pratinjau, email uji, dan email pegawai. Lampiran PDF tetap dikirim baik tombol aktif maupun nonaktif. Sakelar ikut disimpan dalam template default atau snapshot batch; mengubah default tidak mengubah batch yang sudah dibuat. Gunakan **Gunakan template** untuk menerapkan ke formulir pengiriman; **Batal** atau tombol tutup mengabaikan perubahan modal. **Simpan sebagai default** di halaman utama menyimpan template untuk pengiriman berikutnya sesuai hak akses.

Editor mendukung tebal, miring, garis bawah, daftar poin/nomor, tautan, undo/redo, dan penyisipan variabel otomatis. Warna kertas dan pilihan font merupakan preferensi tampilan editor saja, tidak mengubah desain email yang diterima pegawai. Pada layar kecil, panel pengaturan tersusun di bawah dokumen dan tombol penerapan tetap tersedia di bagian bawah modal.

## Hak akses

Permission baru: `payroll.email.send` dan `payroll.email.template.manage`. Admin mendapat keduanya secara default. Role lain dapat diberi akses melalui matriks RBAC; pengiriman juga mensyaratkan `payroll.view` dan selalu mengikuti cakupan kantor dari Files. Pengelolaan template default membutuhkan permission tersendiri. Pengguna biasa tetap mengakses slip miliknya melalui Files.

## Aktivasi server

Setelah kode tersedia di server, instal dependency frontend dengan pengguna build yang memiliki izin tulis pada `node_modules` dan `public/build`, lalu:

```sh
php artisan migrate --path=database/migrations/2026_12_22_120000_create_payroll_email_tables.php --force
php artisan migrate --path=database/migrations/2026_12_22_160000_create_payroll_email_receipts_table.php --force
npm ci
npm run build
php artisan optimize:clear
php artisan optimize
php artisan queue:restart
```

Migrasi ini menambahkan tabel email/catatan ringkas dan indeks retensi. Tabel queue Laravel `jobs` juga harus sudah tersedia. Jangan memakai `migrate:fresh` pada database yang berisi data.

Konfigurasi SMTP di `.env` server (gunakan password asli melalui pengaturan server, jangan masukkan password ke Git):

```dotenv
APP_URL=https://devsimpeg.bkkjateng.co.id
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=bkkjateng.co.id
MAIL_PORT=465
MAIL_USERNAME=payroll@bkkjateng.co.id
MAIL_PASSWORD="ISI_PASSWORD_ASLI_DI_SERVER"
MAIL_FROM_ADDRESS="payroll@bkkjateng.co.id"
MAIL_FROM_NAME="Payroll BKK Jateng"
```

Konfigurasi lama `MAIL_ENCRYPTION=ssl` juga dikenali bila `MAIL_SCHEME` belum diset. Untuk port 465, skema yang dipakai adalah `smtps`. Konfigurasi `APP_URL` menentukan tujuan tombol Files dalam email. Setelah mengubah `.env`, jalankan kembali `php artisan optimize:clear`, `php artisan optimize`, dan `php artisan queue:restart`.

Jalankan worker **khusus** melalui Supervisor/aaPanel Process Daemon dengan working directory aplikasi dan user `www`:

```sh
/www/server/php/84/bin/php artisan queue:work payroll-mail --queue=payroll-mail --sleep=1 --tries=1 --timeout=60 --max-jobs=100 --max-time=3600 --memory=192
```

Aktifkan autorestart agar worker hidup kembali setelah mencapai batas pekerjaan/waktu/memori. Koneksi queue `payroll-mail` selalu menggunakan database, termasuk jika `QUEUE_CONNECTION` aplikasi diset `sync`. `retry_after=180` lebih panjang daripada timeout worker dan lease pemrosesan. Worker default tanpa koneksi/queue ini tidak memproses email payroll.

Pastikan scheduler Laravel berjalan setiap menit. Jika sudah ada cron `schedule:run`, gunakan yang ada; jangan membuat cron duplikat. Contoh aaPanel:

```cron
* * * * * cd /www/wwwroot/devsimpeg.bkkjateng.co.id && /www/server/php/84/bin/php artisan schedule:run >> /dev/null 2>&1
```

Scheduler akan menjaga antrean tetap berjalan dan menandai proses yang terhenti tanpa mengirim ulang secara otomatis. Untuk memicu pemeriksaan antrean secara manual:

```sh
php artisan payroll:dispatch-emails
```

Pemeriksaan konfigurasi di UI tidak menguji koneksi SMTP. Mulai dari email uji ke alamat internal, periksa hasilnya di inbox dan log penyedia SMTP, kemudian kirim ke satu pegawai sebelum pengiriman massal. Batas penyedia SMTP dapat lebih rendah daripada batas aplikasi.

## Ukuran dialog dan pilihan

Dialog email uji dibatasi 32rem, pratinjau email 48rem, dan rincian penerima 68rem. Semua mengikuti lebar viewport pada mobile. Editor memakai ruang lebih besar karena memuat dokumen dan panel format. Dropdown periode, tujuan, dan font editor memakai combobox SIMPEG. Menu combobox di dalam dialog ditampilkan pada lapisan dialog agar bisa dipilih dan tidak tertutup backdrop.

## Pengujian lokal

Tes menggunakan database SQLite dalam memori, Mail fake, Queue fake, dan data sintetis; tidak mengirim email nyata atau mengubah data payroll lokal.

```sh
APP_CONFIG_CACHE=/tmp/simpeg-payroll-email-tests.php php artisan test --compact --filter='PayrollEmailTest|PayrollWorkflowTest'
npm run build
```

## Laporan gagal antar (bounce)

Setiap email baru diberi `Message-ID` acak dan disimpan sebelum SMTP dimulai. DSN standar RFC 3464 dicocokkan dengan **Message-ID asli dan alamat penerima**, bukan hanya alamat/subject. Tidak ada pencocokan retroaktif untuk email lama tanpa ID pelacakan. Laporan yang tidak menyertakan ID asli, tidak terstruktur, ambigu, atau tidak cocok diabaikan. Ketiadaan laporan gagal **bukan bukti** email masuk inbox/dibaca.

- **Gagal diantar**: laporan gagal permanen, misalnya `5.2.2` inbox penuh, `5.1.1` alamat tidak ditemukan, `5.2.1` mailbox tidak aktif, `5.3.4` email terlalu besar, `5.7.x` kebijakan penerima. Penolakan SMTP langsung 550–554 dengan enhanced status 5.x.x juga bisa ditandai tanpa menunggu IMAP.
- **Pengantaran tertunda**: DSN `delayed` dengan kode 4.x.x; server email mungkin masih mencoba. Tidak dikirim ulang otomatis, tidak dapat dibersihkan selagi tertunda. Laporan gagal akhir bisa menggantikan status ini; laporan terlambat/berulang tidak membalik kegagalan akhir.
- Buka **Rincian** batch untuk penyebab. Hanya kategori aman/kode DSN dan waktu penerimaan laporan disimpan; isi bounce, diagnostik mentah, email lengkap, lampiran, dan kredensial tidak disimpan dalam log/database.
- Kirim ulang tetap memerlukan opsi kirim ulang dengan alasan. Status gagal antar tidak ikut tombol **Ulangi yang gagal** (yang khusus kegagalan persiapan). Pembersihan riwayat terminal tetap menyimpan penanda pencegah kirim ganda.

### Aktivasi di server

1. Terapkan migrasi `2026_12_22_170000_add_payroll_email_delivery_tracking.php`, build frontend, bersihkan cache konfigurasi, lalu restart worker email.
2. Pastikan ekstensi **IMAP** tersedia pada PHP CLI yang dipakai scheduler (pada PHP 8.4 IMAP adalah ekstensi terpisah). Periksa dengan `/www/server/php/84/bin/php -r 'echo extension_loaded("imap") ? "IMAP tersedia\n" : "IMAP belum tersedia\n";'`. Instal/aktifkan melalui administrator server bila belum tersedia.
3. Lengkapi `.env` dengan host IMAPS yang benar dan sertifikatnya cocok. Jangan memakai URL webmail sebagai host tanpa memastikan layanan IMAP-nya. Jangan menonaktifkan verifikasi TLS.

```dotenv
PAYROLL_BOUNCE_ENABLED=true
PAYROLL_BOUNCE_HOST=HOST_IMAP_DARI_ADMIN_EMAIL
PAYROLL_BOUNCE_PORT=993
PAYROLL_BOUNCE_FOLDER=INBOX
```

Secara default, username/password memakai `MAIL_USERNAME`/`MAIL_PASSWORD`, dan alamat return-path memakai `MAIL_FROM_ADDRESS`. Jika memakai mailbox bounce khusus, set `PAYROLL_BOUNCE_USERNAME`, `PAYROLL_BOUNCE_PASSWORD`, serta `PAYROLL_BOUNCE_ADDRESS` di server saja. Pastikan penyedia SMTP mengizinkan return-path tersebut dan benar-benar mengirim DSN ke mailbox yang dipantau; penyedia bisa menulis ulang envelope sender. Jangan mengubah password lewat aplikasi.

```sh
runuser -u www -- /www/server/php/84/bin/php artisan optimize:clear
runuser -u www -- /www/server/php/84/bin/php artisan payroll:sync-email-bounces
systemctl restart simpeg-payroll-mail.service
```

Scheduler yang sudah ada memanggil sinkronisasi setiap menit di background; tidak perlu cron baru. IMAP dibuka read-only dengan TLS tervalidasi, memakai PEEK, tanpa menandai terbaca, menghapus pesan, atau mengunduh PDF. Setiap proses membaca maksimal 50 UID, hanya bagian DSN/header maksimum 64 KiB; email lebih dari 256 KiB dilewati. Cursor UID dan UIDVALIDITY disimpan, sehingga mailbox tidak dipindai penuh berulang-ulang. Koneksi awal/pergantian mailbox/UIDVALIDITY mulai dari 500 UID terbaru (hingga 10 putaran untuk mengejar); pakai mailbox khusus agar laporan tidak bercampur lalu lintas lain. Laporan dalam format nonstandar perlu adapter tambahan sesuai contoh penyedia, bukan ditebak dari teks bebas.

UI menampilkan apakah pemantauan belum aktif, terakhir berhasil diperiksa, atau koneksi bermasalah. Belum ada pengujian koneksi IMAP/DSN nyata tanpa konfigurasi server; pengujian lokal memakai laporan sintetis dan mailbox mock. Jangan menguji dengan mengirim massal ke pegawai.

Referensi implementasi: [format DSN RFC 3464](https://www.rfc-editor.org/rfc/rfc3464), [PHP IMAP body parts](https://www.php.net/manual/en/function.imap-fetchbody.php).
