<?php

namespace Tests\Feature;

use App\Services\DiklatDashboardService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DiklatDashboardTest extends TestCase
{
    private function participant(array $changes = []): object
    {
        return (object) array_replace(['id_diklat' => 1, 'id_peg' => 'A', 'diklat_id' => null, 'diklat' => 'Audit', 'penyelenggara' => 'Lembaga', 'date_reg' => '2026-02-01', 'biaya' => 100, 'biaya_per_peserta' => null], $changes);
    }

    private function master(array $changes = []): object
    {
        return (object) array_replace(['biaya_id' => 1, 'pengembangan_sdm' => 'Audit', 'pihak_pelaksana' => 'Lembaga', 'tgl_pengembangan_sdm' => '2026-02-01', 'kode_pengembangan' => '109', 'total_biaya' => 500], $changes);
    }

    public function test_deduplicates_events_and_people_but_counts_each_participation_and_prefers_explicit_cost(): void
    {
        $data = app(DiklatDashboardService::class)->summarize(collect([
            $this->participant(),
            $this->participant(['id_diklat' => 2, 'id_peg' => 'B', 'diklat_id' => 1, 'biaya_per_peserta' => 0]),
            $this->participant(['id_diklat' => 3, 'date_reg' => '2026-05-01', 'biaya_per_peserta' => 250]),
        ]), collect([$this->master()]), collect(['109' => 'Audit']), 2026, true);
        $this->assertSame(2, $data['totals']['activities']);
        $this->assertSame(3, $data['totals']['participations']);
        $this->assertSame(2, $data['totals']['employees']);
        $this->assertSame(350, $data['totals']['cost']);
        $this->assertSame(500, $data['totals']['budget']);
        $this->assertSame(100, $data['quarters'][0]['cost']);
        $this->assertSame(250, $data['quarters'][1]['cost']);
        $this->assertNull($data['quarters'][2]['cost']);
        $this->assertSame(1, $data['coverage']['unlinked']);
    }

    public function test_does_not_guess_categories_or_dates_or_replace_missing_costs_with_zero(): void
    {
        $data = app(DiklatDashboardService::class)->summarize(collect([
            $this->participant(['date_reg' => '0000-00-00', 'biaya' => null]),
        ]), collect([$this->master()]), collect(['109' => 'Audit']), 2026, false);
        $this->assertNull($data['totals']['cost']);
        $this->assertNull($data['totals']['budget']);
        $this->assertSame(0, $data['totals']['activities']);
        $this->assertSame(1, $data['totals']['participations']);
        $this->assertSame(1, $data['coverage']['missing_dates']);
        $this->assertSame(1, $data['coverage']['unknown_costs']);
        $this->assertSame(1, $data['coverage']['unidentified']);
        $this->assertSame('Riwayat belum tertaut ke master', $data['categories'][0]['label']);
    }

    public function test_ambiguous_historical_match_is_kept_unlinked_and_empty_year_has_no_dummy_values(): void
    {
        $service = app(DiklatDashboardService::class);
        $data = $service->summarize(collect([$this->participant()]), collect([$this->master(), $this->master(['biaya_id' => 2])]), collect(), 2026, true);
        $this->assertSame(1, $data['coverage']['unlinked']);
        $empty = $service->summarize(collect(), collect([$this->master()]), collect(), 2027, true);
        $this->assertSame(0, $empty['totals']['activities']);
        $this->assertSame(0, $empty['totals']['participations']);
        $this->assertNull($empty['totals']['cost']);
        $this->assertNull($empty['totals']['budget']);
        $this->assertSame([], $empty['categories']);
    }

    public function test_office_scope_uses_exists_to_avoid_multiplying_records_and_hides_global_budget(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('tb_diklat', function (Blueprint $table): void {
            $table->integer('id_diklat'); $table->string('id_peg'); $table->integer('diklat_id')->nullable();
            $table->string('diklat'); $table->string('penyelenggara'); $table->string('date_reg')->nullable();
            $table->integer('biaya')->nullable(); $table->integer('biaya_per_peserta')->nullable(); $table->string('tahun');
        });
        Schema::create('tb_biaya_pendidikan', function (Blueprint $table): void {
            $table->integer('biaya_id'); $table->string('pengembangan_sdm'); $table->string('pihak_pelaksana');
            $table->string('tgl_pengembangan_sdm'); $table->string('kode_pengembangan'); $table->integer('total_biaya');
        });
        Schema::create('tb_ref_pengembangan', function (Blueprint $table): void { $table->string('kode_sandi'); $table->string('kategori'); });
        Schema::create('tb_jabatan', function (Blueprint $table): void { $table->string('id_peg'); $table->string('unit_kerja'); $table->string('status_jab'); });
        DB::table('tb_biaya_pendidikan')->insert((array) $this->master());
        foreach (['A', 'B'] as $index => $id) {
            DB::table('tb_diklat')->insert([...((array) $this->participant(['id_diklat' => $index + 1, 'id_peg' => $id])), 'tahun' => '2026']);
        }
        DB::table('tb_jabatan')->insert([
            ['id_peg' => 'A', 'unit_kerja' => '101000', 'status_jab' => 'Aktif'],
            ['id_peg' => 'A', 'unit_kerja' => '101000', 'status_jab' => 'Aktif'],
            ['id_peg' => 'B', 'unit_kerja' => '102000', 'status_jab' => 'Aktif'],
        ]);
        $data = app(DiklatDashboardService::class)->data(2026, '101');
        $this->assertSame(1, $data['totals']['participations']);
        $this->assertSame(100, $data['totals']['cost']);
        $this->assertNull($data['totals']['budget']);
        $this->assertFalse($data['coverage']['budget_visible']);
        $this->assertSame(0, app(DiklatDashboardService::class)->data(2026, '103')['totals']['participations']);
    }
}
