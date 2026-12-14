<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImportBusinessDump extends Command
{
    protected $signature = 'simpeg:import-business-dump {file : Path to SQL dump} {--apply : Apply after preview and backup} {--simulate : Run all writes in a rolled-back transaction}';

    protected $description = 'Replace employee-owned business records from a SQL dump without changing schema';

    private const OWNED = [
        'tb_anak' => 'id_anak', 'tb_diklat' => 'id_diklat',
        'tb_hukuman' => 'id_hukum', 'tb_mutasi' => 'id_mutasi', 'tb_ortu' => 'id_ortu',
        'tb_pendidikan' => 'id_pendidikan', 'tb_sertifikasi' => 'id_sertif',
        'tb_suamiistri' => 'id_si',
    ];

    private const REFERENCE = [
        'tb_ref_pelaksana' => 'id', 'tb_ref_pengembangan' => 'id',
        'tb_biaya_pendidikan' => 'biaya_id', 'tb_master_jabatan' => 'kode_jabatan',
        'tb_master_pekerjaan' => 'id_pekerjaan', 'tb_masteresl' => 'id_masteresl',
        'tb_mastergol' => 'id_mastergol', 'tb_ref_jabatan' => 'kode_jabatan',
    ];

    private const FULL_REPLACE = ['tb_angkat' => 'id_angkat'];

    public function handle(ImportEmployeeDump $parser): int
    {
        $path = (string) $this->argument('file');
        if (! is_readable($path)) {
            $this->error('Dump SQL tidak dapat dibaca.');

            return self::FAILURE;
        }
        $tables = array_merge(self::REFERENCE, self::OWNED, self::FULL_REPLACE);
        $source = array_fill_keys(array_keys($tables), []);
        $sourceEmployees = [];
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuka dump.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                if (! preg_match('/^INSERT INTO `([^`]+)` \((.*?)\) VALUES \((.*)\);\s*$/s', $line, $matches)) {
                    continue;
                }
                $table = $matches[1];
                if ($table !== 'tb_pegawai' && ! isset($tables[$table])) {
                    continue;
                }
                $columns = array_map(fn (string $column): string => trim($column, ' `'), explode(',', $matches[2]));
                $values = $parser->parseValues($matches[3]);
                if (count($columns) !== count($values)) {
                    throw new RuntimeException('Jumlah kolom tidak sesuai: '.$table);
                }
                $row = array_combine($columns, $values);
                if ($table === 'tb_pegawai') {
                    $sourceEmployees[(string) $row['id_peg']] = true;
                } else {
                    $source[$table][] = $row;
                }
            }
        } finally {
            fclose($stream);
        }
        if ($sourceEmployees === []) {
            throw new RuntimeException('Dump tidak berisi tb_pegawai; cakupan penggantian tidak dapat ditentukan.');
        }

        $targetEmployees = array_fill_keys(DB::table('tb_pegawai')->pluck('id_peg')->all(), true);
        $missing = array_diff_key($sourceEmployees, $targetEmployees);
        if ($missing !== []) {
            $this->error('Jalankan migrasi tb_pegawai terlebih dahulu. ID belum tersedia: '.implode(', ', array_slice(array_keys($missing), 0, 10)));

            return self::FAILURE;
        }
        $report = [];
        foreach ($tables as $table => $key) {
            $targetColumns = array_flip(DB::getSchemaBuilder()->getColumnListing($table));
            $missingColumns = array_diff_key($source[$table][0] ?? [], $targetColumns);
            if ($missingColumns !== []) {
                throw new RuntimeException('Kolom dump tidak ada pada '.$table.': '.implode(', ', array_keys($missingColumns)));
            }
            if (isset(self::OWNED[$table])) {
                $orphan = 0;
                foreach ($source[$table] as $row) {
                    $employeeId = (string) ($row['id_peg'] ?? '');
                    if ($employeeId === '' || ! isset($targetEmployees[$employeeId])) {
                        $orphan++;
                    }
                }
                if ($orphan > 0) {
                    throw new RuntimeException($table.' memiliki '.$orphan.' baris tanpa pegawai tujuan; migrasi dihentikan.');
                }
                $localCount = $this->countOwnedRows($table, array_map('strval', array_keys($sourceEmployees)));
                $report[] = [$table, count($source[$table]), $localCount, 'ganti sesuai ID pegawai'];
            } elseif (isset(self::FULL_REPLACE[$table])) {
                $report[] = [$table, count($source[$table]), DB::table($table)->count(), 'ganti seluruh riwayat pengangkatan'];
            } else {
                $report[] = [$table, count($source[$table]), DB::table($table)->count(), 'upsert kunci master'];
            }
        }
        $this->table(['Tabel', 'Dump', 'Lokal dalam cakupan', 'Aturan'], $report);
        if (! $this->option('apply') && ! $this->option('simulate')) {
            $this->info('Pratinjau saja. Tidak ada perubahan database.');

            return self::SUCCESS;
        }

        if ($this->option('simulate')) {
            DB::beginTransaction();
            try {
                $this->writeBusinessRows($source, $sourceEmployees);
            } finally {
                DB::rollBack();
            }
            $this->info('Simulasi berhasil; seluruh perubahan dibatalkan.');

            return self::SUCCESS;
        }

        $backupDir = storage_path('app/private/migration-backups');
        if (! is_dir($backupDir) && ! mkdir($backupDir, 0700, true) && ! is_dir($backupDir)) {
            throw new RuntimeException('Gagal membuat direktori backup.');
        }
        $backupPath = $backupDir.'/business_'.now()->format('Ymd_His').'_'.Str::random(8).'.jsonl';
        $backup = fopen($backupPath, 'xb');
        if ($backup === false) {
            throw new RuntimeException('Gagal membuat file backup.');
        }
        chmod($backupPath, 0600);
        try {
            foreach ($tables as $table => $key) {
                foreach (DB::table($table)->cursor() as $row) {
                    $encoded = json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($backup, $encoded) !== strlen($encoded)) {
                        throw new RuntimeException('Backup tidak lengkap.');
                    }
                }
            }
        } finally {
            fclose($backup);
        }
        $this->info('Backup: '.$backupPath);

        DB::transaction(fn (): mixed => $this->writeBusinessRows($source, $sourceEmployees));
        $this->info('Migrasi data bisnis selesai.');

        return self::SUCCESS;
    }

    private function writeBusinessRows(array $source, array $sourceEmployees): void
    {
        foreach (self::REFERENCE as $table => $key) {
            $targetColumns = array_flip(DB::getSchemaBuilder()->getColumnListing($table));
            foreach ($source[$table] as $raw) {
                $row = $this->normaliseDates(array_intersect_key($raw, $targetColumns));
                DB::table($table)->updateOrInsert([$key => $row[$key]], $row);
            }
        }
        foreach (self::OWNED as $table => $key) {
            // Numeric-looking employee IDs become integer array keys in PHP. Bind
            // every ID as text so MySQL never compares the varchar column numerically.
            foreach (array_chunk(array_map('strval', array_keys($sourceEmployees)), 500) as $chunk) {
                DB::table($table)->whereIn('id_peg', $chunk)->delete();
            }
            $nextSpouseId = (int) DB::table('tb_suamiistri')
                ->selectRaw('MAX(CAST(SUBSTRING(id_si, 3) AS UNSIGNED)) AS max_id')->value('max_id');
            foreach ($source[$table] as $raw) {
                $row = $this->normaliseDates($raw);
                unset($row[$key]);
                if ($table === 'tb_mutasi' && ($row['tmt'] ?? null) === null) {
                    $row['tmt'] = $row['tgl_mutasi'] ?? $row['date_reg'] ?? null;
                    if ($row['tmt'] === null) {
                        throw new RuntimeException('Mutasi tanpa TMT, tanggal mutasi, dan tanggal registrasi.');
                    }
                }
                if (array_key_exists('date_reg', $row) && $row['date_reg'] === null) {
                    $fallback = $row['created_at'] ?? $row['tgl_ijazah'] ?? $row['tgl_mutasi']
                        ?? $row['tgl_sk'] ?? $row['tgl_lhr'] ?? null;
                    if ($fallback === null) {
                        throw new RuntimeException($table.' memiliki baris tanpa tanggal registrasi dan tanggal cadangan.');
                    }
                    $row['date_reg'] = substr((string) $fallback, 0, 10);
                }
                if ($table === 'tb_suamiistri') {
                    // The legacy column is NOT NULL. Keep its unknown-date sentinel
                    // rather than inventing a birth date for historical records.
                    if (($raw['tgl_lhr'] ?? null) === '0000-00-00') {
                        $row['tgl_lhr'] = '0000-00-00';
                    }
                    $row[$key] = 'SI'.str_pad((string) (++$nextSpouseId), 4, '0', STR_PAD_LEFT);
                }
                if ($table === 'tb_suamiistri' && $row['tgl_lhr'] === '0000-00-00') {
                    $originalMode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
                    $legacyMode = implode(',', array_filter(explode(',', $originalMode),
                        fn (string $mode): bool => ! in_array($mode, ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE'], true)));
                    try {
                        DB::statement('SET SESSION sql_mode = ?', [$legacyMode]);
                        DB::table($table)->insert($row);
                    } finally {
                        DB::statement('SET SESSION sql_mode = ?', [$originalMode]);
                    }
                } else {
                    DB::table($table)->insert($row);
                }
            }
        }
        foreach (self::FULL_REPLACE as $table => $key) {
            DB::table($table)->delete();
            foreach ($source[$table] as $row) {
                DB::table($table)->insert($this->normaliseDates($row));
            }
        }
    }

    private function countOwnedRows(string $table, array $employeeIds): int
    {
        $count = 0;
        foreach (array_chunk($employeeIds, 500) as $chunk) {
            $count += DB::table($table)->whereIn('id_peg', $chunk)->count();
        }

        return $count;
    }

    private function normaliseDates(array $row): array
    {
        foreach ($row as $column => $value) {
            if (($column === 'date_reg' || str_starts_with($column, 'tgl_') || str_starts_with($column, 'tmt')
                    || in_array($column, ['created_at', 'updated_at', 'date_update', 'date_modify'], true))
                && is_string($value) && str_starts_with($value, '0000-00-00')) {
                $row[$column] = null;
            }
        }

        return $row;
    }
}
