<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class RestoreImportSnapshots extends Command
{
    protected $signature = 'simpeg:restore-import-snapshots
        {pegawai : Backup tb_pegawai before the incorrect import}
        {kantor : Backup tb_kantor before the incorrect import}
        {jabatan : Backup tb_jabatan before the incorrect import}
        {business : Backup business tables before the incorrect import}
        {--simulate : Restore inside a rolled-back transaction}
        {--apply : Create a safety backup and restore the snapshots}';

    protected $description = 'Restore selected pre-import snapshots without changing the database schema';

    private const BUSINESS_KEYS = [
        'tb_ref_pelaksana' => 'id', 'tb_ref_pengembangan' => 'id',
        'tb_biaya_pendidikan' => 'biaya_id', 'tb_master_jabatan' => 'kode_jabatan',
        'tb_master_pekerjaan' => 'id_pekerjaan', 'tb_masteresl' => 'id_masteresl',
        'tb_mastergol' => 'id_mastergol', 'tb_ref_jabatan' => 'kode_jabatan',
        'tb_anak' => 'id_anak', 'tb_diklat' => 'id_diklat',
        'tb_hukuman' => 'id_hukum', 'tb_mutasi' => 'id_mutasi', 'tb_ortu' => 'id_ortu',
        'tb_pendidikan' => 'id_pendidikan', 'tb_sertifikasi' => 'id_sertif',
        'tb_suamiistri' => 'id_si', 'tb_angkat' => 'id_angkat',
    ];

    private const BUSINESS_INSERT_ORDER = [
        'tb_ref_pelaksana', 'tb_ref_pengembangan', 'tb_biaya_pendidikan',
        'tb_master_jabatan', 'tb_master_pekerjaan', 'tb_masteresl',
        'tb_mastergol', 'tb_ref_jabatan', 'tb_angkat', 'tb_anak',
        'tb_diklat', 'tb_hukuman', 'tb_mutasi', 'tb_ortu',
        'tb_pendidikan', 'tb_sertifikasi', 'tb_suamiistri',
    ];

    public function handle(): int
    {
        $snapshots = [
            'tb_pegawai' => $this->readSnapshot((string) $this->argument('pegawai'), 'tb_pegawai'),
            'tb_kantor' => $this->readSnapshot((string) $this->argument('kantor'), 'tb_kantor'),
            'tb_jabatan' => $this->readSnapshot((string) $this->argument('jabatan'), 'tb_jabatan'),
        ];
        $business = $this->readSnapshot((string) $this->argument('business'), 'business');
        foreach (self::BUSINESS_KEYS as $table => $key) {
            $snapshots[$table] = $business[$table] ?? [];
        }

        $employeeIds = array_fill_keys(array_keys($snapshots['tb_pegawai']), true);
        $currentEmployees = array_fill_keys(DB::table('tb_pegawai')->pluck('id_peg')->all(), true);
        $addedIds = array_map('strval', array_keys(array_diff_key($currentEmployees, $employeeIds)));
        $missingIds = array_diff_key($employeeIds, $currentEmployees);
        if (count($addedIds) !== 479 || $missingIds !== []) {
            throw new RuntimeException('Cakupan pegawai berubah: di luar backup='.count($addedIds)
                .', hilang dari database='.count($missingIds).'. Pemulihan dihentikan.');
        }
        $currentOffices = array_fill_keys(DB::table('tb_kantor')->pluck('kode_kantor_detail')->all(), true);
        if (array_diff_key($currentOffices, $snapshots['tb_kantor']) !== []
            || array_diff_key($snapshots['tb_kantor'], $currentOffices) !== []) {
            throw new RuntimeException('Daftar ID kantor berubah sejak backup. Pemulihan dihentikan.');
        }
        $this->assertNoOutsideReferences($addedIds, (string) $this->argument('pegawai'));

        $report = [];
        foreach ($snapshots as $table => $rows) {
            $report[] = [$table, count($rows), DB::table($table)->count()];
        }
        $this->table(['Tabel', 'Isi backup', 'Saat ini'], $report);
        $this->line('Pegawai dari impor keliru yang akan dihapus: '.count($addedIds));
        if (! $this->option('simulate') && ! $this->option('apply')) {
            $this->info('Pratinjau saja. Database tidak berubah.');

            return self::SUCCESS;
        }

        if ($this->option('simulate')) {
            DB::beginTransaction();
            try {
                $this->restore($snapshots, $addedIds);
            } finally {
                DB::rollBack();
            }
            $this->info('Simulasi pemulihan berhasil; perubahan dibatalkan.');

            return self::SUCCESS;
        }

        $backupPath = $this->backupCurrent(array_keys($snapshots));
        $this->info('Cadangan keadaan saat ini: '.$backupPath);
        DB::transaction(fn () => $this->restore($snapshots, $addedIds));
        $this->info('Pemulihan keadaan sebelum impor keliru selesai.');

        return self::SUCCESS;
    }

    private function readSnapshot(string $path, string $expected): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException('File backup tidak dapat dibaca: '.$path);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuka backup: '.$path);
        }
        $rows = [];
        try {
            while (($line = fgets($handle)) !== false) {
                $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                $table = $expected === 'business' ? ($decoded['table'] ?? '') : $expected;
                $row = $expected === 'business' ? ($decoded['row'] ?? null) : $decoded;
                $key = match ($table) {
                    'tb_pegawai' => 'id_peg', 'tb_kantor' => 'kode_kantor_detail',
                    'tb_jabatan' => 'id_jab', default => self::BUSINESS_KEYS[$table] ?? null,
                };
                if ($key === null || ! is_array($row) || ! isset($row[$key])) {
                    throw new RuntimeException('Format atau tabel backup tidak sesuai: '.$path);
                }
                $id = (string) $row[$key];
                if (isset($rows[$table][$id])) {
                    throw new RuntimeException('ID ganda dalam backup '.$table.': '.$id);
                }
                $rows[$table][$id] = $row;
            }
        } finally {
            fclose($handle);
        }
        if ($rows === []) {
            throw new RuntimeException('Backup kosong: '.$path);
        }

        return $expected === 'business' ? $rows : ($rows[$expected] ?? []);
    }

    private function assertNoOutsideReferences(array $addedIds, string $employeeBackup): void
    {
        $affected = array_fill_keys(array_keys(self::BUSINESS_KEYS), true);
        $affected['tb_pegawai'] = $affected['tb_jabatan'] = $affected['tb_kantor'] = true;
        $columns = DB::select("SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES t ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE'
            AND c.COLUMN_NAME IN ('id_peg', 'id_pegawai')");
        foreach ($columns as $column) {
            $table = (string) $column->TABLE_NAME;
            if (isset($affected[$table]) || str_starts_with($table, 'tb_pegawai_copy')
                || str_starts_with($table, 'oldtb_')) {
                continue;
            }
            $count = 0;
            foreach (array_chunk($addedIds, 500) as $chunk) {
                $count += DB::table($table)->whereIn($column->COLUMN_NAME, $chunk)->count();
            }
            if ($table === 'tb_user' && $column->COLUMN_NAME === 'id_pegawai' && $count > 0) {
                $backupTime = date('Y-m-d H:i:s', filemtime($employeeBackup));
                $newAccounts = 0;
                foreach (array_chunk($addedIds, 500) as $chunk) {
                    $newAccounts += DB::table('tb_user')->whereIn('id_pegawai', $chunk)
                        ->where(fn ($query) => $query->whereNull('created_at')
                            ->orWhere('created_at', '>=', $backupTime))->count();
                }
                if ($newAccounts === 0) {
                    $this->warn("{$count} akun lama akan tetap ada seperti sebelum impor; ID pegawainya tidak ada pada backup.");

                    continue;
                }
            }
            if ($count > 0) {
                throw new RuntimeException("{$table}.{$column->COLUMN_NAME} memiliki {$count} referensi ke pegawai dari impor keliru. Pemulihan dihentikan.");
            }
        }
    }

    private function backupCurrent(array $tables): string
    {
        $directory = storage_path('app/private/migration-backups');
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Gagal membuat direktori cadangan.');
        }
        $path = $directory.'/before_correct_dump_'.now()->format('Ymd_His').'_'.Str::random(8).'.jsonl';
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuat cadangan keadaan saat ini.');
        }
        chmod($path, 0600);
        try {
            foreach ($tables as $table) {
                foreach (DB::table($table)->cursor() as $row) {
                    $encoded = json_encode(['table' => $table, 'row' => $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                    if (fwrite($handle, $encoded) !== strlen($encoded)) {
                        throw new RuntimeException('Cadangan keadaan saat ini tidak lengkap.');
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    private function restore(array $snapshots, array $addedIds): void
    {
        $originalMode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        $legacyMode = implode(',', array_filter(explode(',', $originalMode),
            fn (string $mode): bool => ! in_array($mode, ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE'], true)));
        try {
            DB::statement('SET SESSION sql_mode = ?', [$legacyMode]);
            DB::table('tb_jabatan')->delete();
            foreach (array_reverse(self::BUSINESS_INSERT_ORDER) as $table) {
                DB::table($table)->delete();
            }
            foreach (self::BUSINESS_INSERT_ORDER as $table) {
                foreach (array_chunk(array_values($snapshots[$table]), 100) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }
            foreach (array_chunk(array_values($snapshots['tb_jabatan']), 100) as $chunk) {
                DB::table('tb_jabatan')->insert($chunk);
            }
            foreach ($snapshots['tb_kantor'] as $id => $row) {
                DB::table('tb_kantor')->where('kode_kantor_detail', $id)->update($row);
            }
            foreach ($snapshots['tb_pegawai'] as $id => $row) {
                DB::table('tb_pegawai')->where('id_peg', $id)->update($row);
            }
            foreach (array_chunk($addedIds, 500) as $chunk) {
                DB::table('tb_pegawai')->whereIn('id_peg', $chunk)->delete();
            }
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$originalMode]);
        }
    }
}
