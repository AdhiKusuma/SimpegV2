<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeController;
use App\Services\EmployeeCreditFacilities;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EmployeeCreditApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.credit' => ['enabled' => true, 'base_url' => 'https://credit.example.test', 'app' => 'simpeg', 'app_token' => 'synthetic-only', 'use_sso_session' => false]]);
    }

    public function test_calls_employee_specific_endpoint_with_server_side_app_headers(): void
    {
        Http::fake(['credit.example.test/*' => Http::response(['status' => 200, 'data' => [
            ['id_peg' => '102-119', 'nama_fasilitas' => 'Kredit Pegawai Makaryo', 'baki_debet' => '25000000'],
            ['id_peg' => '102-120', 'nama_fasilitas' => 'Private'],
        ], 'meta' => ['snapshot_date' => '2026-12-22']], 200)]);
        $result = app(EmployeeCreditFacilities::class)->fetch('102-119', 'session-not-enabled');
        $this->assertSame('ready', $result['status']);
        $this->assertCount(1, $result['facilities']);
        $this->assertSame('25000000', $result['facilities'][0]['outstanding']);
        $this->assertArrayNotHasKey('app_token', $result);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://credit.example.test/api/simpeg/pegawai/102-119/kredit'
            && $request->method() === 'GET' && $request->hasHeader('App', 'simpeg') && $request->hasHeader('X-App-Token', 'synthetic-only')
            && ! $request->hasHeader('Authorization'));
        Http::assertSentCount(1);
    }

    public function test_optional_session_auth_and_empty_facilities(): void
    {
        config(['services.credit.use_sso_session' => true]);
        Http::fake(['*' => Http::response(['status' => 200, 'data' => []], 200)]);
        $this->assertSame('ready', app(EmployeeCreditFacilities::class)->fetch('E1', 'synthetic-session')['status']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer synthetic-session'));
    }

    public function test_disabled_missing_token_invalid_id_and_insecure_url_do_not_make_requests(): void
    {
        Http::fake();
        $service = app(EmployeeCreditFacilities::class);
        $this->assertSame('error', $service->fetch('../another')['status']);
        config(['services.credit.base_url' => 'http://credit.example.test']);
        $this->assertSame('error', $service->fetch('E1')['status']);
        config(['services.credit.app_token' => '']);
        $this->assertSame('not_connected', $service->fetch('E1')['status']);
        config(['services.credit.enabled' => false]);
        $this->assertSame('not_connected', $service->fetch('E1')['status']);
        Http::assertNothingSent();
    }

    public function test_employee_access_is_checked_before_any_credit_request(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('sqlite');
        Schema::create('tb_pegawai', function ($table): void {
            $table->string('id_peg')->primary();
        });
        Schema::create('tb_jabatan', function ($table): void {
            $table->string('id_peg');
            $table->string('status_jab');
            $table->string('unit_kerja');
        });
        DB::table('tb_pegawai')->insert(['id_peg' => '102-119']);
        DB::table('tb_jabatan')->insert(['id_peg' => '102-119', 'status_jab' => 'Aktif', 'unit_kerja' => 'other-office']);
        $request = \Illuminate\Http\Request::create('/pegawai/102-119');
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put(['hak_akses' => 'kepala', 'kode_kantor' => 'own-office']);
        Http::fake();
        try {
            app(EmployeeController::class)->show($request, '102-119');
            $this->fail('An employee outside the permitted office must be rejected.');
        } catch (ModelNotFoundException) {
            Http::assertNothingSent();
        }
    }

    public function test_api_rejections_timeouts_and_bad_responses_do_not_expose_remote_data(): void
    {
        $service = app(EmployeeCreditFacilities::class);
        foreach ([401, 403, 404, 429, 500, 302] as $status) {
            Http::fake(['*' => Http::response(['secret' => 'upstream-secret'], $status)]);
            $result = $service->fetch('E1');
            $this->assertSame('error', $result['status']);
            $this->assertSame([], $result['facilities']);
            $this->assertStringNotContainsString('upstream-secret', json_encode($result));
        }
        Http::fake(['*' => Http::failedConnection()]);
        $this->assertSame('error', $service->fetch('E1')['status']);
        Http::fake(['*' => Http::response('<html>not JSON</html>', 200)]);
        $this->assertSame('error', $service->fetch('E1')['status']);
    }
}
