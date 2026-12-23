# Penerima publikasi slip di SIMPEG

Menu **Payroll → Publikasi Slip → Publikasi di SIMPEG** menyediakan tombol **Atur penerima & waktu** untuk batch yang belum selesai dipublikasikan. Tujuan: seluruh pegawai dalam batch, pilihan kantor, jabatan aktif terbaru, atau pegawai. Pilihan menggunakan dialog yang sama dengan pengiriman email: pencarian, centang, dan paginasi 30 pilihan. Jadwal mengikuti WIB.

Setelah memilih tujuan/waktu, klik **Periksa penerima**, centang konfirmasi, lalu **Publikasikan** atau **Jadwalkan publikasi**. Pemeriksaan tidak mengirim notifikasi atau mengubah akses slip. Perubahan pilihan jabatan/pegawai di antara preview dan konfirmasi meminta pemeriksaan ulang. Setelah konfirmasi, ID pegawai disimpan sebagai snapshot; perpindahan jabatan berikutnya tidak otomatis menambah/mengganti penerima jadwal tersebut.

## Perilaku dan kompatibilitas

- Publikasi membuka slip dalam **Files**, daftar periode, akses PDF/ZIP dan kandidat email hanya untuk pegawai terpilih. Tidak ada email yang dikirim oleh aksi publikasi SIMPEG.
- Publikasi sebagian dapat dilanjutkan melalui **Tambah penerima publikasi**. Catatan terpublikasi bersifat kumulatif per pegawai/batch. Penerima sebelumnya tetap memiliki akses saat kelompok baru dijadwalkan, dibatalkan, atau gagal.
- Notifikasi baru dikirim ke akun lokal yang terkait. Pegawai tanpa akun tetap termasuk penerima publikasi dan dapat melihat slip setelah akun terhubung. Notifikasi tidak diulang untuk penerima yang sudah dicatat terpublikasi, termasuk bila notifikasi lamanya telah dibersihkan. Tidak ada pengiriman notifikasi tertunda otomatis untuk akun yang baru terhubung; slip tetap tersedia lewat Files.
- Batch lama yang sudah berstatus terkirim sebelum fitur ini tetap terbuka untuk seluruh pegawai dalam batch, dengan aturan akses lama. Akses tersebut tidak dipersempit oleh fitur baru. Tombol pengiriman/jadwal lama tanpa parameter pilihan tetap menggunakan penerima tersimpan (atau seluruh batch untuk data lama).
- Izin pengelolaan tetap `payroll.import`, tampilan mengikuti `payroll.view`. Pemeriksaan seluruh kantor dalam batch tetap berlaku; role terbatas tidak dapat mengubah batch campuran kantor di luar aksesnya. Pilihan hanya berasal dari pegawai payroll batch terkait.
- Worker jadwal mengecek kembali izin pengelola dan status import aktif untuk publikasi dengan snapshot pilihan. Batch terkunci saat diproses agar publikasi paralel tidak menggandakan notifikasi. Job lama tidak menghidupkan kembali jadwal yang dibatalkan/dihapus.
- Hapus riwayat publikasi tetap mencabut akses publikasi tersebut dan menghapus notifikasi terkait sesuai alur lama; master payroll tidak dihapus. Rekaman publikasi tidak digandakan per kelompok, dan tampilan menampilkan tujuan terakhir serta total pegawai yang sudah terpublikasi.

## Deploy

Tidak ada dependency baru. Terapkan migrasi tambahan, build frontend, bersihkan cache dan restart worker publikasi yang sudah ada:

```sh
php artisan migrate --path=database/migrations/2026_12_23_090000_add_payroll_publication_audiences.php --force
npm run build
php artisan optimize:clear
php artisan queue:restart
```

Scheduler `payroll:dispatch-publications` yang sudah ada tetap dipakai. Tidak perlu cron baru. Migrasi hanya menambah kolom pilihan dan tabel penerima, tidak mempublikasikan slip atau mengirim notifikasi. Rollback migrasi ini setelah memakai publikasi parsial menghilangkan pembatasan penerima baru; jangan rollback skema tanpa rencana pemulihan data dan akses yang sesuai.
