<?php

namespace Tests\Unit;

use App\Http\Controllers\ReportController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class NominativeEducationTest extends TestCase
{
    public function test_nominative_uses_one_latest_education_even_when_status_is_not_akhir(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg');
            $table->string('nama');
            $table->integer('status_aktif');
            $table->string('status_kepeg')->nullable();
        });
        Schema::create('tb_jabatan', function (Blueprint $table): void {
            $table->string('id_peg');
            $table->string('status_jab');
            $table->string('unit_kerja')->nullable();
            $table->string('jabatan')->nullable();
        });
        Schema::create('tb_kantor', function (Blueprint $table): void {
            $table->string('kode_kantor_detail');
        });
        Schema::create('tb_pendidikan', function (Blueprint $table): void {
            $table->integer('id_pendidikan');
            $table->string('id_peg');
            $table->string('jenjang');
            $table->string('nama_sekolah');
            $table->date('tgl_ijazah')->nullable();
            $table->string('th_lulus')->nullable();
            $table->string('status')->nullable();
        });
        foreach (['A', 'B', 'C'] as $id) {
            DB::table('tb_pegawai')->insert(['id_peg' => $id, 'nama' => 'Uji '.$id, 'status_aktif' => 1]);
        }
        DB::table('tb_pendidikan')->insert([
            ['id_pendidikan' => 1, 'id_peg' => 'A', 'jenjang' => 'SMA', 'nama_sekolah' => 'Sekolah Uji', 'tgl_ijazah' => '2000-09-06', 'th_lulus' => '2000', 'status' => 'Lulus'],
            ['id_pendidikan' => 2, 'id_peg' => 'B', 'jenjang' => 'SMA', 'nama_sekolah' => 'Sekolah Lama', 'tgl_ijazah' => '2001-01-01', 'th_lulus' => '2001', 'status' => 'Akhir'],
            ['id_pendidikan' => 3, 'id_peg' => 'B', 'jenjang' => 'S1', 'nama_sekolah' => 'Kampus Uji', 'tgl_ijazah' => '2005-01-01', 'th_lulus' => '2005', 'status' => null],
            ['id_pendidikan' => 4, 'id_peg' => 'B', 'jenjang' => 'S2', 'nama_sekolah' => 'Kampus Terbaru', 'tgl_ijazah' => '2005-01-01', 'th_lulus' => '2005', 'status' => 'Lulus'],
        ]);
        $method = new ReflectionMethod(ReportController::class, 'nominativeQuery');
        $query = $method->invoke(app(ReportController::class), Request::create('/laporan/nominatif'), [
            'kantor' => '', 'jabatan' => '', 'status_kepeg' => '', 'search' => '',
        ]);
        $rows = $query->select('p.id_peg', 'education.jenjang', 'education.nama_sekolah')->get()->keyBy('id_peg');
        $this->assertCount(3, $rows);
        $this->assertSame('SMA', $rows['A']->jenjang);
        $this->assertSame('Sekolah Uji', $rows['A']->nama_sekolah);
        $this->assertSame('S2', $rows['B']->jenjang);
        $this->assertSame('Kampus Terbaru', $rows['B']->nama_sekolah);
        $this->assertNull($rows['C']->jenjang);
    }
}
