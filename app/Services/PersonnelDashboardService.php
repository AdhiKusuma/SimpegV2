<?php

namespace App\Services;

use App\Support\EmployeePositionTag;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PersonnelDashboardService
{
    public function employeeQuery(): \Illuminate\Database\Query\Builder
    {
        // One canonical assignment per person. Active assignments take priority;
        // inactive employees retain their latest known office for annual exits.
        // Rank the history once, rather than scanning it for every employee.
        $rankedJobs = DB::table('tb_jabatan')->select('id_jab', 'id_peg')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY id_peg ORDER BY CASE WHEN status_jab = 'Aktif' THEN 0 ELSE 1 END, tmt_jabatan DESC, id_jab DESC) AS assignment_rank");
        $query = DB::table('tb_pegawai as p')
            ->leftJoinSub($rankedJobs, 'ranked_job', function ($join): void {
                $join->on('ranked_job.id_peg', '=', 'p.id_peg')->where('ranked_job.assignment_rank', 1);
            })->leftJoin('tb_jabatan as j', 'j.id_jab', '=', 'ranked_job.id_jab');
        $query->leftJoin('tb_kantor as k', function ($join): void {
            $join->whereRaw("k.kode_kantor_detail = (SELECT mapped.kode_kantor_detail FROM tb_kantor AS mapped
                WHERE TRIM(mapped.kode_kantor_detail) = TRIM(j.unit_kerja)
                    OR (LENGTH(TRIM(j.unit_kerja)) = 3
                        AND SUBSTR(mapped.kode_kantor_detail, 1, 3) = TRIM(j.unit_kerja)
                        AND SUBSTR(mapped.kode_kantor_detail, 4) = '000')
                ORDER BY LENGTH(mapped.kode_kantor_detail) LIMIT 1)");
        });
        // Resolve duplicate master names once per scope, preserving the same
        // lowest-code precedence used by EmployeePositionMapping::joinMaster.
        $masterKeys = DB::table('tb_master_jabatan')
            ->selectRaw('LOWER(TRIM(nama_jabatan)) AS normalized_name, UPPER(TRIM(lingkup)) AS normalized_scope, MIN(kode_jabatan) AS resolved_code')
            ->groupByRaw('LOWER(TRIM(nama_jabatan)), UPPER(TRIM(lingkup))');
        $query->leftJoinSub($masterKeys, 'master_key', function ($join): void {
            $join->whereRaw("master_key.normalized_name = LOWER(TRIM(j.jabatan)) AND master_key.normalized_scope = CASE
                WHEN UPPER(TRIM(k.level)) IN ('KP', 'KANWIL') THEN UPPER(TRIM(k.level))
                WHEN UPPER(TRIM(k.level)) IN ('KW', 'WILAYAH') OR UPPER(TRIM(k.nama_kantor)) LIKE '%WILAYAH%' OR UPPER(TRIM(k.nama_kantor)) LIKE '%KANWIL%' THEN 'KANWIL'
                WHEN k.kode_cabang = '000' THEN 'KP' ELSE 'KC' END");
        })->leftJoin('tb_master_jabatan as mj', 'mj.kode_jabatan', '=', DB::raw("CASE WHEN NULLIF(TRIM(j.jabatan), '') IS NULL THEN j.kode_jabatan ELSE master_key.resolved_code END"));

        return $query->select('p.id_peg', 'p.status_aktif', 'p.status_kepeg', 'p.tmt_kerja', 'p.tgl_lhr', 'p.tgl_pensiun',
            'j.id_jab', 'j.status_jab', 'j.jabatan', 'j.tmt_jabatan', 'j.unit_kerja',
            'k.kode_kantor_detail', 'k.kode_cabang', 'k.nama_kantor', 'k.level as office_level',
            'mj.nama_jabatan', 'mj.nama_unit_kerja as division_name', 'mj.level as position_level', 'mj.group_jabatan');
    }

    public function data(Collection $employees, int $year): array
    {
        $ids = $employees->pluck('id_peg')->all();
        $education = DB::table('tb_pendidikan')->whereIn('id_peg', $ids)->get(['id_peg', 'jenjang']);
        $exits = DB::table('tb_mutasi')->whereIn('id_peg', $ids)
            ->whereIn('jns_mutasi', ['Pensiun', 'Pensiun Dini', 'Meninggal Dunia', 'Pengunduran Diri', 'PTDH', 'Pemberhentian Lainnya'])
            ->orderBy('tmt')->orderBy('id_mutasi')->get(['id_peg', 'jns_mutasi', 'tmt'])->groupBy('id_peg')->map->last();
        $jobs = DB::table('tb_jabatan')->whereIn('id_peg', $ids)->orderBy('tmt_jabatan')->orderBy('id_jab')->get(['id_peg', 'tmt_jabatan', 'jabatan', 'unit_kerja']);
        $leaves = DB::table('tb_cuti')->whereIn('id_peg', $ids)->whereDate('tgl_mulai', '<=', today())
            ->whereDate('tgl_selesai', '>=', today())->get(['id_peg', 'jns_cuti']);

        $result = $this->summarize($employees, $education, $exits, $jobs, $leaves, $year);
        $branchNames = DB::table('tb_kantor')->where('level', 'KC')->orderBy('kode_kantor_detail')->pluck('nama_kantor', 'kode_cabang');
        foreach (['branches', 'branchFunctions'] as $chart) {
            $result[$chart] = array_map(fn ($row) => [...$row, 'label' => $branchNames->get($row['label'], 'Cabang '.$row['label'])], $result[$chart]);
        }

        return $result;
    }

    public function summarize(Collection $employees, Collection $education, Collection $exits, Collection $jobs, Collection $leaves, int $year): array
    {
        $active = $employees->filter(fn ($p) => (int) $p->status_aktif === 1 && $p->status_jab === 'Aktif')->unique('id_peg');
        $levels = ['S3', 'S2', 'S1', 'D4', 'D3', 'D2', 'D1', 'SMA', 'SMK', 'SMP', 'SD'];
        $ranks = array_flip($levels);
        $highest = $education->groupBy('id_peg')->map(function ($rows) use ($ranks, $levels) {
            $rank = $rows->map(fn ($row) => $ranks[strtoupper(trim((string) $row->jenjang))] ?? count($levels))->min();

            return $levels[$rank] ?? 'Belum tercatat';
        });
        $scopeCounts = []; $officeStatus = []; $central = []; $branches = []; $educationRows = []; $positionCounts = []; $functions = []; $functionPositions = []; $branchFunctions = [];
        $statusKeys = ['Tetap', 'Kontrak', 'THL', 'Outsourcing', 'Calon Pegawai', 'Lainnya'];
        $educationKeys = ['SD / SMP', 'SMA / SMK', 'Diploma', 'S1', 'S2 / S3', 'Belum tercatat'];
        foreach ($active as $p) {
            $scope = $this->officeScope($p);
            $status = $this->status($p->status_kepeg);
            $name = trim((string) ($p->jabatan ?: $p->nama_jabatan)) ?: 'Belum tercatat';
            $tag = EmployeePositionTag::label($name, (string) $p->position_level, (string) $p->group_jabatan);
            $level = match ($tag) {
                'Dewan Komisaris', 'Komite' => 'Dewan Komisaris & Komite', 'Direksi' => 'Direksi',
                'Kadiv', 'Satker' => 'Kepala Divisi / Kasatker', 'Kakanwil' => 'Kepala Wilayah',
                'Pincab' => 'Kepala Cabang', 'Kabid' => 'Kepala Bidang', 'Kasubid' => 'Kepala Sub Bidang',
                'Kasubid / KK' => 'Kepala Kantor Kas', 'Non Staf' => 'Non Staf', default => 'Staf / Lainnya',
            };
            $edu = $highest->get($p->id_peg, 'Belum tercatat');
            $edu = match ($edu) { 'SD', 'SMP' => 'SD / SMP', 'SMA', 'SMK' => 'SMA / SMK', 'D1', 'D2', 'D3', 'D4' => 'Diploma', 'S2', 'S3' => 'S2 / S3', default => $edu };
            $scopeCounts[$scope] = ($scopeCounts[$scope] ?? 0) + 1;
            $officeStatus[$scope] ??= ['label' => $scope, ...array_fill_keys($statusKeys, 0), 'total' => 0];
            $officeStatus[$scope][$status]++; $officeStatus[$scope]['total']++;
            $educationRows[$level] ??= ['label' => $level, ...array_fill_keys($educationKeys, 0), 'total' => 0];
            $educationRows[$level][$edu]++; $educationRows[$level]['total']++;
            $positionCounts[$level] = ($positionCounts[$level] ?? 0) + 1;
            if (in_array($scope, ['Kantor Pusat', 'Kantor Wilayah'], true)) {
                $division = trim((string) ($p->division_name ?? ''));
                $key = $scope === 'Kantor Pusat'
                    ? 'Pusat · '.($division !== '' ? $division : 'Unit kerja belum terpetakan')
                    : ($p->nama_kantor ?: 'Kantor wilayah belum terpetakan');
                $central[$key] = ($central[$key] ?? 0) + 1;
            }
            if ($scope === 'Kantor Cabang & Kas') {
                $branch = (string) ($p->kode_cabang ?: $p->kode_kantor_detail);
                $branches[$branch] = ($branches[$branch] ?? 0) + 1;
                $function = match (true) {
                    $tag === 'Non Staf' => 'Non Staf',
                    $tag === 'Fungsi Bisnis', preg_match('/kredit|dana|pemasaran|remedial|appraisal/i', $name) === 1 => 'Fungsi Bisnis',
                    $tag === 'Fungsi Ops', preg_match('/operasional|akuntansi|pelaporan|sdm|umum|kantor kas/i', $name) === 1 => 'Fungsi Operasional',
                    default => 'Belum terklasifikasi',
                };
                $functions[$function] = ($functions[$function] ?? 0) + 1;
                $functionPositions[$name] ??= ['label' => $name, 'value' => 0, 'function' => $function];
                $functionPositions[$name]['value']++;
                $branchFunctions[$branch] ??= ['label' => $branch, 'Fungsi Bisnis' => 0, 'Fungsi Operasional' => 0, 'Non Staf' => 0, 'Belum terklasifikasi' => 0, 'total' => 0];
                $branchFunctions[$branch][$function]++; $branchFunctions[$branch]['total']++;
            }
        }
        $incoming = array_fill(0, 12, 0); $outgoing = array_fill(0, 12, 0); $incomingStatus = []; $exitTypes = [];
        foreach ($employees->unique('id_peg') as $p) {
            $date = $this->date($p->tmt_kerja);
            if ($date && $date->year === $year) { $incoming[$date->month - 1]++; $label = $this->status($p->status_kepeg); $incomingStatus[$label] = ($incomingStatus[$label] ?? 0) + 1; }
            $exit = $exits->get($p->id_peg); $date = $this->date($exit?->tmt);
            if ($date && $date->year === $year) { $outgoing[$date->month - 1]++; $label = $exit->jns_mutasi; $exitTypes[$label] = ($exitTypes[$label] ?? 0) + 1; }
        }
        $transitions = 0;
        foreach ($jobs->groupBy('id_peg') as $history) {
            $previous = null;
            foreach ($history as $job) {
                $date = $this->date($job->tmt_jabatan);
                if (! $date) { continue; }
                $identity = [mb_strtolower(trim((string) ($job->jabatan ?? ''))), trim((string) ($job->unit_kerja ?? ''))];
                if ($previous !== null && $identity !== $previous && $date->year === $year) { $transitions++; }
                $previous = $identity;
            }
        }
        $retirements = $active->filter(fn ($p) => $this->date($p->tgl_pensiun)?->year === $year && $this->date($p->tgl_pensiun)?->month === now()->month)->count();
        $preRetirement = $active->filter(fn ($p) => ($birth = $this->date($p->tgl_lhr)) && $birth <= today()->subYears(55))->count();
        $leaveCounts = ['Cuti tahunan / block leave' => 0, 'Sakit / izin khusus' => 0, 'Cuti lainnya' => 0];
        foreach ($leaves->whereIn('id_peg', $active->pluck('id_peg'))->unique('id_peg') as $leave) {
            $type = mb_strtolower((string) $leave->jns_cuti);
            $key = preg_match('/tahunan|block/', $type) ? 'Cuti tahunan / block leave' : (preg_match('/sakit|izin/', $type) ? 'Sakit / izin khusus' : 'Cuti lainnya');
            $leaveCounts[$key]++;
        }
        $series = fn ($values) => collect($values)->map(fn ($value, $label) => ['label' => (string) $label, 'value' => $value])->values()->all();

        return [
            'summary' => ['active' => $active->count(), 'incoming' => array_sum($incoming), 'outgoing' => array_sum($outgoing), 'transitions' => $transitions,
                'pre_retirement' => $preRetirement, 'retirement_month' => $retirements, 'attendance' => null, 'leave' => $leaveCounts['Cuti tahunan / block leave'], 'sick' => $leaveCounts['Sakit / izin khusus'], 'duty' => null],
            'trend' => array_map(fn ($index) => ['label' => ['Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'][$index], 'incoming' => $incoming[$index], 'outgoing' => $outgoing[$index]], range(0, 11)),
            'incomingStatus' => $series($incomingStatus), 'exitTypes' => $series($exitTypes), 'leaveCounts' => $series($leaveCounts),
            'scopes' => $series($scopeCounts), 'officeStatus' => array_values($officeStatus), 'statusKeys' => $statusKeys,
            'central' => $series($central), 'branches' => $series($branches), 'education' => array_values($educationRows), 'educationKeys' => $educationKeys,
            'positionCounts' => $series($positionCounts), 'functions' => $series($functions), 'functionPositions' => array_values($functionPositions), 'branchFunctions' => array_values($branchFunctions),
            'asOf' => today()->toDateString(),
        ];
    }

    private function officeScope(object $p): string
    {
        $level = strtoupper(trim((string) $p->office_level)); $name = strtoupper((string) $p->nama_kantor);

        return match (true) {
            ! $p->kode_kantor_detail => 'Kantor belum terpetakan',
            in_array($level, ['KW', 'KANWIL', 'WILAYAH']), str_contains($name, 'WILAYAH'), str_contains($name, 'KANWIL') => 'Kantor Wilayah',
            $level === 'KP', $p->kode_cabang === '000' => 'Kantor Pusat', default => 'Kantor Cabang & Kas',
        };
    }

    private function status(?string $value): string
    {
        return match (strtoupper(trim((string) $value))) { 'TETAP', 'PEGAWAI TETAP' => 'Tetap', 'KONTRAK', 'PKWT' => 'Kontrak', 'THL', 'TENAGA HARIAN LEPAS' => 'THL', 'OUTSOURCE', 'OUTSOURCING' => 'Outsourcing', 'CAPEG', 'CALON PEGAWAI' => 'Calon Pegawai', default => 'Lainnya' };
    }

    private function date(?string $value): ?CarbonImmutable
    {
        if (! $value || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) { return null; }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();
    }
}
