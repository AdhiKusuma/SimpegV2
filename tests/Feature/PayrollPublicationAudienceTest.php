<?php

namespace Tests\Feature;

use App\Http\Controllers\FilesController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollMasterController;
use App\Http\Controllers\PayrollPublicationController;
use App\Jobs\SendPayrollPublication;
use App\Models\PayrollImport;
use App\Models\PayrollPublication;
use App\Services\PayrollEmailService;
use App\Services\PayrollPublicationAudience;
use App\Services\PayrollPublicationService;
use App\Services\RbacService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PayrollPublicationAudienceTest extends TestCase
{
    private array $admin = ['id_user' => 'admin-test', 'id_pegawai' => '', 'hak_akses' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('sqlite');
        Schema::create('tb_config', fn (Blueprint $t) => $t->id());
        Schema::create('tb_user', function (Blueprint $t): void {
            $t->string('id_user')->primary();
            $t->string('id_pegawai');
            $t->string('hak_akses');
            $t->string('status_aktif')->default('Y');
            $t->string('nama_user')->nullable();
        });
        Schema::create('tb_pegawai', function (Blueprint $t): void {
            $t->string('id_peg')->primary();
            $t->string('nama');
            $t->string('status_kepeg')->nullable();
            $t->string('email')->nullable();
            $t->string('jk')->nullable();
            $t->string('foto')->nullable();
        });
        Schema::create('tb_kantor', function (Blueprint $t): void {
            $t->string('kode_kantor_detail')->primary();
            $t->string('nama_kantor');
            $t->string('kode_cabang');
            $t->string('level');
        });
        Schema::create('tb_jabatan', function (Blueprint $t): void {
            $t->id('id_jab');
            $t->string('id_peg');
            $t->string('jabatan');
            $t->string('status_jab');
            $t->string('unit_kerja');
        });
        Schema::create('tb_notifikasi', function (Blueprint $t): void {
            $t->id('id_notif');
            $t->string('id_user');
            $t->string('judul');
            $t->text('pesan');
            $t->string('link_aksi');
            $t->string('status_baca');
            $t->timestamp('waktu_notif');
        });
        Schema::create('payroll_imports', function (Blueprint $t): void {
            $t->id();
            $t->integer('tahun');
            $t->integer('bulan');
            $t->boolean('is_current');
            $t->string('source_filename')->nullable();
            $t->timestamps();
        });
        Schema::create('payroll_entries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payroll_import_id');
            $t->string('employee_id');
            $t->string('office_code');
            $t->date('tgl_gajian')->nullable();
            $t->string('nama_nasabah')->nullable();
            $t->string('no_rekening')->nullable();
        });
        Schema::create('payroll_office_summaries', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payroll_import_id');
            $t->string('office_code');
        });
        (require database_path('migrations/2026_11_06_090000_create_payroll_publications_table.php'))->up();
        (require database_path('migrations/2026_11_06_100000_add_deletion_audit_to_payroll_publications.php'))->up();
        (require database_path('migrations/2026_12_23_090000_add_payroll_publication_audiences.php'))->up();
        DB::table('tb_user')->insert(['id_user' => 'admin-test', 'id_pegawai' => '', 'hak_akses' => 'admin']);
        DB::table('tb_kantor')->insert([
            ['kode_kantor_detail' => '000000', 'nama_kantor' => 'Pusat', 'kode_cabang' => '000', 'level' => 'KP'],
            ['kode_kantor_detail' => '001000', 'nama_kantor' => 'Cabang', 'kode_cabang' => '001', 'level' => 'KC'],
        ]);
        DB::table('payroll_imports')->insert(['id' => 1, 'tahun' => 2026, 'bulan' => 12, 'is_current' => true]);
        foreach (['E1' => '000000', 'E2' => '001000', 'E3' => '000000'] as $id => $office) {
            DB::table('tb_pegawai')->insert(['id_peg' => $id, 'nama' => "Synthetic {$id}", 'email' => strtolower($id).'@example.test']);
            if ($id !== 'E3') {
                DB::table('tb_user')->insert(['id_user' => 'user-'.$id, 'id_pegawai' => $id, 'hak_akses' => 'user']);
            }
            DB::table('tb_jabatan')->insert(['id_peg' => $id, 'jabatan' => $id === 'E2' ? 'Teller' : 'AO Kredit', 'status_jab' => 'Aktif', 'unit_kerja' => $office]);
            DB::table('payroll_entries')->insert(['payroll_import_id' => 1, 'employee_id' => $id, 'office_code' => $office]);
        }
        DB::table('payroll_office_summaries')->insert([['payroll_import_id' => 1, 'office_code' => '000000'], ['payroll_import_id' => 1, 'office_code' => '001000']]);
        PayrollPublication::create(['payroll_import_id' => 1, 'mode' => 'scheduled', 'status' => 'scheduled', 'scheduled_at' => now()->addDay(), 'created_by' => 'admin-test']);
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function preview(string $target, array $values): array
    {
        return $this->withSession($this->admin)->postJson('/payroll/publications/1/audience/preview', compact('target', 'values'))->assertOk()->json();
    }

    private function publish(string $target, array $values): void
    {
        $preview = $this->preview($target, $values);
        $this->withSession($this->admin)->post('/payroll/publications/1/send', [...compact('target', 'values'), 'confirmed' => true, 'preview_token' => $preview['token']])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function visible(string $employee): bool
    {
        return app(FilesController::class)->publishedSlipForEmail(DB::table('payroll_entries')->where('employee_id', $employee)->value('id'), ['restricted' => false, 'codes' => []]) !== null;
    }

    public function test_employee_all_offices_permission_applies_to_every_payroll_scope_and_can_be_revoked(): void
    {
        Schema::table('tb_user', fn (Blueprint $t) => $t->string('jabatan')->nullable());
        (require database_path('migrations/2026_10_22_000000_create_rbac_tables.php'))->up();
        $rbac = app(RbacService::class);
        $permissionIds = [];
        foreach (['payroll.view', 'payroll.import', 'payroll.email.send', 'payroll.offices.all'] as $code) {
            $definition = config('rbac.permissions')[$code];
            DB::table('rbac_permissions')->insertOrIgnore(['code' => $code, 'label' => $definition['label'], 'group_name' => $definition['group'], 'sort_order' => $definition['sort'], 'active' => true]);
            $permissionIds[$code] = DB::table('rbac_permissions')->where('code', $code)->value('id');
            if ($code !== 'payroll.offices.all') {
                DB::table('rbac_access_rules')->insert(['permission_id' => $permissionIds[$code], 'subject_type' => 'employee', 'subject_value' => 'E1', 'allowed' => true]);
            }
        }
        $session = ['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'];
        $request = function () use ($session) {
            $request = Request::create('/payroll');
            $store = new Store('scope-test', new ArraySessionHandler(120));
            $store->put($session);
            $request->setLaravelSession($store);

            return $request;
        };
        $controllers = [FilesController::class, PayrollController::class, PayrollMasterController::class, PayrollPublicationController::class];
        foreach ($controllers as $controller) {
            $scope = (new \ReflectionMethod($controller, 'officeScope'))->invoke(app($controller), $request());
            $this->assertTrue($scope['restricted']);
            $this->assertSame(['000000'], $scope['codes']);
        }
        $this->withSession($session)->getJson('/payroll/publications/1/audience')->assertForbidden();
        DB::table('rbac_access_rules')->insert(['permission_id' => $permissionIds['payroll.offices.all'], 'subject_type' => 'employee', 'subject_value' => 'E1', 'allowed' => true]);
        foreach ($controllers as $controller) {
            $scope = (new \ReflectionMethod($controller, 'officeScope'))->invoke(app($controller), $request());
            $this->assertFalse($scope['restricted']);
        }
        $this->withSession($session)->getJson('/payroll/publications/1/audience')->assertOk()->assertJsonCount(2, 'offices');
        $actor = app(PayrollEmailService::class)->actorRequest('user-E1');
        $this->assertNotNull($actor);
        $this->assertFalse(app(PayrollEmailService::class)->scope($actor)['restricted']);
        $this->assertTrue(app(PayrollPublicationAudience::class)->actorAllowed('user-E1', PayrollImport::find(1)));
        DB::table('rbac_access_rules')->where('permission_id', $permissionIds['payroll.offices.all'])->where('subject_type', 'employee')->update(['allowed' => false]);
        foreach ($controllers as $controller) {
            $scope = (new \ReflectionMethod($controller, 'officeScope'))->invoke(app($controller), $request());
            $this->assertTrue($scope['restricted']);
        }
        $this->assertTrue(app(PayrollEmailService::class)->scope(app(PayrollEmailService::class)->actorRequest('user-E1'))['restricted']);
        $this->assertFalse(app(PayrollPublicationAudience::class)->actorAllowed('user-E1', PayrollImport::find(1)));
        $this->assertFalse($rbac->can($request(), 'payroll.approval.bypass'));
        Mail::assertNothingSent();
    }

    public function test_all_offices_permission_alone_does_not_grant_payroll_menu_access(): void
    {
        config(['rbac.default_role_permissions.user' => ['payroll.offices.all']]);
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])
            ->get('/payroll')->assertForbidden();
    }

    public function test_per_office_publication_releases_only_selected_slips_including_unlinked_accounts(): void
    {
        $this->preview('offices', ['000000']);
        $this->assertDatabaseCount('tb_notifikasi', 0);
        $this->publish('offices', ['000000']);
        $this->assertTrue($this->visible('E1'));
        $this->assertTrue($this->visible('E3'));
        $this->assertFalse($this->visible('E2'));
        $this->assertDatabaseCount('payroll_publication_recipients', 2);
        $this->assertDatabaseHas('tb_notifikasi', ['id_user' => 'user-E1']);
        $this->assertDatabaseMissing('tb_notifikasi', ['id_user' => 'user-E2']);
        Mail::assertNothingSent();
    }

    public function test_additional_recipients_are_cumulative_and_repeated_submissions_do_not_duplicate_notifications(): void
    {
        $this->publish('employees', ['E1']);
        $this->publish('employees', ['E2']);
        $this->publish('employees', ['E1', 'E2']);
        $this->assertTrue($this->visible('E1'));
        $this->assertTrue($this->visible('E2'));
        $this->assertFalse($this->visible('E3'));
        $this->assertDatabaseCount('tb_notifikasi', 2);
        $this->assertDatabaseCount('payroll_publication_recipients', 2);
    }

    public function test_cleared_notifications_are_not_recreated_by_republishing_released_recipients(): void
    {
        $this->publish('employees', ['E1']);
        DB::table('tb_notifikasi')->delete();
        $this->publish('employees', ['E1']);
        $this->assertDatabaseCount('tb_notifikasi', 0);
        $this->publish('employees', ['E1', 'E2']);
        $this->assertDatabaseCount('tb_notifikasi', 1);
        $this->assertDatabaseHas('tb_notifikasi', ['id_user' => 'user-E2']);
    }

    public function test_positions_use_latest_active_record_and_selection_change_invalidates_preview(): void
    {
        $preview = $this->preview('positions', ['teller']);
        $this->assertSame(1, $preview['total']);
        DB::table('tb_jabatan')->insert(['id_peg' => 'E2', 'jabatan' => 'AO Kredit', 'status_jab' => 'Aktif', 'unit_kerja' => '001000']);
        $this->withSession($this->admin)->postJson('/payroll/publications/1/send', ['target' => 'positions', 'values' => ['teller'], 'confirmed' => true, 'preview_token' => $preview['token']])->assertUnprocessable();
        $this->assertDatabaseCount('tb_notifikasi', 0);
        $this->publish('positions', ['ao kredit']);
        $this->assertDatabaseCount('payroll_publication_recipients', 3);
    }

    public function test_scheduled_selection_is_frozen_and_existing_access_survives_cancel_of_next_group(): void
    {
        $this->publish('employees', ['E1']);
        $preview = $this->preview('positions', ['teller']);
        $this->withSession($this->admin)->post('/payroll/publications/1/schedule', ['target' => 'positions', 'values' => ['teller'], 'confirmed' => true, 'preview_token' => $preview['token'], 'scheduled_at' => '2026-12-25T08:00'])->assertSessionHasNoErrors();
        $this->assertTrue($this->visible('E1'));
        $this->assertFalse($this->visible('E2'));
        $this->withSession($this->admin)->post('/payroll/publications/1/cancel')->assertSessionHasNoErrors();
        $this->assertTrue($this->visible('E1'));
        app(SendPayrollPublication::class, ['publicationId' => 1])->handle(app(PayrollPublicationService::class));
        $this->assertFalse($this->visible('E2'));
        app(PayrollPublicationService::class)->schedule(PayrollPublication::find(1), now()->subMinute()->toDateTimeString(), 'admin-test');
        DB::table('tb_jabatan')->where('id_peg', 'E2')->update(['jabatan' => 'Different now']);
        app(PayrollPublicationService::class)->dispatchDue();
        app(SendPayrollPublication::class, ['publicationId' => 1])->handle(app(PayrollPublicationService::class));
        $this->assertTrue($this->visible('E1'));
        $this->assertTrue($this->visible('E2'));
    }

    public function test_confirmation_stale_preview_unknown_values_and_outside_office_access_are_rejected(): void
    {
        $preview = $this->preview('employees', ['E1']);
        $this->withSession($this->admin)->postJson('/payroll/publications/1/send', ['target' => 'employees', 'values' => ['E1'], 'preview_token' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->withSession($this->admin)->postJson('/payroll/publications/1/send', ['target' => 'employees', 'values' => ['E2'], 'confirmed' => true, 'preview_token' => $preview['token']])->assertUnprocessable();
        $this->withSession($this->admin)->postJson('/payroll/publications/1/audience/preview', ['target' => 'employees', 'values' => ['missing']])->assertUnprocessable();
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])->getJson('/payroll/publications/1/audience')->assertForbidden();
        config(['rbac.default_role_permissions.kepala' => [...config('rbac.default_role_permissions.kepala'), 'payroll.import']]);
        DB::table('tb_user')->where('id_user', 'user-E1')->update(['hak_akses' => 'kepala']);
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'kepala'])->getJson('/payroll/publications/1/audience')->assertForbidden();
        $this->assertDatabaseCount('tb_notifikasi', 0);
    }

    public function test_old_all_employee_publications_stay_visible_and_cannot_be_narrowed(): void
    {
        DB::table('payroll_publications')->where('id', 1)->update(['status' => 'sent']);
        $this->assertTrue($this->visible('E1'));
        $this->assertTrue($this->visible('E2'));
        $this->withSession($this->admin)->getJson('/payroll/publications/1/audience')->assertConflict();
        $this->withSession($this->admin)->post('/payroll/publications/1/send')->assertRedirect();
        $this->assertTrue($this->visible('E2'));
    }

    public function test_email_candidates_follow_partial_publication_visibility(): void
    {
        (require database_path('migrations/2026_12_22_120000_create_payroll_email_tables.php'))->up();
        $this->publish('employees', ['E1']);
        $candidates = app(PayrollEmailService::class)->candidates([
            'tahun' => 2026, 'bulan' => 12, 'target' => 'all', 'resend' => false,
        ], ['restricted' => false, 'codes' => []]);
        $this->assertSame(['E1'], array_column($candidates, 'employee_id'));
    }

    public function test_all_target_and_deletion_revoke_published_access_without_deleting_payroll(): void
    {
        $this->publish('all', []);
        $this->assertDatabaseCount('payroll_publication_recipients', 3);
        $this->withSession($this->admin)->delete('/payroll/publications/1', ['reason' => 'Synthetic cleanup'])->assertSessionHasNoErrors();
        $this->assertFalse($this->visible('E1'));
        $this->assertFalse($this->visible('E2'));
        $this->assertDatabaseCount('payroll_entries', 3);
        $this->assertDatabaseCount('tb_notifikasi', 0);
    }

    public function test_revoked_scheduler_actor_cannot_release_selected_slips(): void
    {
        $preview = $this->preview('employees', ['E1']);
        $this->withSession($this->admin)->post('/payroll/publications/1/schedule', ['target' => 'employees', 'values' => ['E1'], 'confirmed' => true, 'preview_token' => $preview['token'], 'scheduled_at' => '2026-01-01T08:00'])->assertSessionHasNoErrors();
        DB::table('tb_user')->where('id_user', 'admin-test')->update(['status_aktif' => 'N']);
        app(PayrollPublicationService::class)->dispatchDue();
        try {
            app(SendPayrollPublication::class, ['publicationId' => 1])->handle(app(PayrollPublicationService::class));
            $this->fail('Revoked actor must be rejected');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('payroll_publication_recipients', 0);
        $this->assertDatabaseCount('tb_notifikasi', 0);
    }
}
