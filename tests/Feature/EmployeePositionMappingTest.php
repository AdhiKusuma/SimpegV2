<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\MutationController;
use App\Http\Controllers\ReportController;
use App\Models\Legacy\TbKantor;
use App\Models\Legacy\TbPegawai;
use App\Services\EmployeeAccessService;
use App\Services\ListFilterService;
use App\Support\EmployeePositionMapping;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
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
            $table->string('status_kepeg')->nullable();
        });
        Schema::create('tb_jabatan', function (Blueprint $table): void {
            $table->id('id_jab');
            $table->string('id_peg');
            $table->integer('kode_jabatan');
            $table->string('jabatan')->nullable();
            $table->string('unit_kerja');
            $table->string('status_jab');
            $table->date('tmt_jabatan')->nullable();
        });
        Schema::create('tb_kantor', function (Blueprint $table): void {
            $table->string('kode_kantor_detail')->primary();
            $table->string('kode_cabang');
            $table->string('level')->nullable();
            $table->string('nama_kantor')->nullable();
        });
        Schema::create('tb_master_jabatan', function (Blueprint $table): void {
            $table->integer('kode_jabatan')->primary();
            $table->string('nama_jabatan');
            $table->string('nama_unit_kerja');
            $table->string('lingkup');
            $table->string('level')->nullable();
            $table->string('group_jabatan')->nullable();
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

    public function test_position_overview_matches_filtered_list_and_respects_office_access(): void
    {
        Schema::table('tb_pegawai', function (Blueprint $table): void {
            foreach (['nama', 'tempat_lhr', 'tgl_lhr', 'tmt_kerja', 'telp', 'foto', 'jk'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::table('tb_mutasi', function (Blueprint $table): void {
            $table->string('jns_mutasi')->nullable();
            $table->string('tgl_mutasi')->nullable();
        });
        DB::connection()->getPdo()->sqliteCreateFunction('YEAR', fn ($date) => $date ? substr($date, 0, 4) : null);
        $this->travelTo(\Carbon\Carbon::parse('2026-12-22 10:00:00'));
        DB::table('tb_pegawai')->where('id_peg', '131-057')->update(['nama' => 'Pegawai Uji', 'status_kepeg' => 'Tetap', 'tmt_kerja' => '2020-10-22']);
        DB::table('tb_jabatan')->where('id_peg', '131-057')->update(['tmt_jabatan' => '2023-11-22']);

        $props = function (array $filters, string $office): array {
            $request = Request::create('/pegawai', 'GET', $filters);
            $request->headers->set('X-Inertia', 'true');
            $request->setLaravelSession(app('session')->driver());
            $request->session()->put(['hak_akses' => 'kepala', 'kode_kantor' => $office]);

            return app(EmployeeController::class)->index($request)->toResponse($request)->getData(true)['props'];
        };

        $overview = $props([], '021000');
        $this->assertSame([[
            'label' => 'Staf Administrasi dan Legal Kredit', 'total' => 1, 'tag' => 'Fungsi Bisnis',
            'scope_status' => 'Cabang / Kas | Tetap', 'office_summary' => '1 cabang · 1 kantor',
        ]], $overview['positionCards']);
        $this->assertSame(1, $overview['overviewCards'][0]['value']);
        $selected = $props(['jabatan' => 'Staf Administrasi dan Legal Kredit'], '021000');
        $this->assertSame(1, $selected['employees']['total']);
        $this->assertSame('131-057', $selected['employees']['data'][0]['id_peg']);
        $this->assertSame('6 tahun 2 bulan', $selected['employees']['data'][0]['masa_kerja']);
        $this->assertSame('3 tahun 1 bulan', $selected['employees']['data'][0]['masa_jabatan']);
        $this->assertSame('22-11-2023', $selected['employees']['data'][0]['tmt_jabatan']);
        $restricted = $props([], '999000');
        $this->assertSame([], $restricted['positionCards']);
        $this->assertSame(0, $restricted['overviewCards'][0]['value']);
    }

    public function test_employee_tenure_does_not_invent_missing_or_future_service(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-22 10:00:00'));
        $method = new \ReflectionMethod(EmployeeController::class, 'elapsedEmploymentTime');
        $controller = app(EmployeeController::class);
        foreach ([null, '', '0000-00-00', 'not-a-date', '0001-01-01'] as $date) {
            $this->assertSame('-', $method->invoke($controller, $date));
        }
        $this->assertSame('Belum dimulai', $method->invoke($controller, '2027-01-01'));
        $this->assertSame('0 tahun 0 bulan', $method->invoke($controller, '2026-12-22'));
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

    public function test_position_options_are_available_without_selecting_a_division(): void
    {
        $controller = app(EmployeeController::class);
        $query = (new \ReflectionMethod($controller, 'baseQuery'))->invoke($controller, 'active');
        $options = new \ReflectionMethod($controller, 'employeeFilterOptions');

        $all = $options->invoke($controller, clone $query);
        $this->assertContains('Staf Administrasi dan Legal Kredit', $all['positions']->pluck('value')->all());
        $this->assertCount(2, $all['positions']);

        $division = $options->invoke($controller, clone $query, 'division:Kantor Cabang');
        $this->assertSame(['Staf Administrasi dan Legal Kredit'], $division['positions']->pluck('value')->all());

        $cleared = $options->invoke($controller, clone $query, '');
        $this->assertSame($all['positions']->all(), $cleared['positions']->all());
    }

    public function test_regional_division_filter_recognizes_legacy_offices_with_no_level(): void
    {
        DB::table('tb_kantor')->insert([
            'kode_kantor_detail' => '000001', 'kode_cabang' => '000',
            'nama_kantor' => 'Kantor Wilayah Semarang', 'level' => null,
        ]);
        DB::table('tb_jabatan')->update([
            'unit_kerja' => '000001', 'jabatan' => 'Kepala Kantor Wilayah',
        ]);
        DB::table('tb_master_jabatan')->insert([
            'kode_jabatan' => 200, 'nama_jabatan' => 'Kepala Kantor Wilayah',
            'nama_unit_kerja' => 'Area Kantor Wilayah', 'lingkup' => 'KANWIL',
        ]);

        $controller = app(EmployeeController::class);
        $base = new \ReflectionMethod($controller, 'baseQuery');
        $filter = new \ReflectionMethod($controller, 'applyDivisionFilter');
        $query = $base->invoke($controller, 'active');
        $filter->invoke($controller, $query, 'division:Area Kantor Wilayah');
        $this->assertSame(['131-057'], $query->pluck('p.id_peg')->all());

        // The same division must work when a regional office is selected.
        $query = $base->invoke($controller, 'active')->where('j.unit_kerja', '000001');
        $filter->invoke($controller, $query, 'division:Area Kantor Wilayah', ['KANWIL']);
        $this->assertSame(1, $query->count());

        // A central assignment must not leak into the regional division.
        DB::table('tb_jabatan')->update(['unit_kerja' => '000000']);
        DB::table('tb_kantor')->insert([
            'kode_kantor_detail' => '000000', 'kode_cabang' => '000',
            'nama_kantor' => 'Kantor Pusat', 'level' => 'KP',
        ]);
        $query = $base->invoke($controller, 'active');
        $filter->invoke($controller, $query, 'division:Area Kantor Wilayah');
        $this->assertSame(0, $query->count());
    }

    private function filterRequest(array $filters = []): Request
    {
        $request = Request::create('/bahasa', 'GET', $filters);
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put('hak_akses', 'admin');

        return $request;
    }

    public function test_shared_filters_use_the_correct_division_for_colliding_codes(): void
    {
        $service = app(ListFilterService::class);
        $query = TbPegawai::query()->from('tb_pegawai as bahasa');
        $fields = $service->apply($this->filterRequest(['divisi' => 'Kantor Cabang']), $query, 'bahasa');
        $this->assertSame(['131-057'], $query->pluck('bahasa.id_peg')->all());
        $this->assertSame(['Kantor Cabang'], collect(collect($fields)->firstWhere('name', 'divisi')['options'])->pluck('value')->all());

        $query = TbPegawai::query()->from('tb_pegawai as bahasa');
        $service->apply($this->filterRequest(['divisi' => 'Satuan Kerja Kepatuhan']), $query, 'bahasa', false);
        $this->assertSame(0, $query->count());
    }

    public function test_legacy_office_code_matches_only_its_head_office_not_other_units(): void
    {
        DB::table('tb_jabatan')->update(['unit_kerja' => '021']);
        DB::table('tb_pegawai')->insert(['id_peg' => 'OTHER', 'status_aktif' => 1]);
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '021001', 'kode_cabang' => '021', 'level' => 'KK']);
        DB::table('tb_jabatan')->insert(['id_peg' => 'OTHER', 'kode_jabatan' => 74, 'jabatan' => 'Staf Administrasi dan Legal Kredit', 'unit_kerja' => '021001', 'status_jab' => 'Aktif']);
        $controller = app(EmployeeController::class);
        $query = (new \ReflectionMethod($controller, 'baseQuery'))->invoke($controller, 'active');
        $office = TbKantor::query()->find('021000');
        $codes = (new \ReflectionMethod($controller, 'officeCodesForFilter'))->invoke($controller, $office);
        $this->assertSame(['131-057'], $query->whereIn('j.unit_kerja', $codes)->pluck('p.id_peg')->all());
        $this->assertSame(['000001'], EmployeePositionMapping::officeCodes('000001'));

        $query = TbPegawai::query()->from('tb_pegawai as bahasa');
        app(ListFilterService::class)->apply($this->filterRequest(['kantor' => '021000', 'divisi' => 'Kantor Cabang']), $query, 'bahasa', false);
        $this->assertSame(['131-057'], $query->pluck('bahasa.id_peg')->all());
    }

    public function test_shared_filter_preserves_the_base_employee_access_scope(): void
    {
        $query = TbPegawai::query()->from('tb_pegawai as bahasa')->where('bahasa.id_peg', 'NO_ACCESS');
        app(ListFilterService::class)->apply($this->filterRequest(['divisi' => 'Kantor Cabang']), $query, 'bahasa', false);
        $this->assertSame(0, $query->count());
    }

    public function test_division_mapping_is_consistent_across_shared_filter_resources(): void
    {
        foreach (['family' => 'f', 'bahasa' => 'bahasa', 'latihan' => 'latihan', 'dp3' => 'dp3', 'pangkat' => 'pangkat', 'penghargaan' => 'penghargaan', 'penugasan' => 'penugasan', 'seminar' => 'seminar', 'cuti' => 'cuti', 'pendidikan' => 'edu', 'sertifikasi' => 's', 'diklat' => 'd', 'jabatan' => 'j'] as $resource => $alias) {
            $query = TbPegawai::query()->from('tb_pegawai as '.$alias);
            app(ListFilterService::class)->apply($this->filterRequest(['divisi' => 'Kantor Cabang']), $query, $resource, false);
            $this->assertSame(1, $query->count(), $resource);
        }
    }

    public function test_division_filter_does_not_expand_a_heads_office_access(): void
    {
        DB::table('tb_pegawai')->insert(['id_peg' => 'OUTSIDE', 'status_aktif' => 1]);
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '022000', 'kode_cabang' => '022', 'level' => 'KC']);
        DB::table('tb_jabatan')->insert(['id_peg' => 'OUTSIDE', 'kode_jabatan' => 120, 'jabatan' => 'Staf Administrasi dan Legal Kredit', 'unit_kerja' => '022000', 'status_jab' => 'Aktif']);
        $request = $this->filterRequest(['kantor' => '022000', 'divisi' => 'Kantor Cabang']);
        $request->session()->put(['hak_akses' => 'kepala', 'kode_kantor' => '021000']);
        $query = TbPegawai::query()->from('tb_pegawai as bahasa');
        app(EmployeeAccessService::class)->applyToEmployeeQuery($query, $request, 'bahasa.id_peg');
        $fields = app(ListFilterService::class)->apply($request, $query, 'bahasa');
        $this->assertSame(0, $query->count());
        $this->assertSame(['021000'], collect(collect($fields)->firstWhere('name', 'kantor')['options'])->pluck('value')->all());
    }

    public function test_mutation_division_options_and_results_use_the_same_mapping(): void
    {
        DB::table('tb_mutasi')->insert(['id_peg' => '131-057']);
        $controller = app(MutationController::class);
        $request = $this->filterRequest();
        $options = (new \ReflectionMethod($controller, 'mutationFilterOptions'))->invoke($controller, $request, '', 'division:Kantor Cabang');
        $this->assertSame(['division:Kantor Cabang'], $options['divisions']->pluck('value')->all());
        $this->assertSame(['Staf Administrasi dan Legal Kredit'], $options['positions']->pluck('value')->all());
        $filter = new \ReflectionMethod($controller, 'filteredMutationQuery');
        $this->assertSame(1, $filter->invoke($controller, $request, '', '', '', 'division:Kantor Cabang')->count());
        $this->assertSame(0, $filter->invoke($controller, $request, '', '', '', 'division:Satuan Kerja Kepatuhan')->count());
        DB::table('tb_jabatan')->update(['status_jab' => 'Non']);
        $this->assertSame(1, $filter->invoke($controller, $request, '', '', '', 'division:Kantor Cabang', 'Staf Administrasi dan Legal Kredit')->count());
    }

    public function test_formation_uses_regional_scope_for_legacy_regional_offices(): void
    {
        Schema::create('tb_ref_jabatan', function (Blueprint $table): void {
            $table->integer('kode_jabatan');
            $table->string('jabatan');
            $table->string('lingkup');
            $table->integer('kuota');
        });
        DB::table('tb_ref_jabatan')->insert([
            ['kode_jabatan' => 74, 'jabatan' => 'Kepala Kantor Wilayah', 'lingkup' => 'KANWIL', 'kuota' => 1],
            ['kode_jabatan' => 75, 'jabatan' => 'Kepala Cabang', 'lingkup' => 'KC', 'kuota' => 1],
        ]);
        DB::table('tb_kantor')->insert(['kode_kantor_detail' => '000001', 'kode_cabang' => '000', 'level' => null, 'nama_kantor' => 'Kantor Wilayah Semarang']);
        DB::table('tb_jabatan')->update(['unit_kerja' => '000001', 'jabatan' => 'Kepala Kantor Wilayah']);
        $rows = (new \ReflectionMethod(ReportController::class, 'formationRows'))->invoke(app(ReportController::class), '000001');
        $this->assertCount(1, $rows);
        $this->assertSame('Kepala Kantor Wilayah', $rows[0]['nama_jabatan']);
        $this->assertSame(1, $rows[0]['terisi']);
    }
}
