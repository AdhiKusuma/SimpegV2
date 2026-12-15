<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeePositionMappingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->primary();
            $table->integer('status_aktif');
        });
        Schema::create('tb_jabatan', function (Blueprint $table): void {
            $table->id('id_jab');
            $table->string('id_peg');
            $table->integer('kode_jabatan');
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja');
            $table->string('status_jab');
        });
        Schema::create('tb_kantor', function (Blueprint $table): void {
            $table->string('kode_kantor_detail')->primary();
            $table->string('kode_cabang');
            $table->string('level');
        });
        Schema::create('tb_master_jabatan', function (Blueprint $table): void {
            $table->integer('kode_jabatan')->primary();
            $table->string('nama_jabatan');
            $table->string('nama_unit_kerja');
            $table->string('lingkup');
        });
        Schema::create('tb_mutasi', fn (Blueprint $table) => $table->string('id_peg'));
        DB::table('tb_pegawai')->insert(['id_peg' => '131-057', 'status_aktif' => 1]);
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '021000', 'kode_cabang' => '021', 'level' => 'KC']);
        DB::table('tb_jabatan')->insert(['id_peg' => '131-057', 'kode_jabatan' => 74, 'jabatan' => 'Staf Administrasi dan Legal Kredit', 'unit_kerja' => '021000', 'status_jab' => 'Aktif']);
        DB::table('tb_master_jabatan')->insert([
            ['kode_jabatan' => 74, 'nama_jabatan' => 'Kepala Bidang APU PPT dan Perlindungan Konsumen', 'nama_unit_kerja' => 'Satuan Kerja Kepatuhan', 'lingkup' => 'KP'],
            ['kode_jabatan' => 75, 'nama_jabatan' => 'Staf Administrasi dan Legal Kredit', 'nama_unit_kerja' => 'Divisi Pusat', 'lingkup' => 'KP'],
            ['kode_jabatan' => 120, 'nama_jabatan' => 'Staf Administrasi dan Legal Kredit', 'nama_unit_kerja' => 'Kantor Cabang', 'lingkup' => 'KC'],
        ]);
    }

    public function test_assignment_uses_its_saved_name_and_matching_office_scope_despite_colliding_reference_codes(): void
    {
        $controller = app(EmployeeController::class);
        $base = new \ReflectionMethod($controller, 'baseQuery');
        $query = $base->invoke($controller, 'active');
        $row = $query->select('p.id_peg', 'j.jabatan', 'mj.nama_jabatan as master_jabatan', 'mj.nama_unit_kerja as divisi')->first();
        $this->assertSame(1, $base->invoke($controller, 'active')->count());
        $this->assertSame('Kantor Cabang', $row->divisi);
        $present = new \ReflectionMethod($controller, 'presentEmployee');
        $this->assertSame('Staf Administrasi dan Legal Kredit', $present->invoke($controller, $row)['jabatan']);

        // A subsequent correction must be visible immediately, even when no
        // matching organisational master exists for the updated assignment.
        DB::table('tb_jabatan')->where('id_peg', '131-057')->update(['jabatan' => 'Jabatan Baru']);
        $row = $base->invoke($controller, 'active')->select('p.id_peg', 'j.jabatan', 'mj.nama_jabatan as master_jabatan', 'mj.nama_unit_kerja as divisi')->first();
        $this->assertNull($row->divisi);
        $this->assertSame('Jabatan Baru', $present->invoke($controller, $row)['jabatan']);
    }

    public function test_legacy_assignment_without_a_name_keeps_the_code_fallback(): void
    {
        DB::table('tb_jabatan')->update(['jabatan' => '  ']);
        $controller = app(EmployeeController::class);
        $row = (new \ReflectionMethod($controller, 'baseQuery'))->invoke($controller, 'active')
            ->select('p.id_peg', 'j.jabatan', 'mj.nama_jabatan as master_jabatan', 'mj.nama_unit_kerja as divisi')->first();
        $this->assertSame('Kepala Bidang APU PPT dan Perlindungan Konsumen', (new \ReflectionMethod($controller, 'presentEmployee'))->invoke($controller, $row)['jabatan']);
    }
}
