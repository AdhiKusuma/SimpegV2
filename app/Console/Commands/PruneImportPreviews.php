<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PruneImportPreviews extends Command
{
    protected $signature = 'imports:prune-previews
        {--hours=24 : Usia minimum file preview (minimal 24 jam)}
        {--batch=500 : Jumlah maksimum file per eksekusi}
        {--execute : Hapus file kedaluwarsa; default hanya dry-run}';

    protected $description = 'Membersihkan file preview XLSX kedaluwarsa tanpa menyentuh dokumen pegawai atau data payroll.';

    private const DIRECTORIES = [
        'employee-import-previews', 'jabatan-import-previews', 'data-import-previews',
        'mutasi-import-previews', 'pengangkatan-import-previews',
        'pelanggaran-import-previews', 'biaya-pendidikan-import-previews',
    ];

    public function handle(): int
    {
        // Preview tokens expire in 20 minutes. A minimum one-day grace period
        // also protects files belonging to an upload/import still in progress.
        $cutoff = now()->subHours(max(24, (int) $this->option('hours')))->timestamp;
        $limit = min(10000, max(1, (int) $this->option('batch')));
        $disk = Storage::disk('local');
        $count = 0;
        $bytes = 0;
        foreach (self::DIRECTORIES as $directory) {
            // Flysystem listing is lazy and nonrecursive: never load or scan
            // permanent uploads, payroll histories, or all storage into RAM.
            foreach ($disk->getDriver()->listContents($directory, false) as $file) {
                $path = $file->path();
                if (! $file->isFile() || pathinfo($path, PATHINFO_EXTENSION) !== 'xlsx'
                    || ! Str::isUuid(pathinfo($path, PATHINFO_FILENAME))
                    || $file->lastModified() === null || $file->lastModified() >= $cutoff) {
                    continue;
                }
                if ($this->option('execute') && ! $disk->delete($path)) {
                    $this->error('File preview kedaluwarsa tidak dapat dihapus.');
                    return self::FAILURE;
                }
                $count++;
                $bytes += $file->fileSize() ?? 0;
                if ($count >= $limit) { break 2; }
            }
        }
        $this->info(sprintf('%s file preview (%s MB) %s.', number_format($count), number_format($bytes / 1048576, 2),
            $this->option('execute') ? 'dibersihkan' : 'dapat dibersihkan'));
        if (! $this->option('execute')) { $this->comment('Dry-run: tidak ada file yang dihapus. Tambahkan --execute untuk menjalankan.'); }
        return self::SUCCESS;
    }
}
