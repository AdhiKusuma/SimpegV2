<?php

namespace App\Services;

use Carbon\Carbon;

final class DiklatImportTemplateService
{
    public function __construct(private readonly XlsxExportService $xlsx) {}

    public function make(array $employeeIds, array $masters): string
    {
        $rows = [];
        foreach ($masters as $master) {
            if (! $master['date_reg'] || $master['target_peserta'] < 1) {
                continue;
            }
            $date = Carbon::parse($master['date_reg'])->format('d-m-Y');
            $choice = '[DIKLAT:'.$master['value'].'] '.$master['label'].' | '.$date.' | '.($master['penyelenggara'] ?: '-');
            $rows[] = [$choice, $master['penyelenggara'] ?? '', (int) $master['batas_per_peserta'], $master['tahun'], $date];
        }

        $formulas = [];
        if ($rows !== []) {
            $range = "'Master Diklat'!\$A\$2:\$E\$".(count($rows) + 1);
            foreach (['C' => 2, 'E' => 3, 'G' => 4, 'H' => 5] as $column => $index) {
                $lookup = 'VLOOKUP($B{row},'.$range.','.$index.',FALSE)';
                $result = $column === 'C' ? 'IF('.$lookup.'="","",'.$lookup.')' : $lookup;
                $formulas[$column] = 'IF($B{row}="","",'.$result.')';
            }
        }

        return $this->xlsx->makeTemplate(
            ['ID Pegawai (ID/NIK)', 'Nama Diklat', 'Penyelenggara', 'Tempat', 'Biaya (Rp)', 'Angkatan (opsional)', 'Tahun (tahun)', 'Tgl Awal Diklat (dd-mm-yyyy)'],
            'Template Diklat',
            $rows === [] ? [] : [['CONTOH-001', $rows[0][0], $rows[0][1], 'Isi tempat pelatihan', $rows[0][2], 'Opsional', $rows[0][3], $rows[0][4]]],
            [
                'id_peg' => ['title' => 'ID Pegawai aktif', 'values' => $employeeIds],
                'nama_diklat' => ['title' => 'Pilih kegiatan diklat', 'values' => array_column($rows, 0)],
            ],
            [
                ['column' => 'A', 'list' => 'id_peg'],
                ['column' => 'B', 'list' => 'nama_diklat', 'prompt' => 'Pilih kegiatan; penyelenggara, biaya, tahun, dan tanggal terisi otomatis.'],
            ],
            [
                'formulas' => $formulas,
                'sheets' => [[
                    'name' => 'Master Diklat',
                    'rows' => array_merge([['Pilihan kegiatan', 'Penyelenggara', 'Biaya per peserta (Rp)', 'Tahun', 'Tanggal awal']], $rows),
                    'withBorders' => true,
                ]],
            ],
        );
    }
}
