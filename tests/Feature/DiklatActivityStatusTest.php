<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DiklatActivityStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('YEAR', fn ($value) => $value ? (int) substr($value, 0, 4) : null);
        DB::connection()->getPdo()->sqliteCreateFunction('MONTH', fn ($value) => $value ? (int) substr($value, 5, 2) : null);
        Schema::create('tb_config', fn (Blueprint $t) => $t->id());
        Schema::create('tb_user', function (Blueprint $t): void {
            $t->string('id_user')->primary();
            $t->string('nama_user')->nullable();
            $t->string('hak_akses');
            $t->string('id_pegawai')->nullable();
            $t->string('status_aktif')->default('Y');
        });
        Schema::create('tb_ref_pengembangan', function (Blueprint $t): void {
            $t->string('kode_sandi')->primary();
            $t->string('kategori');
        });
        Schema::create('tb_ref_pelaksana', function (Blueprint $t): void {
            $t->string('kode_pihak')->primary();
            $t->string('nama_pihak');
        });
        Schema::create('tb_biaya_pendidikan', function (Blueprint $t): void {
            $t->id('biaya_id');
            $t->string('kode_pengembangan')->nullable();
            $t->string('kode_pihak')->nullable();
            $t->string('pengembangan_sdm');
            $t->string('pihak_pelaksana');
            $t->string('waktu_pelaksanaan')->nullable();
            $t->date('tgl_pengembangan_sdm')->nullable();
            $t->integer('jumlah_sdm')->default(0);
            $t->integer('total_biaya')->default(0);
            $t->timestamps();
        });
        Schema::create('tb_diklat', function (Blueprint $t): void {
            $t->id('id_diklat');
            $t->integer('diklat_id')->nullable();
            $t->string('id_peg');
            $t->string('diklat');
            $t->string('penyelenggara');
            $t->date('date_reg')->nullable();
            $t->integer('biaya')->nullable();
            $t->integer('biaya_per_peserta')->nullable();
        });
        DB::table('tb_user')->insert(['id_user' => 'status-admin', 'hak_akses' => 'admin']);
        $this->travelTo(Carbon::parse('2026-12-26 10:00:00', 'Asia/Jakarta'));
    }

    private function activity(int $id, ?string $date, bool $participant = false): void
    {
        DB::table('tb_biaya_pendidikan')->insert(['biaya_id' => $id, 'pengembangan_sdm' => 'Kegiatan '.$id, 'pihak_pelaksana' => 'Lembaga', 'tgl_pengembangan_sdm' => $date]);
        if ($participant) {
            DB::table('tb_diklat')->insert(['diklat_id' => $id, 'id_peg' => 'P1', 'diklat' => 'Kegiatan '.$id, 'penyelenggara' => 'Lembaga', 'date_reg' => $date, 'biaya' => 100]);
        }
    }

    private function page(string $query = '')
    {
        return $this->withSession(['id_user' => 'status-admin', 'hak_akses' => 'admin'])->get('/biaya-pendidikan'.$query)->assertOk();
    }

    public function test_three_statuses_use_participants_and_training_date_without_duplicate_events(): void
    {
        $this->activity(1, '2026-12-27');
        $this->activity(2, '2026-12-27', true);
        $this->activity(3, '2026-12-25', true);
        $this->activity(4, '2026-12-25');
        $this->activity(5, '2026-12-26', true);
        $this->page()->assertInertia(fn ($p) => $p->component('BiayaPendidikan/Index')
            ->where('plannedItems.total', 2)->where('plannedItems.data.0.status', 'Rencana')
            ->where('progressItems.total', 2)->where('progressItems.data.0.status_key', 'on_progress')
            ->where('realizedItems.total', 1)->where('realizedItems.data.0.status', 'Sudah Terealisasi')
            ->where('summaryCards.1.value', 2)->where('summaryCards.2.value', 1));
        $this->page('?search=Kegiatan%202')->assertInertia(fn ($p) => $p->where('progressItems.total', 1)->where('plannedItems.total', 0)->where('realizedItems.total', 0));
    }

    public function test_participant_changes_and_midnight_wib_recompute_status_without_scheduler(): void
    {
        $this->activity(1, '2026-12-26');
        $this->page()->assertInertia(fn ($p) => $p->where('plannedItems.total', 1));
        DB::table('tb_diklat')->insert(['diklat_id' => 1, 'id_peg' => 'P1', 'diklat' => 'Kegiatan 1', 'penyelenggara' => 'Lembaga', 'date_reg' => '2026-12-26']);
        $this->page()->assertInertia(fn ($p) => $p->where('progressItems.total', 1)->where('plannedItems.total', 0));
        DB::table('tb_diklat')->delete();
        $this->page()->assertInertia(fn ($p) => $p->where('plannedItems.total', 1)->where('progressItems.total', 0));
        $this->travelTo(Carbon::parse('2026-12-26 17:00:00', 'UTC'));
        $this->page()->assertInertia(fn ($p) => $p->where('realizedItems.total', 0)->where('plannedItems.total', 1));
        DB::table('tb_diklat')->insert(['diklat_id' => 1, 'id_peg' => 'P1', 'diklat' => 'Kegiatan 1', 'penyelenggara' => 'Lembaga', 'date_reg' => '2026-12-26']);
        $this->page()->assertInertia(fn ($p) => $p->where('realizedItems.total', 1)->where('plannedItems.total', 0));
        $this->assertDatabaseCount('tb_biaya_pendidikan', 1);
    }

    public function test_legacy_participants_and_missing_dates_follow_same_rules_and_progress_paginates(): void
    {
        $this->activity(1, null);
        $this->activity(2, null, true);
        DB::table('tb_diklat')->insert(['id_peg' => 'P2', 'diklat' => 'Historis', 'penyelenggara' => 'Lembaga', 'date_reg' => '2026-01-01']);
        $this->activity(3, '2026-12-28', true);
        $this->page('?per_page=1&progress_page=2')->assertInertia(fn ($p) => $p->where('plannedItems.total', 1)
            ->where('progressItems.total', 2)->where('progressItems.current_page', 2)->has('progressItems.data', 1)
            ->where('realizedItems.total', 1)->where('realizedItems.data.0.is_legacy', true));
    }
}
