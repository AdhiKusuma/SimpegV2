<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PayrollImportReferenceService
{
    /** Snapshot of active employees and saved payroll masters within download scope. */
    public function rows(array $scope): array
    {
        $query = DB::table('tb_pegawai as p')
            ->join('tb_jabatan as j', 'j.id_peg', '=', 'p.id_peg')
            ->where('j.status_jab', 'Aktif')
            // Same assignment ordering as payroll import validation.
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')->from('tb_jabatan as newer')
                    ->whereColumn('newer.id_peg', 'j.id_peg')->where('newer.status_jab', 'Aktif')
                    ->where(function ($order): void {
                        $order->whereRaw("COALESCE(newer.tmt_jabatan, '') > COALESCE(j.tmt_jabatan, '')")
                            ->orWhere(function ($tie): void {
                                $tie->whereRaw("COALESCE(newer.tmt_jabatan, '') = COALESCE(j.tmt_jabatan, '')")
                                    ->whereColumn('newer.id_jab', '>', 'j.id_jab');
                            });
                    });
            })
            ->join('tb_kantor as k', 'k.kode_kantor_detail', '=', 'j.unit_kerja')
            ->where('p.status_aktif', '1')
            ->whereNotNull('j.jabatan')->where('j.jabatan', '<>', '')
            ->when($scope['restricted'] ?? false, fn ($q) => $q->whereIn('j.unit_kerja', $scope['codes'] ?? []))
            ->select(['p.id_peg', 'p.nama', 'p.status_kepeg', 'j.jabatan', 'j.unit_kerja', 'k.nama_kantor'])
            ->orderBy('p.id_peg');
        $employees = $query->get();
        $ids = $employees->pluck('id_peg')->all();
        $masters = Schema::hasTable('payroll_salary_masters')
            ? DB::table('payroll_salary_masters')->whereIn('employee_id', $ids)
                ->when($scope['restricted'] ?? false, fn ($q) => $q->whereIn('office_code', $scope['codes'] ?? []))
                ->get()->keyBy('employee_id')
            : collect();
        $spouses = DB::table('tb_suamiistri')->whereIn('id_peg', $ids)->select('id_peg', DB::raw('COUNT(*) as count'))->groupBy('id_peg')->pluck('count', 'id_peg');
        $children = DB::table('tb_anak')->whereIn('id_peg', $ids)->select('id_peg', DB::raw('COUNT(*) as count'))->groupBy('id_peg')->pluck('count', 'id_peg');

        return $employees->map(function ($employee) use ($masters, $spouses, $children): array {
            $master = $masters->get($employee->id_peg);
            $amount = fn ($field) => $master ? (string) ($master->{$field} ?? '0') : null;
            // Column order matches Template Import. A holds the lookup key,
            // while C stays available as the ordinary employee ID column.
            return [
                (string) $employee->id_peg, (string) $employee->unit_kerja, (string) $employee->id_peg,
                null, null, (string) $employee->nama,
                (string) $employee->jabatan, (string) $employee->unit_kerja, (string) $employee->status_kepeg,
                $amount('golongan_pegawai'), null,
                (int) ($spouses[$employee->id_peg] ?? 0), (int) ($children[$employee->id_peg] ?? 0),
                $amount('gaji_pokok'), $amount('tunj_suami_istri'), $amount('tunj_anak'),
                $amount('tunj_jabatan'), $amount('tunj_ops'), $amount('tunj_kinerja'), $amount('tunj_masa_kerja'),
                $amount('tunj_fungsional'), $amount('honor_kontrak'), $amount('thl'), $amount('tunj_pajak'), $amount('uang_makan_kontrak'),
                null, $amount('bpjs_kesehatan'), $amount('bpjs_tenaga_kerja'), $amount('absensi'),
                $amount('angsuran_kredit'), $amount('keris'), null, null,
                null, $master?->no_hp_keris, null,
            ];
        })->all();
    }
}
