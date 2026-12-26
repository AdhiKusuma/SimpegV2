<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeMultiSearchTest extends TestCase
{
    private array $admin = ['id_user' => 'search-admin', 'hak_akses' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'services.credit.enabled' => false]);
        DB::purge('sqlite');
        $this->travelTo(Carbon::parse('2026-12-26 10:00:00', 'Asia/Jakarta'));
        Schema::create('tb_config', fn (Blueprint $t) => $t->id());
        Schema::create('tb_user', function (Blueprint $t): void {
            $t->string('id_user')->primary();
            $t->string('nama_user')->nullable();
            $t->string('hak_akses');
            $t->string('id_pegawai')->nullable();
            $t->string('status_aktif')->default('Y');
        });
        Schema::create('tb_pegawai', function (Blueprint $t): void {
            $t->string('id_peg')->primary();
            $t->string('nama');
            $t->string('nik')->nullable();
            $t->string('status_kepeg')->nullable();
            $t->integer('status_aktif')->default(1);
            $t->date('tgl_lhr')->nullable();
            $t->date('tmt_kerja')->nullable();
        });
        Schema::create('tb_jabatan', function (Blueprint $t): void {
            $t->id('id_jab');
            $t->string('id_peg');
            $t->string('jabatan')->nullable();
            $t->string('status_jab');
            $t->string('unit_kerja');
            $t->string('kode_jabatan')->nullable();
        });
        Schema::create('tb_kantor', function (Blueprint $t): void {
            $t->string('kode_kantor_detail')->primary();
            $t->string('kode_cabang');
            $t->string('nama_kantor');
            $t->string('level');
        });
        Schema::create('tb_master_jabatan', function (Blueprint $t): void {
            $t->string('kode_jabatan')->primary();
            $t->string('nama_jabatan');
            $t->string('nama_unit_kerja');
            $t->string('lingkup');
        });
        Schema::create('tb_pendidikan', function (Blueprint $t): void {
            $t->id('id_pendidikan');
            $t->string('id_peg');
            $t->string('jenjang');
        });
        Schema::create('tb_sertifikasi', function (Blueprint $t): void {
            $t->id('id_sertif');
            $t->string('id_peg');
            $t->string('sertifikasi');
            $t->date('tgl_sertifikat')->nullable();
        });
        Schema::create('tb_hukuman', function (Blueprint $t): void {
            $t->id('id_hukum');
            $t->string('id_peg');
            $t->date('tgl_sk')->nullable();
            $t->date('tgl_pulih')->nullable();
        });
        Schema::create('tb_suamiistri', function (Blueprint $t): void {
            $t->id();
            $t->string('id_peg');
            $t->string('nama');
            $t->string('status_hub')->nullable();
            $t->string('nik')->nullable();
        });
        DB::table('tb_user')->insert(['id_user' => 'search-admin', 'hak_akses' => 'admin']);
        DB::table('tb_kantor')->insert([
            ['kode_kantor_detail' => '000000', 'kode_cabang' => '000', 'nama_kantor' => 'Kantor Pusat', 'level' => 'KP'],
            ['kode_kantor_detail' => '001000', 'kode_cabang' => '001', 'nama_kantor' => 'Cabang Satu', 'level' => 'KC'],
        ]);
        DB::table('tb_master_jabatan')->insert(['kode_jabatan' => 'SKAI', 'nama_jabatan' => 'Kepala SKAI', 'nama_unit_kerja' => 'Audit Internal', 'lingkup' => 'KP']);
        foreach ([['E1', 'Sholeh', '111', '1980-02-08', '2019-11-04', 'Tetap', '000000', 'Kepala SKAI'], ['E2', 'Budi', '222', '1970-01-01', '2025-01-01', 'Kontrak', '001000', 'Teller'], ['E3', 'Aris', '333', '1990-06-01', '2020-01-01', 'Tetap', '000000', 'Staf']] as [$id, $name, $nik, $dob, $start, $status, $office, $job]) {
            DB::table('tb_pegawai')->insert(['id_peg' => $id, 'nama' => $name, 'nik' => $nik, 'tgl_lhr' => $dob, 'tmt_kerja' => $start, 'status_kepeg' => $status]);
            DB::table('tb_jabatan')->insert(['id_peg' => $id, 'jabatan' => $job, 'unit_kerja' => $office, 'status_jab' => 'Aktif']);
        }
        DB::table('tb_pendidikan')->insert([['id_peg' => 'E1', 'jenjang' => 'S2'], ['id_peg' => 'E1', 'jenjang' => 'S1'], ['id_peg' => 'E2', 'jenjang' => 'SMA']]);
        DB::table('tb_sertifikasi')->insert(['id_peg' => 'E1', 'sertifikasi' => 'Sertifikasi OJK LSP', 'tgl_sertifikat' => '2026-01-01']);
        DB::table('tb_hukuman')->insert([['id_peg' => 'E1', 'tgl_sk' => '2025-01-01', 'tgl_pulih' => '2025-12-31'], ['id_peg' => 'E2', 'tgl_sk' => '2026-01-01', 'tgl_pulih' => null]]);
        Http::preventStrayRequests();
    }

    public function test_combines_criteria_with_and_and_uses_highest_education_without_duplicate_rows(): void
    {
        $filters = ['view' => 'advanced', 'name' => 'Sholeh', 'identity' => '111', 'unit_category' => 'Kantor Pusat', 'office_code' => '000000', 'position' => 'Kepala SKAI', 'status' => 'Tetap', 'age' => '40_49', 'tenure' => '5', 'education' => 'S2', 'certification' => 'ojk_lsp', 'discipline' => 'none'];
        $this->withSession($this->admin)->get('/pegawai?'.http_build_query($filters))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Employees/MultiSearch')->where('employees.total', 1)
                ->where('employees.data.0.id_peg', 'E1')->where('employees.data.0.education', 'S2')->where('employees.data.0.division', 'Audit Internal')
                ->where('employees.data.0.training_hours', null)->where('summary.total', 3)->where('summary.matched', 1)->where('summary.certified', 1)->where('summary.clear', 1)
                ->where('trainingHoursAvailable', false));
        $filters['name'] = 'Budi';
        $this->withSession($this->admin)->get('/pegawai?'.http_build_query($filters))->assertOk()->assertInertia(fn ($p) => $p->where('employees.total', 0));
        $this->withSession($this->admin)->get('/pegawai?view=advanced&education=S1')->assertOk()->assertInertia(fn ($p) => $p->where('employees.total', 0));
    }

    public function test_pagination_and_latest_active_job_produce_one_employee_per_row(): void
    {
        DB::table('tb_jabatan')->insert(['id_peg' => 'E1', 'jabatan' => 'Staf Baru', 'unit_kerja' => '000000', 'status_jab' => 'Aktif']);
        $this->withSession($this->admin)->get('/pegawai?view=advanced')->assertOk()->assertInertia(fn ($p) => $p->where('employees.total', 3)->where('summary.total', 3));
        $this->withSession($this->admin)->get('/pegawai?view=advanced&position=Kepala%20SKAI')->assertOk()->assertInertia(fn ($p) => $p->where('employees.total', 0));
        $this->withSession($this->admin)->get('/pegawai?view=advanced&discipline=has')->assertOk()->assertInertia(fn ($p) => $p->where('employees.data.0.id_peg', 'E2')->where('employees.total', 1));
    }

    public function test_head_scope_applies_to_options_counts_export_family_and_credit(): void
    {
        $head = ['id_user' => 'search-head', 'hak_akses' => 'kepala', 'kode_kantor' => '000000'];
        $this->withSession($head)->get('/pegawai?view=advanced')->assertOk()->assertInertia(fn ($p) => $p->where('summary.total', 2)->where('employees.total', 2)->has('options.offices', 1));
        $this->withSession($head)->get('/pegawai?view=advanced&office_code=001000')->assertOk()->assertInertia(fn ($p) => $p->where('employees.total', 0));
        $this->withSession($head)->getJson('/pegawai/pencarian/E2/preview')->assertNotFound();
        $this->withSession($head)->getJson('/pegawai/pencarian/E2/credit')->assertNotFound();
        $this->withSession($head)->get('/pegawai/pencarian/export?office_code=001000')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringNotContainsString('Budi', $this->exportXml($head, ''));
        $this->assertStringContainsString('Sholeh', $this->exportXml($head, ''));
    }

    public function test_family_preview_uses_existing_records_and_keeps_unknown_kinship_empty(): void
    {
        DB::table('tb_suamiistri')->insert(['id_peg' => 'E1', 'nama' => 'Rina', 'status_hub' => 'Istri', 'nik' => '999']);
        $this->withSession($this->admin)->getJson('/pegawai/pencarian/E1/preview')->assertOk()->assertJsonPath('family.0.nama', 'Rina')->assertJsonPath('family.0.relationship', 'Istri')->assertJsonPath('kinship', [])->assertHeader('Cache-Control', 'no-store, private');
        $xml = $this->exportXml($this->admin, '?name=Sholeh');
        $this->assertStringContainsString('Sholeh', $xml);
        $this->assertStringNotContainsString('Budi', $xml);
    }

    private function exportXml(array $session, string $query): string
    {
        $response = $this->withSession($session)->get('/pegawai/pencarian/export'.$query)->assertOk()->assertDownload();
        $path = tempnam(sys_get_temp_dir(), 'employee-search-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($path));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            return $xml;
        } finally {
            unlink($path);
        }
    }

    public function test_active_sanctions_include_unset_legacy_recovery_dates_and_exclude_future_sanctions(): void
    {
        DB::table('tb_hukuman')->insert([
            ['id_peg' => 'E1', 'tgl_sk' => '2026-12-01', 'tgl_pulih' => '0000-00-00'],
            ['id_peg' => 'E3', 'tgl_sk' => '2027-01-01', 'tgl_pulih' => null],
        ]);
        $this->withSession($this->admin)->get('/pegawai?view=advanced&discipline=has')->assertOk()
            ->assertInertia(fn ($p) => $p->where('employees.total', 2)->where('summary.clear', 0));
        $this->withSession($this->admin)->get('/pegawai?view=advanced&discipline=none')->assertOk()
            ->assertInertia(fn ($p) => $p->where('employees.total', 1)->where('employees.data.0.id_peg', 'E3'));
    }

    public function test_invalid_filters_and_unauthorized_users_are_rejected(): void
    {
        $this->withSession($this->admin)->getJson('/pegawai?view=advanced&age=invalid')->assertUnprocessable();
        $this->withSession(['id_user' => 'ordinary', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])->get('/pegawai?view=advanced')->assertForbidden();
        $this->get('/pegawai/pencarian/export')->assertForbidden();
        $this->getJson('/pegawai/pencarian/E1/preview')->assertForbidden();
    }
}
