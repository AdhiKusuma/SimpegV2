<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ListFilterService
{
    /** Column names are server-owned; request data is used only as bound values. */
    private function configuration(string $resource): array
    {
        return match ($resource) {
            'family' => ['f.id_peg', ['hubungan' => ['Hubungan keluarga', 'f.status_hub'], 'pendidikan_keluarga' => ['Pendidikan keluarga', 'f.pendidikan'], 'pekerjaan_keluarga' => ['Pekerjaan keluarga', 'f.pekerjaan']], 'f.tgl_lhr', true],
            'pengangkatan' => ['angkat.id_peg_baru', ['jenis_pengangkatan' => ['Jenis pengangkatan', 'angkat.jns_mutasi']], 'angkat.tgl_mutasi', true],
            'bahasa' => ['bahasa.id_peg', [], null, true],
            'latihan' => ['latihan.id_peg', ['pelatih' => ['Pelatih', 'latihan.nama_pelatih']], null, true],
            'dp3' => ['dp3.id_peg', [], 'dp3.periode_akhir', true],
            'pangkat' => ['pangkat.id_peg', [], null, true],
            'penghargaan' => ['penghargaan.id_peg', ['penghargaan' => ['Penghargaan', 'penghargaan.penghargaan'], 'pemberi' => ['Pemberi penghargaan', 'penghargaan.pemberi']], null, false],
            'penugasan' => ['penugasan.id_peg', ['tujuan' => ['Negara / tujuan', 'penugasan.tujuan']], null, false],
            'seminar' => ['seminar.id_peg', ['penyelenggara' => ['Penyelenggara', 'seminar.penyelenggara']], 'seminar.tgl_mulai', false],
            'cuti' => ['cuti.id_peg', [], 'cuti.tgl_mulai', false],
            'pendidikan' => ['edu.id_peg', ['status_pendidikan' => ['Status pendidikan', 'edu.status'], 'jurusan' => ['Jurusan', 'edu.jurusan']], null, false],
            'sertifikasi' => ['s.id_peg', ['penyelenggara' => ['Penyelenggara', 's.penyelenggara']], 's.tgl_sertifikat', false],
            'diklat' => ['d.id_peg', ['angkatan' => ['Angkatan', 'd.angkatan']], null, false],
            'jabatan' => ['j.id_peg', [], 'j.tmt_jabatan', false],
            'offices' => [null, ['status_kantor' => ['Status kantor', 'o.status_kantor'], 'level' => ['Jenis kantor', 'o.level']], null, false],
            'users' => [null, ['status_akun' => ['Status akun', 'status_aktif'], 'jabatan_akun' => ['Jabatan akun', 'jabatan']], null, false],
            'golongan' => [null, ['filter_search' => ['Cari nama golongan', 'nama_mastergol', 'text']], null, false],
            'eselon' => [null, ['filter_search' => ['Cari nama eselon', 'nama_masteresl', 'text']], null, false],
            'approvals' => [null, ['jenis_pengajuan' => ['Jenis pengajuan', 'change_type'], 'tahun_pengajuan' => ['Tahun payroll', 'tahun'], 'bulan_pengajuan' => ['Bulan payroll', 'bulan'], 'pengaju' => ['ID pengaju', 'requested_by']], 'submitted_at', false],
            'notifications' => [null, ['filter_search' => ['Cari judul notifikasi', 'judul', 'text']], 'waktu_notif', false],
            'nominative' => [null, ['jenjang' => ['Jenjang pendidikan', 'education.jenjang'], 'jenis_kelamin' => ['Jenis kelamin', 'p.jk']], 'p.tmt_kerja', false],
        };
    }

    public function apply(Request $request, Builder $query, string $resource, bool $withOptions = true): array
    {
        [$employeeColumn, $columns, $dateColumn, $includeOffice] = $this->configuration($resource);
        $base = clone $query;
        $fields = [];
        foreach ($columns as $name => $definition) {
            [$label, $column] = $definition;
            $type = $definition[2] ?? 'select';
            $value = $request->string($name)->trim()->value();
            $options = $withOptions && $type === 'select' ? (clone $base)->reorder()->select($column)->whereNotNull($column)->whereRaw("CAST({$column} AS CHAR) <> ''")->distinct()->orderBy($column)->pluck($column)->map(fn ($item) => ['value' => (string) $item, 'label' => (string) $item])->all() : [];
            if ($name === 'status_akun') {
                $options = array_map(fn ($option) => ['value' => $option['value'], 'label' => match ($option['value']) {
                    '1' => 'Aktif', '0' => 'Nonaktif', default => $option['label']
                }], $options);
            }
            if ($name === 'jenis_pengajuan') {
                $labels = ['import' => 'Import payroll', 'manual_create' => 'Tambah master gaji', 'manual_update' => 'Ubah master gaji', 'manual_edit' => 'Ubah master gaji', 'manual_delete' => 'Hapus master gaji'];
                $options = array_map(fn ($option) => ['value' => $option['value'], 'label' => $labels[$option['value']] ?? $option['label']], $options);
            }
            if ($name === 'bulan_pengajuan') {
                $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
                $options = array_map(fn ($option) => ['value' => $option['value'], 'label' => $months[(int) $option['value']] ?? $option['label']], $options);
            }
            $fields[] = compact('name', 'label', 'value', 'options', 'type');
            if ($value !== '') {
                if ($name === 'status_akun') {
                    $query->whereRaw("CAST({$column} AS CHAR) = ?", [$value]);
                } else {
                    $query->where($column, $type === 'text' ? 'like' : '=', $type === 'text' ? '%'.$value.'%' : $value);
                }
            }
        }

        if ($employeeColumn !== null) {
            $office = $request->string('kantor')->trim()->value();
            $scopeOffice = strtolower((string) $request->session()->get('hak_akses')) === 'kepala' ? (string) $request->session()->get('kode_kantor') : '';
            $division = $request->string('divisi')->trim()->value();
            $position = $request->string('filter_jabatan')->trim()->value();
            $status = $request->string('filter_status_kepeg')->trim()->value();
            $employees = (clone $base)->reorder()->select($employeeColumn)->toBase();
            $positions = DB::table('tb_jabatan as filter_j')
                ->leftJoin('tb_master_jabatan as filter_m', 'filter_m.kode_jabatan', '=', 'filter_j.kode_jabatan')
                ->leftJoin('tb_kantor as filter_k', 'filter_k.kode_kantor_detail', '=', 'filter_j.unit_kerja')
                ->where('filter_j.status_jab', 'Aktif')
                ->when($scopeOffice !== '', fn ($q) => $q->where('filter_j.unit_kerja', $scopeOffice))
                ->whereIn('filter_j.id_peg', $employees);
            if ($withOptions) {
                $relations = (clone $positions)->select('filter_j.unit_kerja as kantor', 'filter_m.nama_unit_kerja as divisi', 'filter_j.jabatan as jabatan', 'filter_k.nama_kantor')->distinct()->get();
                if ($includeOffice) {
                    $options = $relations->filter(fn ($row) => (string) $row->kantor !== '')->unique('kantor')->map(fn ($row) => ['value' => (string) $row->kantor, 'label' => $row->nama_kantor ?: (string) $row->kantor])->sortBy('label')->values()->all();
                    $fields[] = ['name' => 'kantor', 'label' => 'Kantor / area', 'value' => $office, 'options' => $options, 'type' => 'select'];
                }
                $dimensions = ['divisi' => ['Divisi / unit kerja', 'filter_m.nama_unit_kerja', $division]];
                if ($resource !== 'jabatan') {
                    $dimensions['filter_jabatan'] = ['Jabatan pegawai', 'filter_j.jabatan', $position];
                }
                foreach ($dimensions as $name => [$label, $column, $value]) {
                    $key = $name === 'divisi' ? 'divisi' : 'jabatan';
                    $options = $relations->filter(fn ($row) => trim((string) $row->{$key}) !== '')->groupBy($key)->map(fn ($rows, $item) => ['value' => (string) $item, 'label' => (string) $item, 'scopes' => $rows->map(fn ($row) => ['kantor' => (string) $row->kantor, 'divisi' => (string) $row->divisi])->values()->all()])->sortBy('label')->values()->all();
                    $dependencies = $includeOffice ? ['kantor'] : [];
                    if ($name === 'filter_jabatan') {
                        $dependencies[] = 'divisi';
                    }
                    $fields[] = compact('name', 'label', 'value', 'options', 'dependencies') + ['type' => 'select'];
                }
                $options = DB::table('tb_pegawai')->whereIn('id_peg', $employees)->whereNotNull('status_kepeg')->where('status_kepeg', '<>', '')->distinct()->orderBy('status_kepeg')->pluck('status_kepeg')->map(fn ($item) => ['value' => (string) $item, 'label' => (string) $item])->all();
                $fields[] = ['name' => 'filter_status_kepeg', 'label' => 'Status kepegawaian', 'value' => $status, 'options' => $options, 'type' => 'select'];
            }
            if (($includeOffice && $office !== '') || $division !== '' || $position !== '') {
                $query->whereExists(function ($scope) use ($employeeColumn, $office, $division, $position): void {
                    $scope->selectRaw('1')->from('tb_jabatan as filter_scope')
                        ->leftJoin('tb_master_jabatan as filter_master', 'filter_master.kode_jabatan', '=', 'filter_scope.kode_jabatan')
                        ->whereColumn('filter_scope.id_peg', $employeeColumn)->where('filter_scope.status_jab', 'Aktif')
                        ->when($office !== '', fn ($q) => $q->where('filter_scope.unit_kerja', $office))
                        ->when($division !== '', fn ($q) => $q->where('filter_master.nama_unit_kerja', $division))
                        ->when($position !== '', fn ($q) => $q->where('filter_scope.jabatan', $position));
                });
            }
            if ($status !== '') {
                $query->whereExists(fn ($scope) => $scope->selectRaw('1')->from('tb_pegawai as filter_employee')->whereColumn('filter_employee.id_peg', $employeeColumn)->where('filter_employee.status_kepeg', $status));
            }
        }

        if ($dateColumn !== null) {
            $rules = ['tanggal_dari' => ['nullable', 'date_format:Y-m-d'], 'tanggal_sampai' => ['nullable', 'date_format:Y-m-d']];
            if ($request->filled('tanggal_dari') && $request->filled('tanggal_sampai')) {
                $rules['tanggal_sampai'][] = 'after_or_equal:tanggal_dari';
            }
            $request->validate($rules);
            $dateLabel = match ($resource) {
                'family' => 'Tanggal lahir', 'dp3' => 'Akhir periode', 'jabatan' => 'TMT jabatan', 'nominative' => 'Mulai kerja', default => 'Tanggal'
            };
            foreach (['tanggal_dari' => ['dari', '>='], 'tanggal_sampai' => ['sampai', '<=']] as $name => [$suffix, $operator]) {
                $value = $request->string($name)->trim()->value();
                $fields[] = ['name' => $name, 'label' => $dateLabel.' '.$suffix, 'value' => $value, 'type' => 'date'];
                if ($value !== '') {
                    $query->whereDate($dateColumn, $operator, $value);
                }
            }
        }

        return $fields;
    }
}
