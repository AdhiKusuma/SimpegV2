<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DashboardDataConsistencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('MONTH', fn ($date) => (int) substr($date, 5, 2));
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->primary();
            $table->integer('status_aktif');
            $table->string('jk')->nullable();
            $table->date('tmt_kerja')->nullable();
        });
        Schema::create('tb_jabatan', function (Blueprint $table): void {
            $table->string('id_peg');
            $table->string('unit_kerja');
            $table->string('status_jab');
        });
        Schema::create('tb_hukuman', function (Blueprint $table): void {
            $table->id('id_hukum');
            $table->string('id_peg');
            $table->date('tgl_sk');
        });
        Schema::create('tb_mutasi', function (Blueprint $table): void {
            $table->string('id_peg');
            $table->string('jns_mutasi');
            $table->date('tmt');
        });
    }

    private function chart(string $method, mixed ...$args): array
    {
        $controller = app(DashboardController::class);

        return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
    }

    public function test_gender_includes_english_values_and_unknowns_without_counting_duplicate_jobs(): void
    {
        foreach (['Laki-Laki', ' Male ', 'Perempuan', 'Female', null, 'tidak dikenal'] as $index => $gender) {
            DB::table('tb_pegawai')->insert(['id_peg' => (string) $index, 'status_aktif' => 1, 'jk' => $gender]);
            DB::table('tb_jabatan')->insert(['id_peg' => (string) $index, 'unit_kerja' => 'A', 'status_jab' => 'Aktif']);
        }
        DB::table('tb_jabatan')->insert(['id_peg' => '1', 'unit_kerja' => 'A', 'status_jab' => 'Aktif']);
        $this->assertSame(['labels' => ['Laki-laki', 'Perempuan', 'Belum diketahui'], 'values' => [2, 2, 2], 'total' => 6], $this->chart('genderStats', null));
        $this->assertSame(0, $this->chart('genderStats', 'B')['total']);
    }

    public function test_violation_events_include_inactive_employees_in_consolidation_and_do_not_multiply_with_jobs(): void
    {
        DB::table('tb_hukuman')->insert([
            ['id_peg' => 'A', 'tgl_sk' => '2026-01-01'],
            ['id_peg' => 'A', 'tgl_sk' => '2026-01-02'],
            ['id_peg' => 'B', 'tgl_sk' => '2026-02-01'],
            ['id_peg' => 'A', 'tgl_sk' => '2025-01-01'],
        ]);
        DB::table('tb_jabatan')->insert([
            ['id_peg' => 'A', 'unit_kerja' => 'A', 'status_jab' => 'Aktif'],
            ['id_peg' => 'A', 'unit_kerja' => 'A', 'status_jab' => 'Aktif'],
            ['id_peg' => 'B', 'unit_kerja' => 'A', 'status_jab' => 'Non'],
        ]);
        $this->assertSame([2, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0], $this->chart('violationTrend', null, 2026)['values']);
        $this->assertSame(2, array_sum($this->chart('violationTrend', 'A', 2026)['values']));
        $this->assertSame(0, array_sum($this->chart('violationTrend', 'B', 2026)['values']));
    }

    public function test_employee_trend_only_counts_departures_from_exit_records(): void
    {
        DB::table('tb_pegawai')->insert([
            ['id_peg' => 'A', 'status_aktif' => 1, 'tmt_kerja' => '2026-01-01'],
            ['id_peg' => 'B', 'status_aktif' => 3, 'tmt_kerja' => '2025-01-01'],
            ['id_peg' => 'C', 'status_aktif' => 0, 'tmt_kerja' => '2026-01-01'],
        ]);
        DB::table('tb_mutasi')->insert([
            ['id_peg' => 'A', 'jns_mutasi' => 'Pindah Kantor', 'tmt' => '2026-02-01'],
            ['id_peg' => 'B', 'jns_mutasi' => 'Pensiun', 'tmt' => '2026-03-01'],
        ]);
        $trend = $this->chart('employeeTrendData', null, 2026);
        $this->assertSame(1, array_sum($trend['incoming']));
        $this->assertSame(1, array_sum($trend['outgoing']));
        $this->assertSame(0, $trend['outgoing'][1]);
        $this->assertSame(1, $trend['outgoing'][2]);
        $this->assertSame(2, $trend['active'][0]);
        $this->assertSame(1, $trend['active'][2]);
        $this->assertSame(1, $trend['inactive'][2]);
    }
}
