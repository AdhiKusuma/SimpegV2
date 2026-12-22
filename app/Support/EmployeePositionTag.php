<?php

namespace App\Support;

final class EmployeePositionTag
{
    /** Build the card footer from offices and statuses represented in its result. */
    public static function details(iterable $rows): array
    {
        $scopes = [];
        $offices = [];
        $branches = [];
        $statuses = [];
        foreach ($rows as $row) {
            $level = mb_strtoupper(trim((string) ($row->office_level ?? '')));
            $name = mb_strtoupper(trim((string) ($row->office_name ?? '')));
            $code = trim((string) ($row->office_code ?? ''));
            $branch = trim((string) ($row->branch_code ?? ''));
            $scope = match (true) {
                $code === '' => 'Kantor belum terpetakan',
                in_array($level, ['KANWIL', 'KW', 'WILAYAH'], true), str_contains($name, 'WILAYAH'), str_contains($name, 'KANWIL') => 'Kanwil',
                $level === 'KP', $branch === '000' => 'Pusat',
                default => 'Cabang / Kas',
            };
            $scopes[$scope] = true;
            if ($code !== '') {
                $offices[$code] = true;
            }
            if ($scope === 'Cabang / Kas' && $branch !== '') {
                $branches[$branch] = true;
            }
            $status = trim((string) ($row->status_kepeg ?? ''));
            $status = match (mb_strtoupper($status)) {
                'TETAP' => 'Tetap',
                'KONTRAK' => 'Kontrak',
                'CAPEG', 'CALON PEGAWAI' => 'Calon Pegawai',
                'OUTSOURCE', 'OUTSOURCING' => 'Outsourcing',
                'THL', 'TENAGA HARIAN LEPAS' => 'THL',
                '' => 'Status belum tercatat',
                default => $status,
            };
            $statuses[$status] = true;
        }

        $orderedScopes = array_values(array_intersect(['Pusat', 'Kanwil', 'Cabang / Kas', 'Kantor belum terpetakan'], array_keys($scopes)));
        $orderedStatuses = array_keys($statuses);
        sort($orderedStatuses, SORT_NATURAL | SORT_FLAG_CASE);
        $officeSummary = count($offices).' kantor';
        if ($branches !== []) {
            $officeSummary = count($branches).' cabang · '.$officeSummary;
        }

        return [
            'scope_status' => implode(' & ', $orderedScopes).' | '.implode(' & ', $orderedStatuses),
            'office_summary' => $officeSummary,
        ];
    }

    /** Presentation labels only; never alter the stored position or group. */
    public static function label(string $name, string $level = '', string $group = ''): ?string
    {
        $name = mb_strtolower(trim($name));
        $level = trim($level);
        $group = trim($group);

        return match (true) {
            str_starts_with($name, 'komisaris') => 'Dewan Komisaris',
            str_starts_with($name, 'direktur') => 'Direksi',
            str_starts_with($name, 'komite'), str_contains($name, 'anggota komite') => 'Komite',
            str_starts_with($name, 'kepala satuan kerja') => 'Satker',
            $level === 'Kepala Kantor Wilayah' => 'Kakanwil',
            $level === 'Kepala Cabang' => 'Pincab',
            $level === 'Kepala Kantor Kas' => 'Kasubid / KK',
            $level === 'Kepala Divisi' => 'Kadiv',
            $level === 'Kepala Bidang' => 'Kabid',
            $level === 'Kepala Sub Bidang' => 'Kasubid',
            in_array(mb_strtolower($group), ['non staf', 'non staff'], true),
            in_array(mb_strtolower($level), ['non staf', 'non staff'], true) => 'Non Staf',
            in_array($name, ['ao kredit', 'ao dana', 'ao remedial', 'staf analis kredit dan appraisal', 'staf admin dan legal kredit', 'staf administrasi dan legal kredit'], true) => 'Fungsi Bisnis',
            in_array($name, ['teller', 'customer service'], true), str_starts_with($name, 'staf akuntansi dan pelaporan') => 'Fungsi Ops',
            $level !== '' => $level,
            $group !== '' => $group,
            default => null,
        };
    }
}
