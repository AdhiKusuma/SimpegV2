<?php

namespace App\Services;

use App\Models\Legacy\TbPegawai;
use App\Support\EmployeePositionMapping;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class EmployeeMultiSearchService
{
    public const EDUCATION = ['S3', 'S2', 'S1', 'D4', 'D3', 'D2', 'D1', 'SMA', 'SMK', 'SMP', 'SD'];

    public function source(Request $request): Builder
    {
        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $query = TbPegawai::query()->from('tb_pegawai as p')
            ->leftJoin('tb_jabatan as j', function ($join): void {
                $join->on('j.id_peg', '=', 'p.id_peg')->where('j.status_jab', 'Aktif')
                    ->whereRaw('j.id_jab = (SELECT MAX(latest.id_jab) FROM tb_jabatan latest WHERE latest.id_peg = p.id_peg AND latest.status_jab = ?)', ['Aktif']);
            })->where('p.status_aktif', 1);
        EmployeePositionMapping::joinMaster($query, 'j', 'mj', 'k');
        app(EmployeeAccessService::class)->applyToEmployeeQuery($query, $request, 'p.id_peg');
        $query->select('p.id_peg', 'p.nama', 'p.nik', 'p.tgl_lhr', 'p.tmt_kerja', 'p.status_kepeg', 'k.nama_kantor', 'k.kode_kantor_detail as office_code', 'mj.nama_unit_kerja as division')
            ->selectRaw("COALESCE(NULLIF(TRIM(j.jabatan), ''), NULLIF(TRIM(mj.nama_jabatan), ''), 'Belum ada jabatan') as position")
            ->selectRaw("CASE WHEN UPPER(TRIM(k.level)) IN ('KANWIL','KW','WILAYAH') OR UPPER(k.nama_kantor) LIKE '%WILAYAH%' OR UPPER(k.nama_kantor) LIKE '%KANWIL%' THEN 'Kantor Wilayah' WHEN UPPER(TRIM(k.level)) = 'KP' OR k.kode_cabang = '000' THEN 'Kantor Pusat' WHEN k.kode_kantor_detail IS NOT NULL THEN 'Kantor Cabang & Kas' ELSE 'Belum terpetakan' END as unit_category");
        $education = DB::table('tb_pendidikan as edu')->whereColumn('edu.id_peg', 'p.id_peg');
        $rank = 'CASE UPPER(TRIM(edu.jenjang)) ';
        foreach (self::EDUCATION as $index => $level) {
            $rank .= "WHEN '$level' THEN $index ";
        }
        $education->selectRaw('UPPER(TRIM(edu.jenjang))')->orderByRaw($rank.'ELSE 99 END')->orderByDesc('edu.id_pendidikan')->limit(1);
        $query->selectSub($education, 'education');
        $query->selectSub(DB::table('tb_sertifikasi as cert')->whereColumn('cert.id_peg', 'p.id_peg')->whereNotNull('cert.sertifikasi')->whereRaw("TRIM(cert.sertifikasi) <> ''")->selectRaw('COUNT(*)'), 'certification_count');
        $query->selectSub(DB::table('tb_sertifikasi as cert')->whereColumn('cert.id_peg', 'p.id_peg')
            ->where(fn ($q) => $q->where('cert.sertifikasi', 'like', '%OJK%')->orWhere('cert.sertifikasi', 'like', '%LSP%'))->selectRaw('COUNT(*)'), 'ojk_lsp_count');
        $query->selectSub(DB::table('tb_hukuman as penalty')->whereColumn('penalty.id_peg', 'p.id_peg')
            ->where(fn ($q) => $q->whereNull('penalty.tgl_sk')->orWhereDate('penalty.tgl_sk', '<=', $today))
            ->where(fn ($q) => $q->whereNull('penalty.tgl_pulih')->orWhere('penalty.tgl_pulih', '0000-00-00')->orWhereDate('penalty.tgl_pulih', '>', $today))->selectRaw('COUNT(*)'), 'discipline_count');
        // JP has no source column in the current schema; never infer hours from attendance/costs.
        $query->selectRaw('NULL as training_hours');

        return DB::query()->fromSub($query->toBase(), 'employees');
    }

    public function filtered(Builder $source, array $filters): Builder
    {
        $query = clone $source;
        foreach (['name' => 'nama', 'identity' => 'id_peg'] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $value = '%'.$filters[$key].'%';
                $query->where(function ($q) use ($key, $column, $value): void {
                    $q->where($column, 'like', $value);
                    if ($key === 'identity') {
                        $q->orWhere('nik', 'like', $value);
                    }
                });
            }
        }
        foreach (['unit_category', 'office_code', 'position', 'education'] as $key) {
            if (($filters[$key] ?? '') !== '') {
                $query->where($key, $filters[$key]);
            }
        }
        if (($filters['status'] ?? '') !== '') {
            $statuses = match ($filters['status']) {
                'Calon Pegawai' => ['calon pegawai', 'capeg'],
                'Outsourcing' => ['outsourcing', 'outsource'],
                'THL' => ['thl', 'tenaga harian lepas'],
                default => [mb_strtolower($filters['status'])],
            };
            $query->whereIn(DB::raw('LOWER(TRIM(status_kepeg))'), $statuses);
        }
        $today = CarbonImmutable::now('Asia/Jakarta')->startOfDay();
        $band = $filters['age'] ?? '';
        if ($band !== '') {
            [$min, $max] = match ($band) {
                'under30' => [0, 29], '30_39' => [30, 39], '40_49' => [40, 49], '50_59' => [50, 59], default => [60, null],
            };
            $query->whereDate('tgl_lhr', '<=', $today->subYearsNoOverflow($min)->toDateString());
            if ($max !== null) {
                $query->whereDate('tgl_lhr', '>', $today->subYearsNoOverflow($max + 1)->toDateString());
            }
        }
        if (($filters['tenure'] ?? '') !== '') {
            $query->whereDate('tmt_kerja', '<=', $today->subYearsNoOverflow((int) $filters['tenure'])->toDateString());
        }
        if (($filters['certification'] ?? '') !== '') {
            $cert = $filters['certification'];
            $query->where($cert === 'ojk_lsp' ? 'ojk_lsp_count' : 'certification_count', $cert === 'none' ? '=' : '>', 0);
        }
        if (($filters['discipline'] ?? '') !== '') {
            $query->where('discipline_count', $filters['discipline'] === 'none' ? '=' : '>', 0);
        }

        return $query;
    }

    public function options(Builder $source): array
    {
        $offices = (clone $source)->whereNotNull('office_code')->select('office_code', 'nama_kantor', 'unit_category')->distinct()->orderBy('nama_kantor')->get();

        return [
            'offices' => $offices->map(fn ($row) => ['value' => $row->office_code, 'label' => $row->nama_kantor, 'category' => $row->unit_category])->all(),
            'positions' => (clone $source)->select('position')->distinct()->orderBy('position')->pluck('position')->all(),
            'statuses' => (clone $source)->whereNotNull('status_kepeg')->select('status_kepeg')->distinct()->orderBy('status_kepeg')->pluck('status_kepeg')->all(),
            'education' => self::EDUCATION,
        ];
    }

    public function rows($rows): array
    {
        $ids = collect($rows)->pluck('id_peg');
        $certificates = DB::table('tb_sertifikasi')->whereIn('id_peg', $ids)->orderByDesc('tgl_sertifikat')->get(['id_peg', 'sertifikasi'])->groupBy('id_peg');

        return collect($rows)->map(function ($row) use ($certificates): array {
            $record = (array) $row;
            unset($record['nik'], $record['tgl_lhr'], $record['tmt_kerja']);
            $record['certifications'] = $certificates->get($row->id_peg, collect())->pluck('sertifikasi')->filter()->unique()->values()->all();

            return $record;
        })->all();
    }

    public function family(string $id): array
    {
        $rows = [];
        foreach (['tb_suamiistri' => 'Pasangan', 'tb_anak' => 'Anak', 'tb_ortu' => 'Orang tua'] as $table => $fallback) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $fields = array_values(array_intersect(['nama', 'status_hub', 'nik', 'jk', 'tmp_lhr', 'tgl_lhr', 'pendidikan', 'pekerjaan'], Schema::getColumnListing($table)));
            foreach (DB::table($table)->where('id_peg', $id)->get($fields) as $person) {
                $item = (array) $person;
                $item['relationship'] = trim((string) ($person->status_hub ?? '')) ?: $fallback;
                $rows[] = $item;
            }
        }

        return ['family' => $rows, 'kinship' => [], 'kinship_available' => false];
    }
}
