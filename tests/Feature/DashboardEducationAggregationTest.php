<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DashboardEducationAggregationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('tb_pegawai', function (Blueprint $table): void { $table->string('id_peg')->primary(); $table->integer('status_aktif'); });
        Schema::create('tb_jabatan', function (Blueprint $table): void { $table->string('id_peg'); $table->string('unit_kerja'); $table->string('status_jab'); });
        Schema::create('tb_pendidikan', function (Blueprint $table): void { $table->id('id_pendidikan'); $table->string('id_peg'); $table->string('jenjang')->nullable(); });
    }

    public function test_counts_highest_recognised_education_once_per_active_employee_and_preserves_scope_and_freshness(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $id) {
            DB::table('tb_pegawai')->insert(['id_peg' => $id, 'status_aktif' => $id === 'E' ? 0 : 1]);
            DB::table('tb_jabatan')->insert(['id_peg' => $id, 'unit_kerja' => $id === 'D' ? 'B' : 'A', 'status_jab' => 'Aktif']);
        }
        DB::table('tb_jabatan')->insert(['id_peg' => 'A', 'unit_kerja' => 'A', 'status_jab' => 'Aktif']);
        DB::table('tb_pendidikan')->insert([
            ['id_peg' => 'A', 'jenjang' => 'SMA'], ['id_peg' => 'A', 'jenjang' => ' s1 '],
            ['id_peg' => 'A', 'jenjang' => 'tidak dikenal'], ['id_peg' => 'B', 'jenjang' => null],
            ['id_peg' => 'C', 'jenjang' => 'tidak dikenal'], ['id_peg' => 'D', 'jenjang' => 'S3'],
            ['id_peg' => 'E', 'jenjang' => 'S2'],
        ]);
        $controller = app(DashboardController::class);
        $method = new \ReflectionMethod($controller, 'educationStats');
        $all = $method->invoke($controller, null);
        $this->assertSame(['labels' => ['S3', 'S1', 'Belum Input'], 'values' => [1, 1, 2]], $all);
        $this->assertSame(['labels' => ['S1', 'Belum Input'], 'values' => [1, 2]], $method->invoke($controller, 'A'));
        $this->assertSame(['labels' => ['S3'], 'values' => [1]], $method->invoke($controller, 'B'));
        $this->assertSame(['labels' => [], 'values' => []], $method->invoke($controller, 'C'));
        DB::table('tb_pendidikan')->insert(['id_peg' => 'A', 'jenjang' => 'S2']);
        $this->assertSame(['labels' => ['S2', 'Belum Input'], 'values' => [1, 2]], $method->invoke($controller, 'A'));
    }
}
