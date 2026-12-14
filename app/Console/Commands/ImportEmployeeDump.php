<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ImportEmployeeDump extends Command
{
    protected $signature = 'simpeg:import-pegawai-dump {file : Path to the SQL dump} {--apply : Save changes after preview} {--compare-related : Compare kantor and jabatan only} {--sync-jabatan : Merge jabatan from dump} {--sync-kantor : Merge offices from dump}';

    protected $description = 'Merge tb_pegawai from a Navicat SQL dump without changing table structure';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error('File SQL tidak dapat dibaca.');

            return self::FAILURE;
        }

        if ($this->option('compare-related')) {
            foreach (['tb_kantor' => 'kode_kantor_detail', 'tb_jabatan' => 'id_jab'] as $table => $key) {
                $this->compareTable($path, $table, $key);
            }

            return self::SUCCESS;
        }
        if ($this->option('sync-jabatan')) {
            return $this->syncJabatan($path);
        }
        if ($this->option('sync-kantor')) {
            return $this->syncKantor($path);
        }

        $targetColumns = array_flip(DB::getSchemaBuilder()->getColumnListing('tb_pegawai'));
        $required = ['id_peg', 'nik', 'pegawai_uid'];
        foreach ($required as $column) {
            if (! isset($targetColumns[$column])) {
                throw new RuntimeException('Kolom tujuan tidak ditemukan: '.$column);
            }
        }

        $existing = DB::table('tb_pegawai')->get(['id_peg', 'pegawai_uid'])
            ->keyBy('id_peg');
        $knownUids = $existing->pluck('id_peg', 'pegawai_uid')->all();
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuka dump SQL.');
        }

        $stats = ['source' => 0, 'update' => 0, 'insert' => 0];
        $rows = [];
        try {
            while (($line = fgets($stream)) !== false) {
                if (! str_starts_with($line, 'INSERT INTO `tb_pegawai` ')) {
                    continue;
                }
                if (! preg_match('/^INSERT INTO `tb_pegawai` \((.*?)\) VALUES \((.*)\);\s*$/s', $line, $matches)) {
                    throw new RuntimeException('Format INSERT tb_pegawai tidak dikenali pada baris '.($stats['source'] + 1));
                }
                $columns = array_map(fn (string $name): string => trim($name, ' `'), explode(',', $matches[1]));
                $values = $this->parseValues($matches[2]);
                if (count($columns) !== count($values)) {
                    throw new RuntimeException('Jumlah kolom dan nilai tidak sesuai pada data pegawai '.($stats['source'] + 1));
                }
                $row = array_combine($columns, $values);
                $id = (string) ($row['id_peg'] ?? '');
                if ($id === '' || isset($rows[$id])) {
                    throw new RuntimeException('ID Pegawai kosong atau ganda dalam dump: '.$id);
                }
                $row['nik'] = $row['nip'] ?? null;
                unset($row['nip'], $row['pegawai_uid'], $row['id_peg']);
                // Photo names refer to external files; retain installed photos.
                unset($row['foto'], $row['created_at'], $row['created_by']);
                $row = array_intersect_key($row, $targetColumns);
                foreach (['tgl_lhr', 'tmt_kerja', 'tgl_pensiun', 'date_reg', 'date_modify', 'created_at', 'updated_at'] as $column) {
                    if (isset($row[$column]) && str_starts_with((string) $row[$column], '0000-00-00')) {
                        $row[$column] = null;
                    }
                }
                $rows[$id] = $row;
                $stats['source']++;
                $stats[isset($existing[$id]) ? 'update' : 'insert']++;
            }
        } finally {
            fclose($stream);
        }

        if ($stats['source'] === 0) {
            throw new RuntimeException('Dump tidak memiliki baris INSERT tb_pegawai.');
        }
        $this->table(['Baris sumber', 'Update ID lama', 'Tambah ID baru', 'ID tujuan tanpa perubahan'], [[
            $stats['source'], $stats['update'], $stats['insert'], $existing->count() - $stats['update'],
        ]]);

        if (! $this->option('apply')) {
            $this->info('Pratinjau saja. Jalankan dengan --apply setelah memeriksa backup database.');

            return self::SUCCESS;
        }

        $backupDir = storage_path('app/private/migration-backups');
        if (! is_dir($backupDir) && ! mkdir($backupDir, 0700, true) && ! is_dir($backupDir)) {
            throw new RuntimeException('Gagal membuat direktori cadangan.');
        }
        $backupPath = $backupDir.'/tb_pegawai_'.now()->format('Ymd_His').'_'.Str::random(8).'.jsonl';
        $backup = fopen($backupPath, 'xb');
        if ($backup === false) {
            throw new RuntimeException('Gagal membuat cadangan tb_pegawai.');
        }
        chmod($backupPath, 0600);
        try {
            foreach (DB::table('tb_pegawai')->orderBy('id_peg')->cursor() as $record) {
                if (fwrite($backup, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n") === false) {
                    throw new RuntimeException('Gagal menulis cadangan tb_pegawai.');
                }
            }
        } finally {
            fclose($backup);
        }
        $this->info('Cadangan tersimpan: '.$backupPath);

        DB::transaction(function () use ($rows, $existing, $knownUids): void {
            foreach ($rows as $id => $row) {
                if (isset($existing[$id])) {
                    DB::table('tb_pegawai')->where('id_peg', $id)->update($row);
                } else {
                    $uid = (string) Str::uuid();
                    while (isset($knownUids[$uid])) {
                        $uid = (string) Str::uuid();
                    }
                    $knownUids[$uid] = $id;
                    DB::table('tb_pegawai')->insert(['id_peg' => $id, 'pegawai_uid' => $uid, ...$row]);
                }
            }
        });
        $this->info('Migrasi tb_pegawai selesai.');

        return self::SUCCESS;
    }

    private function syncKantor(string $path): int
    {
        $rows = [];
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuka dump SQL.');
        }
        try {
            while (($line = fgets($stream)) !== false) {
                if (! str_starts_with($line, 'INSERT INTO `tb_kantor` ')) {
                    continue;
                }
                if (! preg_match('/^INSERT INTO `tb_kantor` \((.*?)\) VALUES \((.*)\);\s*$/s', $line, $matches)) {
                    throw new RuntimeException('Format INSERT tb_kantor tidak dikenali.');
                }
                $columns = array_map(fn (string $name): string => trim($name, ' `'), explode(',', $matches[1]));
                $values = $this->parseValues($matches[2]);
                if (count($columns) !== count($values)) {
                    throw new RuntimeException('Jumlah kolom tb_kantor tidak sesuai.');
                }
                $row = array_combine($columns, $values);
                $id = (string) ($row['kode_kantor_detail'] ?? '');
                if ($id === '' || isset($rows[$id])) {
                    throw new RuntimeException('Kode kantor kosong atau ganda: '.$id);
                }
                $rows[$id] = $row;
            }
        } finally {
            fclose($stream);
        }
        if ($rows === []) {
            throw new RuntimeException('Dump tidak berisi tb_kantor.');
        }
        $targetColumns = array_flip(DB::getSchemaBuilder()->getColumnListing('tb_kantor'));
        $unknown = array_diff_key(reset($rows), $targetColumns);
        if ($unknown !== []) {
            throw new RuntimeException('Kolom kantor tidak tersedia: '.implode(', ', array_keys($unknown)));
        }
        $existing = DB::table('tb_kantor')->get()->keyBy('kode_kantor_detail');
        $updates = 0;
        $inserts = 0;
        foreach ($rows as $id => $row) {
            if (! isset($existing[$id])) {
                $inserts++;

                continue;
            }
            foreach ($row as $column => $value) {
                if ((string) $existing[$id]->{$column} !== (string) $value) {
                    $updates++;
                    break;
                }
            }
        }
        $this->table(['Dump', 'Perlu diperbarui', 'Perlu ditambah', 'Lokal dipertahankan'], [[
            count($rows), $updates, $inserts, $existing->count() - count($rows) + $inserts,
        ]]);
        if (! $this->option('apply')) {
            $this->info('Pratinjau saja. Jalankan dengan --sync-kantor --apply untuk menyimpan.');

            return self::SUCCESS;
        }

        $backupDir = storage_path('app/private/migration-backups');
        if (! is_dir($backupDir) && ! mkdir($backupDir, 0700, true) && ! is_dir($backupDir)) {
            throw new RuntimeException('Gagal membuat direktori cadangan.');
        }
        $backupPath = $backupDir.'/tb_kantor_'.now()->format('Ymd_His').'_'.Str::random(8).'.jsonl';
        $backup = fopen($backupPath, 'xb');
        if ($backup === false) {
            throw new RuntimeException('Gagal membuat cadangan tb_kantor.');
        }
        chmod($backupPath, 0600);
        try {
            foreach ($existing as $record) {
                $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                if (fwrite($backup, $encoded) !== strlen($encoded)) {
                    throw new RuntimeException('Cadangan tb_kantor tidak lengkap.');
                }
            }
        } finally {
            fclose($backup);
        }
        $this->info('Cadangan tersimpan: '.$backupPath);

        DB::transaction(function () use ($rows): void {
            foreach ($rows as $id => $row) {
                DB::table('tb_kantor')->updateOrInsert(['kode_kantor_detail' => $id], $row);
            }
        });
        $this->info('Sinkronisasi tb_kantor selesai.');

        return self::SUCCESS;
    }

    public function parseValues(string $source): array
    {
        $values = [];
        $length = strlen($source);
        for ($position = 0; $position < $length;) {
            while ($position < $length && ctype_space($source[$position])) {
                $position++;
            }
            if ($source[$position] === "'") {
                $position++;
                $value = '';
                while ($position < $length) {
                    $char = $source[$position++];
                    if ($char === "'") {
                        if ($position < $length && $source[$position] === "'") {
                            $value .= "'";
                            $position++;

                            continue;
                        }
                        break;
                    }
                    if ($char === '\\' && $position < $length) {
                        $escape = $source[$position++];
                        $value .= match ($escape) {
                            '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1a",
                            default => $escape,
                        };
                    } else {
                        $value .= $char;
                    }
                }
                $values[] = $value;
            } else {
                $end = strpos($source, ',', $position);
                $token = trim(substr($source, $position, $end === false ? null : $end - $position));
                $values[] = strtoupper($token) === 'NULL' ? null : $token;
                $position = $end === false ? $length : $end;
            }
            while ($position < $length && ctype_space($source[$position])) {
                $position++;
            }
            if ($position < $length && $source[$position] === ',') {
                $position++;
            } elseif ($position < $length) {
                throw new RuntimeException('Pemisah nilai SQL tidak valid.');
            }
        }

        return $values;
    }

    private function compareTable(string $path, string $table, string $key): void
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuka dump SQL.');
        }
        $source = [];
        try {
            while (($line = fgets($stream)) !== false) {
                if (! str_starts_with($line, 'INSERT INTO `'.$table.'` ')) {
                    continue;
                }
                if (! preg_match('/^INSERT INTO `'.preg_quote($table, '/').'` \((.*?)\) VALUES \((.*)\);\s*$/s', $line, $matches)) {
                    throw new RuntimeException('Format INSERT '.$table.' tidak dikenali.');
                }
                $columns = array_map(fn (string $name): string => trim($name, ' `'), explode(',', $matches[1]));
                $values = $this->parseValues($matches[2]);
                if (count($columns) !== count($values)) {
                    throw new RuntimeException('Jumlah kolom '.$table.' tidak sesuai.');
                }
                $row = array_combine($columns, $values);
                $id = (string) $row[$key];
                if (isset($source[$id])) {
                    throw new RuntimeException('Kunci ganda pada dump '.$table.': '.$id);
                }
                $source[$id] = $row;
            }
        } finally {
            fclose($stream);
        }

        $target = DB::table($table)->get()->keyBy(fn (object $row): string => (string) $row->{$key});
        $shared = array_intersect_key($source, $target->all());
        $changed = [];
        $fieldCounts = [];
        foreach ($shared as $id => $row) {
            $other = (array) $target[$id];
            foreach ($row as $field => $value) {
                if (! array_key_exists($field, $other)) {
                    continue;
                }
                $left = $value === null || $value === '' ? null : (string) $value;
                $right = $other[$field] === null || $other[$field] === '' ? null : (string) $other[$field];
                if ($left !== $right) {
                    $changed[$id] = true;
                    $fieldCounts[$field] = ($fieldCounts[$field] ?? 0) + 1;
                }
            }
        }
        arsort($fieldCounts);
        $sourceOnly = array_keys(array_diff_key($source, $target->all()));
        $targetOnly = array_keys(array_diff_key($target->all(), $source));
        $this->info($table);
        $this->table(['Dump', 'Lokal', 'ID sama', 'Baris berbeda', 'Hanya dump', 'Hanya lokal'], [[
            count($source), $target->count(), count($shared), count($changed), count($sourceOnly), count($targetOnly),
        ]]);
        $this->line('Kolom berbeda (jumlah ID): '.json_encode($fieldCounts, JSON_UNESCAPED_UNICODE));
        $this->line('Contoh hanya dump: '.implode(', ', array_slice($sourceOnly, 0, 12)));
        $this->line('Contoh hanya lokal: '.implode(', ', array_slice($targetOnly, 0, 12)));
        $this->line('Contoh ID berbeda: '.implode(', ', array_slice(array_keys($changed), 0, 12)));
        if ($table === 'tb_jabatan') {
            $missingEmployees = DB::table('tb_pegawai as p')
                ->leftJoin('tb_jabatan as j', 'j.id_peg', '=', 'p.id_peg')
                ->whereNull('j.id_jab')->pluck('p.id_peg')->all();
            $missingLookup = array_fill_keys($missingEmployees, true);
            $covered = [];
            $active = [];
            $records = 0;
            foreach ($source as $row) {
                $employeeId = (string) ($row['id_peg'] ?? '');
                if (! isset($missingLookup[$employeeId])) {
                    continue;
                }
                $covered[$employeeId] = true;
                $records++;
                if (strcasecmp((string) ($row['status_jab'] ?? ''), 'Aktif') === 0) {
                    $active[$employeeId] = true;
                }
            }
            $this->line('Pegawai lokal tanpa jabatan: '.count($missingEmployees));
            $this->line('Di antaranya punya jabatan di dump: '.count($covered).' pegawai / '.$records.' riwayat');
            $this->line('Di antaranya punya jabatan aktif di dump: '.count($active).' pegawai');
            $this->line('Tetap tanpa jabatan meski dump digunakan: '.(count($missingEmployees) - count($covered)).' pegawai');
        }
    }

    private function syncJabatan(string $path): int
    {
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Gagal membuka dump SQL.');
        }
        $source = [];
        try {
            while (($line = fgets($stream)) !== false) {
                if (! str_starts_with($line, 'INSERT INTO `tb_jabatan` ')) {
                    continue;
                }
                if (! preg_match('/^INSERT INTO `tb_jabatan` \((.*?)\) VALUES \((.*)\);\s*$/s', $line, $matches)) {
                    throw new RuntimeException('Format INSERT tb_jabatan tidak dikenali.');
                }
                $columns = array_map(fn (string $name): string => trim($name, ' `'), explode(',', $matches[1]));
                $values = $this->parseValues($matches[2]);
                if (count($columns) !== count($values)) {
                    throw new RuntimeException('Jumlah kolom jabatan tidak sesuai.');
                }
                $row = array_combine($columns, $values);
                $employeeId = (string) ($row['id_peg'] ?? '');
                if ($employeeId === '') {
                    continue;
                }
                unset($row['id_jab']);
                foreach (['tmt_jabatan', 'sampai_tgl', 'tgl_sk', 'date_reg', 'created_at', 'updated_at'] as $field) {
                    if (isset($row[$field]) && str_starts_with((string) $row[$field], '0000-00-00')) {
                        $row[$field] = null;
                    }
                }
                $row['date_reg'] ??= $row['tgl_sk'] ?? $row['tmt_jabatan'] ?? now()->toDateString();
                $source[] = $row;
            }
        } finally {
            fclose($stream);
        }

        $employeeIds = array_fill_keys(DB::table('tb_pegawai')->pluck('id_peg')->all(), true);
        $officeCodes = array_fill_keys(DB::table('tb_kantor')->pluck('kode_kantor_detail')->all(), true);
        $missingEmployees = [];
        $missingOffices = [];
        $historicalOffices = [];
        $sourceEmployees = [];
        foreach ($source as $row) {
            $id = (string) $row['id_peg'];
            $sourceEmployees[$id] = true;
            if (! isset($employeeIds[$id])) {
                $missingEmployees[$id] = true;
            }
            $office = trim((string) ($row['unit_kerja'] ?? ''));
            if ($office !== '' && ! isset($officeCodes[$office])) {
                if (strcasecmp((string) ($row['status_jab'] ?? ''), 'Aktif') === 0) {
                    $missingOffices[$office] = true;
                } else {
                    $historicalOffices[$office] = true;
                }
            }
        }
        $this->table(['Riwayat sumber', 'Pegawai terkait', 'ID pegawai tak ada', 'Kode unit kerja tak ada'], [[
            count($source), count($sourceEmployees), count($missingEmployees), count($missingOffices),
        ]]);
        if ($historicalOffices !== []) {
            $this->warn('Kode unit kerja historis nonaktif tanpa master dipertahankan apa adanya: '
                .implode(', ', array_keys($historicalOffices)));
        }
        if ($missingEmployees !== [] || $missingOffices !== []) {
            $this->error('Ada referensi yang belum tersedia. Contoh ID: '.implode(', ', array_slice(array_keys($missingEmployees), 0, 8)));
            $this->error('Contoh unit: '.implode(', ', array_slice(array_keys($missingOffices), 0, 8)));

            return self::FAILURE;
        }

        $fingerprint = static fn (array $row): string => json_encode(array_map(
            fn (string $field): string => trim((string) ($row[$field] ?? '')),
            ['id_peg', 'kode_jabatan', 'jabatan', 'unit_kerja', 'tmt_jabatan', 'no_sk', 'tgl_sk'],
        ), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $targetRows = DB::table('tb_jabatan')->get();
        $targetByEmployee = [];
        foreach ($targetRows as $record) {
            $targetByEmployee[(string) $record->id_peg][] = $record;
        }
        $sourceByEmployee = [];
        $activeCounts = [];
        foreach ($source as $row) {
            $employeeId = (string) $row['id_peg'];
            $sourceByEmployee[$employeeId][] = $row;
            if (strcasecmp((string) ($row['status_jab'] ?? ''), 'Aktif') === 0) {
                $activeCounts[$employeeId] = ($activeCounts[$employeeId] ?? 0) + 1;
            }
        }
        $multipleActive = array_filter($activeCounts, fn (int $count): bool => $count > 1);
        $this->line('Pegawai dengan lebih dari satu jabatan aktif di dump: '.count($multipleActive));
        $updates = [];
        $inserts = [];
        $matchedIds = [];
        foreach ($sourceByEmployee as $employeeId => $sourceRows) {
            $localRows = $targetByEmployee[$employeeId] ?? [];
            $localByKey = [];
            foreach ($localRows as $local) {
                $localByKey[$fingerprint((array) $local)][] = $local;
            }
            $unmatchedSource = [];
            foreach ($sourceRows as $row) {
                $key = $fingerprint($row);
                $match = ! empty($localByKey[$key]) ? array_shift($localByKey[$key]) : null;
                if ($match !== null) {
                    $updates[(int) $match->id_jab] = $row;
                    $matchedIds[(int) $match->id_jab] = true;
                } else {
                    $unmatchedSource[] = $row;
                }
            }
            $unmatchedLocal = array_values(array_filter($localRows, fn (object $row): bool => ! isset($matchedIds[(int) $row->id_jab])));
            usort($unmatchedSource, fn (array $a, array $b): int => strcmp((string) ($a['tmt_jabatan'] ?? ''), (string) ($b['tmt_jabatan'] ?? '')));
            usort($unmatchedLocal, fn (object $a, object $b): int => strcmp((string) ($a->tmt_jabatan ?? ''), (string) ($b->tmt_jabatan ?? '')));
            foreach ($unmatchedSource as $row) {
                $match = array_shift($unmatchedLocal);
                if ($match !== null) {
                    $updates[(int) $match->id_jab] = $row;
                    $matchedIds[(int) $match->id_jab] = true;
                } else {
                    $inserts[] = $row;
                }
            }
        }
        $deactivate = [];
        foreach ($targetRows as $record) {
            if (isset($sourceByEmployee[(string) $record->id_peg])
                && ! isset($matchedIds[(int) $record->id_jab])
                && strcasecmp((string) $record->status_jab, 'Aktif') === 0) {
                $deactivate[] = (int) $record->id_jab;
            }
        }
        $this->table(['Cocok dan diperbarui', 'Riwayat ditambah', 'Jabatan aktif lama dinonaktifkan'], [[
            count($updates), count($inserts), count($deactivate),
        ]]);
        if (! $this->option('apply')) {
            $this->info('Pratinjau saja; database tidak diubah.');

            return self::SUCCESS;
        }

        $backupDir = storage_path('app/private/migration-backups');
        if (! is_dir($backupDir) && ! mkdir($backupDir, 0700, true) && ! is_dir($backupDir)) {
            throw new RuntimeException('Gagal membuat direktori cadangan.');
        }
        $backupPath = $backupDir.'/tb_jabatan_'.now()->format('Ymd_His').'_'.Str::random(8).'.jsonl';
        $backup = fopen($backupPath, 'xb');
        if ($backup === false) {
            throw new RuntimeException('Gagal membuat cadangan tb_jabatan.');
        }
        chmod($backupPath, 0600);
        try {
            foreach ($targetRows as $record) {
                if (fwrite($backup, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n") === false) {
                    throw new RuntimeException('Gagal menulis cadangan jabatan.');
                }
            }
        } finally {
            fclose($backup);
        }
        $this->info('Cadangan: '.$backupPath);
        DB::transaction(function () use ($updates, $inserts, $deactivate): void {
            foreach ($updates as $id => $row) {
                unset($row['created_at'], $row['created_by']);
                DB::table('tb_jabatan')->where('id_jab', $id)->update($row);
            }
            foreach ($deactivate as $id) {
                DB::table('tb_jabatan')->where('id_jab', $id)->update(['status_jab' => 'Non']);
            }
            foreach ($inserts as $row) {
                DB::table('tb_jabatan')->insert($row);
            }
        });
        $this->info('Sinkronisasi jabatan selesai.');

        return self::SUCCESS;
    }
}
