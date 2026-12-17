<?php

namespace Tests\Feature;

use App\Http\Controllers\PengangkatanController;
use App\Models\Legacy\TbAngkat;
use App\Services\AppointmentStatusService;
use App\Services\ImportPreviewService;
use App\Services\XlsxExportService;
use App\Services\XlsxImportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AppointmentStatusSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 17)->startOfDay());
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Storage::fake('local');
        Storage::fake('public');
        Schema::create('tb_pegawai', function (Blueprint $table): void {
            $table->string('id_peg')->primary();
            $table->string('status_kepeg')->nullable();
            $table->integer('status_aktif')->default(1);
            $table->date('tmt_kerja')->nullable();
        });
        Schema::create('tb_angkat', function (Blueprint $table): void {
            $table->increments('id_angkat');
            $table->string('id_peg');
            $table->string('id_peg_baru')->nullable();
            $table->string('jns_mutasi');
            $table->date('tgl_mutasi')->nullable();
            $table->date('tmt')->nullable();
            $table->date('tmt_selesai')->nullable();
            $table->string('no_mutasi')->nullable();
            $table->string('sk_mutasi')->nullable();
            $table->dateTime('date_reg')->nullable();
        });
        Schema::create('tb_recycle_bin', function (Blueprint $table): void {
            $table->increments('id_trash');
            $table->string('tabel_by');
            $table->text('data_json');
            $table->string('alasan');
            $table->string('created_by');
            $table->dateTime('created');
        });
        (require database_path('migrations/2026_12_17_150000_create_employee_appointment_statuses_table.php'))->up();
        DB::table('tb_pegawai')->insert(['id_peg' => '138-056', 'status_kepeg' => 'Outsourcing', 'status_aktif' => 1, 'tmt_kerja' => '2025-02-24']);
    }

    private function request(array $data = []): Request
    {
        $request = Request::create('/pengangkatan', 'POST', $data);
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put(['id_user' => 'admin-test', 'hak_akses' => 'admin']);

        return $request;
    }

    private function appointment(array $data = []): TbAngkat
    {
        return TbAngkat::query()->create(array_merge([
            'id_peg' => '138-056', 'id_peg_baru' => '138-056', 'jns_mutasi' => 'Kontrak',
            'tgl_mutasi' => '2026-12-16', 'tmt' => '2026-12-16', 'tmt_selesai' => '2027-12-16', 'no_mutasi' => 'SK-1',
        ], $data));
    }

    private function employeeStatus(): ?string
    {
        return DB::table('tb_pegawai')->where('id_peg', '138-056')->value('status_kepeg');
    }

    public function test_manual_create_syncs_status_without_changing_original_start_date_or_active_state(): void
    {
        DB::table('tb_pegawai')->update(['status_aktif' => 0]);
        app(PengangkatanController::class)->store($this->request([
            'id_peg' => '138-056', 'jns_mutasi' => 'Kontrak', 'tgl_mutasi' => '2026-12-16',
            'tmt' => '2026-12-16', 'tmt_selesai' => '2027-12-16', 'no_mutasi' => 'SK-1',
        ]));
        $this->assertSame('Kontrak', $this->employeeStatus());
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => '138-056', 'status_aktif' => 0, 'tmt_kerja' => '2025-02-24']);
        $this->assertDatabaseHas('employee_appointment_statuses', ['employee_id' => '138-056', 'original_status' => 'Outsourcing']);
    }

    public function test_future_appointment_waits_for_tmt_and_is_picked_up_by_scheduled_command(): void
    {
        $this->appointment(['tmt' => '2026-12-18']);
        app(AppointmentStatusService::class)->sync('138-056', true);
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->assertDatabaseCount('employee_appointment_statuses', 1);
        $this->travelTo(now()->addDay());
        $this->artisan('employees:sync-appointment-status', ['--tracked' => true, '--execute' => true])->assertSuccessful();
        $this->assertSame('Kontrak', $this->employeeStatus());
    }

    public function test_history_order_uses_tmt_instead_of_the_order_records_are_entered(): void
    {
        $this->appointment(['jns_mutasi' => 'Tetap', 'tmt' => '2026-12-16']);
        $this->appointment(['jns_mutasi' => 'Kontrak', 'tmt' => '2025-01-01']);
        app(AppointmentStatusService::class)->sync('138-056');
        $this->assertSame('Tetap', $this->employeeStatus());
        $this->assertFalse(app(AppointmentStatusService::class)->sync('138-056'));
    }

    public function test_editing_last_effective_appointment_to_the_future_restores_snapshot(): void
    {
        $record = $this->appointment();
        app(AppointmentStatusService::class)->sync('138-056');
        app(PengangkatanController::class)->update($this->request(['tmt' => '2027-01-01', 'tmt_selesai' => '2028-01-01']), $record->id_angkat);
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->assertDatabaseCount('employee_appointment_statuses', 1);
    }

    public function test_delete_falls_back_to_prior_appointment_then_original_status(): void
    {
        $first = $this->appointment(['tmt' => '2026-01-01']);
        app(AppointmentStatusService::class)->sync('138-056');
        $latest = $this->appointment(['jns_mutasi' => 'Tetap']);
        app(AppointmentStatusService::class)->sync('138-056');
        $controller = app(PengangkatanController::class);
        $controller->destroy($this->request(['reason' => 'Koreksi data']), $latest->id_angkat);
        $this->assertSame('Kontrak', $this->employeeStatus());
        $controller->destroy($this->request(['reason' => 'Koreksi data']), $first->id_angkat);
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->assertDatabaseCount('tb_recycle_bin', 2);
    }

    public function test_command_is_preview_only_by_default_and_can_limit_the_employee(): void
    {
        $this->appointment();
        $this->artisan('employees:sync-appointment-status', ['--employee' => '138-056'])->assertSuccessful();
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->assertDatabaseCount('employee_appointment_statuses', 0);
        $this->artisan('employees:sync-appointment-status', ['--employee' => '138-056', '--execute' => true])->assertSuccessful();
        $this->assertSame('Kontrak', $this->employeeStatus());
    }

    public function test_scheduled_command_does_not_bulk_change_unreviewed_legacy_data(): void
    {
        $this->appointment();
        $this->artisan('employees:sync-appointment-status', ['--tracked' => true, '--execute' => true])->assertSuccessful();
        $this->assertSame('Outsourcing', $this->employeeStatus());
    }

    public function test_appointment_belongs_to_destination_id_and_unknown_types_are_ignored(): void
    {
        $this->appointment(['id_peg_baru' => 'OTHER']);
        $this->appointment(['jns_mutasi' => 'Pensiun']);
        $this->assertFalse(app(AppointmentStatusService::class)->sync('138-056'));
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->appointment(['id_peg_baru' => '']);
        app(AppointmentStatusService::class)->sync('138-056');
        $this->assertSame('Kontrak', $this->employeeStatus());
    }

    public function test_expired_contract_does_not_automatically_downgrade_or_deactivate_employee(): void
    {
        $this->appointment(['tmt' => '2025-01-01', 'tmt_selesai' => '2025-12-31']);
        app(AppointmentStatusService::class)->sync('138-056');
        $this->assertSame('Kontrak', $this->employeeStatus());
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => '138-056', 'status_aktif' => 1]);
    }

    public function test_import_syncs_employee_status_after_saving_appointment(): void
    {
        $headers = ['ID Pegawai', 'Jenis Pengangkatan', 'Tanggal SK (dd-mm-yyyy)', 'Nomor SK', 'TMT Mulai (dd-mm-yyyy)', 'TMT Selesai (dd-mm-yyyy, wajib untuk Kontrak/Calon Pegawai)'];
        $content = app(XlsxExportService::class)->make([$headers, ['138-056', 'Kontrak', '16-12-2026', 'SK-IMPORT', '16-12-2026', '16-12-2027']]);
        $request = $this->request();
        $previewStore = app(ImportPreviewService::class);
        $token = $previewStore->create($request, 'pengangkatan_import_previews', 'pengangkatan-import-previews', UploadedFile::fake()->createWithContent('angkat.xlsx', $content));
        $request->merge(['preview_token' => $token]);
        app(PengangkatanController::class)->storeImport($request, app(XlsxImportService::class), $previewStore);
        $this->assertSame('Kontrak', $this->employeeStatus());
        $this->assertDatabaseCount('tb_angkat', 1);
    }

    public function test_manual_correction_is_not_reverted_when_the_last_appointment_is_deleted(): void
    {
        $record = $this->appointment();
        app(AppointmentStatusService::class)->sync('138-056');
        DB::table('tb_pegawai')->update(['status_kepeg' => 'Tetap']);
        app(PengangkatanController::class)->destroy($this->request(['reason' => 'Koreksi']), $record->id_angkat);
        $this->assertSame('Tetap', $this->employeeStatus());
    }

    public function test_status_and_snapshot_rollback_with_the_appointment_transaction(): void
    {
        DB::beginTransaction();
        $this->appointment();
        app(AppointmentStatusService::class)->sync('138-056');
        $this->assertSame('Kontrak', $this->employeeStatus());
        DB::rollBack();
        $this->assertSame('Outsourcing', $this->employeeStatus());
        $this->assertDatabaseCount('tb_angkat', 0);
        $this->assertDatabaseCount('employee_appointment_statuses', 0);
    }

    public function test_bulk_preview_and_sync_handle_multiple_employees_and_future_tmt(): void
    {
        foreach (['STAFF-002' => 'Outsourcing', 'STAFF-003' => 'Tetap', 'STAFF-004' => 'Outsourcing', 'STAFF-005' => 'Outsourcing'] as $id => $status) {
            DB::table('tb_pegawai')->insert(['id_peg' => $id, 'status_kepeg' => $status]);
        }
        $this->appointment();
        $this->appointment(['id_peg' => 'STAFF-002', 'id_peg_baru' => 'STAFF-002', 'jns_mutasi' => 'Calon Pegawai']);
        $this->appointment(['id_peg' => 'STAFF-003', 'id_peg_baru' => 'STAFF-003', 'jns_mutasi' => 'Tetap']);
        $this->appointment(['id_peg' => 'STAFF-004', 'id_peg_baru' => 'STAFF-004', 'tmt' => '2026-12-18']);

        $this->artisan('employees:sync-appointment-status')
            ->expectsOutputToContain('Preview perubahan: 2 pegawai.')->assertSuccessful();
        $this->assertSame(4, DB::table('tb_pegawai')->where('status_kepeg', 'Outsourcing')->count());
        $this->assertDatabaseCount('employee_appointment_statuses', 0);

        $this->artisan('employees:sync-appointment-status', ['--execute' => true])
            ->expectsOutputToContain('Tersinkron: 2 pegawai.')->assertSuccessful();
        $this->assertSame('Kontrak', $this->employeeStatus());
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => 'STAFF-002', 'status_kepeg' => 'Calon Pegawai']);
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => 'STAFF-003', 'status_kepeg' => 'Tetap']);
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => 'STAFF-004', 'status_kepeg' => 'Outsourcing']);
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => 'STAFF-005', 'status_kepeg' => 'Outsourcing']);
        $this->assertDatabaseHas('employee_appointment_statuses', ['employee_id' => 'STAFF-004', 'appointment_id' => null]);

        $this->travelTo(now()->addDay());
        $this->artisan('employees:sync-appointment-status', ['--tracked' => true, '--execute' => true])->assertSuccessful();
        $this->assertDatabaseHas('tb_pegawai', ['id_peg' => 'STAFF-004', 'status_kepeg' => 'Kontrak']);
    }
}
