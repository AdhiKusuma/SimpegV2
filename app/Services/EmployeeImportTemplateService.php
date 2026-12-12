<?php

namespace App\Services;

final class EmployeeImportTemplateService
{
    /**
     * Keep the import contract in one place so templates and export-for-import
     * files cannot drift apart.
     *
     * @return array<int, string>
     */
    public function headers(): array
    {
        return [
            'ID Pegawai (Wajib)',
            'NIK',
            'Nama Lengkap',
            'Tempat Lahir',
            'Tgl Lahir (DD-MM-YY)',
            'Agama',
            'Jenis Kelamin',
            'Gol Darah',
            'Status Nikah',
            'Status Kepegawaian',
            'Alamat',
            'No Telp',
            'Email',
            'TMT Kerja (DD-MM-YY)',
            'Tgl Pensiun (DD-MM-YY - Opsional)',
            'No BPJS TK',
            'No BPJS Kes',
        ];
    }

    public function title(): string
    {
        return 'Template Import Pegawai';
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function examples(): array
    {
        return [[
            'CONTOH-001', '1234567890123456', 'Contoh Nama Pegawai', 'Semarang', '20-11-1990',
            'Islam', 'Laki-laki', 'O', 'Belum Menikah', 'Tetap', 'Jl. Contoh No. 1',
            '081234567890', 'contoh@example.com', '20-11-2025', '-', '123456789012', '123456789012',
        ]];
    }

    /**
     * @return array<string, array{title: string, values: array<int, string>}>
     */
    public function lists(): array
    {
        return [
            'agama' => [
                'title' => 'Agama',
                'values' => ['Islam', 'Protestan', 'Katolik', 'Hindu', 'Budha', 'KongHuCu'],
            ],
            'jenis_kelamin' => [
                'title' => 'Jenis kelamin',
                'values' => ['Laki-laki', 'Perempuan'],
            ],
            'gol_darah' => [
                'title' => 'Golongan darah',
                'values' => ['-', 'A', 'B', 'AB', 'O'],
            ],
            'status_nikah' => [
                'title' => 'Status pernikahan',
                'values' => ['Menikah', 'Belum Menikah', 'Janda', 'Duda'],
            ],
            'status_kepegawaian' => [
                'title' => 'Status kepegawaian',
                'values' => ['Tetap', 'Calon Pegawai', 'Kontrak', 'Outsourcing'],
            ],
        ];
    }

    /**
     * @return array<int, array{column: string, list: string}>
     */
    public function validations(): array
    {
        return [
            ['column' => 'F', 'list' => 'agama'],
            ['column' => 'G', 'list' => 'jenis_kelamin'],
            ['column' => 'H', 'list' => 'gol_darah'],
            ['column' => 'I', 'list' => 'status_nikah'],
            ['column' => 'J', 'list' => 'status_kepegawaian'],
        ];
    }
}
