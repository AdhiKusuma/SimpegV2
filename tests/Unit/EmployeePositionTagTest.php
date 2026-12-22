<?php

namespace Tests\Unit;

use App\Support\EmployeePositionTag;
use PHPUnit\Framework\TestCase;

class EmployeePositionTagTest extends TestCase
{
    public function test_footer_counts_unique_offices_and_branches_and_normalises_status_aliases(): void
    {
        $row = fn ($code, $branch, $level, $status) => (object) [
            'office_code' => $code, 'branch_code' => $branch,
            'office_level' => $level, 'status_kepeg' => $status,
        ];
        $details = EmployeePositionTag::details([
            $row('000000', '000', 'KP', 'Outsource'),
            $row('021000', '021', 'KC', 'Outsourcing'),
            $row('021001', '021', 'KAS', 'Tenaga Harian Lepas'),
            $row('021001', '021', 'KAS', 'THL'),
            $row('022000', '022', 'KC', 'Outsourcing'),
        ]);

        $this->assertSame('Pusat & Cabang / Kas | Outsourcing & THL', $details['scope_status']);
        $this->assertSame('2 cabang · 4 kantor', $details['office_summary']);
        $this->assertSame([
            'scope_status' => 'Kanwil | Kontrak', 'office_summary' => '1 kantor',
        ], EmployeePositionTag::details([$row('000001', '000', 'KANWIL', 'Kontrak')]));
    }

    public function test_tags_use_database_position_names_and_master_levels(): void
    {
        foreach ([
            ['Direktur Utama', 'Dewan Komisaris dan Direksi', 'PE', 'Direksi'],
            ['Komisaris Independen', 'Dewan Komisaris dan Direksi', 'PE', 'Dewan Komisaris'],
            ['Komite Audit', 'Pengawas', 'PE', 'Komite'],
            ['Kepala Satuan Kerja Audit Internal', 'Kepala Divisi', 'PE', 'Satker'],
            ['Kepala Sub Bidang Kredit', 'Kepala Sub Bidang', 'PS', 'Kasubid'],
            ['Kepala Kantor Kas', 'Kepala Kantor Kas', 'PS', 'Kasubid / KK'],
            ['AO Kredit', 'Staf', 'Staf', 'Fungsi Bisnis'],
            ['Teller', 'Staf', 'Staf', 'Fungsi Ops'],
            ['Staf Umum', 'Staf', 'Staf', 'Staf'],
            ['Satpam', 'Non Staf', 'Non Staf', 'Non Staf'],
            ['Jabatan belum dipetakan', '', '', null],
        ] as [$name, $level, $group, $expected]) {
            $this->assertSame($expected, EmployeePositionTag::label($name, $level, $group), $name);
        }
    }
}
