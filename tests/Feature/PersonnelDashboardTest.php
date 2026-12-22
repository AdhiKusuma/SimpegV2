<?php

namespace Tests\Feature;

use App\Services\PersonnelDashboardService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PersonnelDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-22');
        \Illuminate\Support\Carbon::setTestNow('2026-12-22');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(array $overrides = []): object
    {
        return (object) array_replace([
            'id_peg' => 'A', 'status_aktif' => 1, 'status_kepeg' => 'Tetap', 'tmt_kerja' => '2026-02-01',
            'tgl_lhr' => '1970-01-01', 'tgl_pensiun' => '2026-12-30', 'status_jab' => 'Aktif',
            'jabatan' => 'AO Kredit', 'nama_jabatan' => 'AO Kredit', 'position_level' => 'Staf', 'group_jabatan' => 'Staf',
            'kode_kantor_detail' => '101000', 'kode_cabang' => '101', 'office_level' => 'KC', 'nama_kantor' => 'KC Uji', 'division_name' => 'Divisi Kredit',
        ], $overrides);
    }

    public function test_snapshot_totals_reconcile_highest_education_and_monthly_events_with_unknowns_preserved(): void
    {
        $service = app(PersonnelDashboardService::class);
        $employees = collect([
            $this->employee(),
            $this->employee(['id_peg' => 'B', 'status_kepeg' => 'Outsource', 'jabatan' => 'Teller', 'tgl_lhr' => 'bad', 'tgl_pensiun' => null, 'tmt_kerja' => '0000-00-00']),
            $this->employee(['id_peg' => 'C', 'status_aktif' => 3, 'status_jab' => 'Nonaktif', 'tmt_kerja' => '2020-01-01']),
        ]);
        $education = collect([(object) ['id_peg' => 'A', 'jenjang' => 'SMA'], (object) ['id_peg' => 'A', 'jenjang' => ' S2 '], (object) ['id_peg' => 'A', 'jenjang' => 'S1']]);
        $exits = collect(['C' => (object) ['tmt' => '2026-03-01', 'jns_mutasi' => 'Pensiun']]);
        $jobs = collect([(object) ['id_peg' => 'A', 'tmt_jabatan' => '2020-01-01', 'jabatan' => 'Teller', 'unit_kerja' => '101000'], (object) ['id_peg' => 'A', 'tmt_jabatan' => '2026-05-01', 'jabatan' => 'AO Kredit', 'unit_kerja' => '101000'], (object) ['id_peg' => 'A', 'tmt_jabatan' => '2026-06-01', 'jabatan' => 'AO Kredit', 'unit_kerja' => '101000']]);
        $leaves = collect([(object) ['id_peg' => 'A', 'jns_cuti' => 'Cuti Tahunan'], (object) ['id_peg' => 'A', 'jns_cuti' => 'Cuti Tahunan'], (object) ['id_peg' => 'C', 'jns_cuti' => 'Sakit']]);
        $data = $service->summarize($employees, $education, $exits, $jobs, $leaves, 2026);
        $this->assertSame(2, $data['summary']['active']);
        $this->assertSame(1, $data['summary']['incoming']);
        $this->assertSame(1, $data['summary']['outgoing']);
        $this->assertSame(1, $data['summary']['transitions']);
        $this->assertSame(1, $data['summary']['leave']);
        $this->assertSame(0, $data['summary']['sick']);
        $this->assertNull($data['summary']['attendance']);
        $this->assertNull($data['summary']['duty']);
        $this->assertSame(2, array_sum(array_column($data['scopes'], 'value')));
        $this->assertSame(2, array_sum(array_column($data['officeStatus'], 'total')));
        $this->assertSame(2, array_sum(array_column($data['education'], 'total')));
        $this->assertSame(1, array_sum(array_column($data['education'], 'S2 / S3')));
        $this->assertSame(1, array_sum(array_column($data['education'], 'Belum tercatat')));
        $this->assertSame(2, array_sum(array_column($data['functions'], 'value')));
        $this->assertSame(1, array_sum(array_column($data['officeStatus'], 'Outsourcing')));
        $this->assertSame(1, $data['trend'][1]['incoming']);
        $this->assertSame(1, $data['trend'][2]['outgoing']);
    }

    public function test_empty_scope_has_no_fabricated_employee_or_attendance_counts(): void
    {
        $data = app(PersonnelDashboardService::class)->summarize(collect(), collect(), collect(), collect(), collect(), 2026);
        $this->assertSame(0, $data['summary']['active']);
        $this->assertSame([], $data['scopes']);
        $this->assertSame([], $data['education']);
        $this->assertSame([], $data['functions']);
        $this->assertSame(12, count($data['trend']));
        $this->assertSame(0, array_sum(array_column($data['trend'], 'incoming')));
        $this->assertNull($data['summary']['attendance']);
    }

    public function test_central_chart_separates_head_office_divisions_and_regional_offices_and_preserves_totals(): void
    {
        $common = ['kode_kantor_detail' => '000000', 'kode_cabang' => '000', 'office_level' => 'KP', 'nama_kantor' => 'Kantor Pusat'];
        $employees = collect([
            $this->employee([...$common, 'id_peg' => 'A', 'division_name' => 'Divisi SDM dan Umum']),
            $this->employee([...$common, 'id_peg' => 'B', 'division_name' => 'Divisi Pemasaran']),
            $this->employee([...$common, 'id_peg' => 'C', 'division_name' => '']),
            $this->employee([...$common, 'id_peg' => 'D', 'office_level' => 'KANWIL', 'nama_kantor' => 'Kantor Wilayah Semarang', 'kode_kantor_detail' => '000001']),
        ]);
        $data = app(PersonnelDashboardService::class)->summarize($employees, collect(), collect(), collect(), collect(), 2026);
        $this->assertSame(4, array_sum(array_column($data['central'], 'value')));
        $this->assertEqualsCanonicalizing(['Pusat · Divisi SDM dan Umum', 'Pusat · Divisi Pemasaran', 'Pusat · Unit kerja belum terpetakan', 'Kantor Wilayah Semarang'], array_column($data['central'], 'label'));
        $this->assertSame(4, array_sum(array_column($data['officeStatus'], 'total')));
        $this->assertSame(4, array_sum(array_column($data['education'], 'total')));
    }

    public function test_canonical_assignment_prevents_duplicate_employees_and_keeps_office_filter_effective(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite'); DB::setDefaultConnection('sqlite');
        foreach ([
            'tb_pegawai' => ['id_peg','status_aktif','status_kepeg','tmt_kerja','tgl_lhr','tgl_pensiun'],
            'tb_jabatan' => ['id_jab','id_peg','status_jab','tmt_jabatan','jabatan','kode_jabatan','unit_kerja'],
            'tb_kantor' => ['kode_kantor_detail','kode_cabang','nama_kantor','level'],
            'tb_master_jabatan' => ['kode_jabatan','nama_jabatan','nama_unit_kerja','level','group_jabatan','lingkup'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns): void { foreach ($columns as $column) { $table->string($column)->nullable(); } });
        }
        DB::table('tb_pegawai')->insert(['id_peg' => 'A', 'status_aktif' => '1']);
        DB::table('tb_kantor')->insert([['kode_kantor_detail' => '101000', 'kode_cabang' => '101', 'nama_kantor' => 'Cabang Lama', 'level' => 'KC'], ['kode_kantor_detail' => '102000', 'kode_cabang' => '102', 'nama_kantor' => 'Cabang Baru', 'level' => 'KC']]);
        DB::table('tb_jabatan')->insert([
            ['id_jab' => '1', 'id_peg' => 'A', 'status_jab' => 'Aktif', 'tmt_jabatan' => '2025-01-01', 'unit_kerja' => '101000'],
            ['id_jab' => '2', 'id_peg' => 'A', 'status_jab' => 'Aktif', 'tmt_jabatan' => '2026-01-01', 'unit_kerja' => '102000'],
            ['id_jab' => '3', 'id_peg' => 'A', 'status_jab' => 'Nonaktif', 'tmt_jabatan' => '2026-02-01', 'unit_kerja' => '101000'],
        ]);
        $query = app(PersonnelDashboardService::class)->employeeQuery();
        $rows = $query->get();
        $this->assertCount(1, $rows);
        $this->assertSame('102000', $rows[0]->unit_kerja);
        $this->assertSame('Cabang Baru', $rows[0]->nama_kantor);
        $this->assertCount(0, app(PersonnelDashboardService::class)->employeeQuery()->where('j.unit_kerja', '101000')->get());
        DB::table('tb_master_jabatan')->insert([
            ['kode_jabatan' => '10', 'nama_jabatan' => 'AO Kredit', 'nama_unit_kerja' => 'Unit benar', 'lingkup' => 'KC'],
            ['kode_jabatan' => '11', 'nama_jabatan' => ' ao kredit ', 'nama_unit_kerja' => 'Duplikat nama', 'lingkup' => 'kc'],
            ['kode_jabatan' => '12', 'nama_jabatan' => 'AO Kredit', 'nama_unit_kerja' => 'Lingkup lain', 'lingkup' => 'KP'],
            ['kode_jabatan' => '99', 'nama_jabatan' => 'Kode lama', 'nama_unit_kerja' => 'Fallback kode', 'lingkup' => 'KP'],
        ]);
        DB::table('tb_jabatan')->where('id_jab', '2')->update(['jabatan' => 'AO Kredit', 'kode_jabatan' => '99']);
        $this->assertSame('Unit benar', app(PersonnelDashboardService::class)->employeeQuery()->first()->division_name);
        DB::table('tb_jabatan')->where('id_jab', '2')->update(['jabatan' => '']);
        $this->assertSame('Fallback kode', app(PersonnelDashboardService::class)->employeeQuery()->first()->division_name);
    }
}
