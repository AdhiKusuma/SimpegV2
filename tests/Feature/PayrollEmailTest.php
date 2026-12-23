<?php

namespace Tests\Feature;

use App\Jobs\DispatchPayrollEmail;
use App\Mail\PayrollSlipMail;
use App\Services\PayrollBounceMailbox;
use App\Services\PayrollBounceService;
use App\Services\PayrollDeliveryReport;
use App\Services\PayrollEmailService;
use App\Services\PayrollEmailTemplateService;
use App\Services\PayslipPdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class PayrollEmailTest extends TestCase
{
    private array $admin = ['id_user' => 'admin-test', 'id_pegawai' => '', 'hak_akses' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.username' => 'test', 'mail.mailers.smtp.password' => 'synthetic-test-only', 'mail.from.address' => 'payroll@example.test', 'payroll-mail.bounce.address' => 'payroll@example.test', 'payroll-mail.bounce.enabled' => false, 'cache.default' => 'array']);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        Schema::create('tb_config', function (Blueprint $t) {
            $t->id();
        });
        Schema::create('tb_user', function (Blueprint $t) {
            $t->string('id_user')->primary();
            $t->string('id_pegawai')->nullable();
            $t->string('hak_akses');
            $t->string('status_aktif');
            $t->string('nama_user')->nullable();
        });
        Schema::create('tb_pegawai', function (Blueprint $t) {
            $t->string('id_peg')->primary();
            $t->string('nama');
            $t->string('email')->nullable();
            $t->string('status_kepeg')->nullable();
            $t->string('jk')->nullable();
            $t->string('foto')->nullable();
        });
        Schema::create('tb_kantor', function (Blueprint $t) {
            $t->string('kode_kantor_detail')->primary();
            $t->string('nama_kantor');
            $t->string('kode_cabang');
            $t->string('level');
        });
        Schema::create('tb_jabatan', function (Blueprint $t) {
            $t->id('id_jab');
            $t->string('id_peg');
            $t->string('jabatan');
            $t->string('status_jab');
            $t->string('unit_kerja');
        });
        Schema::create('payroll_imports', function (Blueprint $t) {
            $t->id();
            $t->integer('tahun');
            $t->integer('bulan');
            $t->boolean('is_current');
        });
        Schema::create('payroll_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('payroll_import_id');
            $t->string('employee_id');
            $t->string('office_code');
            $t->date('tgl_gajian')->nullable();
            $t->string('nama_nasabah')->nullable();
            $t->string('no_rekening')->nullable();
            $t->decimal('keris')->default(0);
            $t->decimal('jumlah_gaji')->default(0);
            $t->decimal('jumlah_potongan')->default(0);
            $t->decimal('gaji_bersih')->default(0);
            $t->decimal('total')->default(0);
        });
        Schema::create('payroll_publications', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('payroll_import_id');
            $t->string('status');
        });
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
        });
        (require database_path('migrations/2026_12_22_120000_create_payroll_email_tables.php'))->up();
        (require database_path('migrations/2026_12_22_160000_create_payroll_email_receipts_table.php'))->up();
        (require database_path('migrations/2026_12_22_170000_add_payroll_email_delivery_tracking.php'))->up();
        DB::table('tb_user')->insert(['id_user' => 'admin-test', 'id_pegawai' => '', 'hak_akses' => 'admin', 'status_aktif' => 'Y']);
        DB::table('tb_kantor')->insert([
            ['kode_kantor_detail' => '000000', 'nama_kantor' => 'Kantor Pusat', 'kode_cabang' => '000', 'level' => 'KP'],
            ['kode_kantor_detail' => '001000', 'nama_kantor' => 'Cabang Satu', 'kode_cabang' => '001', 'level' => 'KC'],
        ]);
        DB::table('payroll_imports')->insert(['id' => 1, 'tahun' => 2026, 'bulan' => 11, 'is_current' => true]);
        DB::table('payroll_publications')->insert(['payroll_import_id' => 1, 'status' => 'sent']);
        $this->person('E1', 'satu@example.test');
        $this->person('E2', 'dua@example.test', '001000');
        Queue::fake();
        Mail::fake();
    }

    private function person(string $id, ?string $email, string $office = '000000', bool $account = true): void
    {
        DB::table('tb_pegawai')->insert(['id_peg' => $id, 'nama' => 'Pegawai '.$id, 'email' => $email, 'status_kepeg' => 'Tetap']);
        DB::table('tb_jabatan')->insert(['id_peg' => $id, 'jabatan' => 'Staf', 'status_jab' => 'Aktif', 'unit_kerja' => $office]);
        if ($account) {
            DB::table('tb_user')->insert(['id_user' => 'user-'.$id, 'id_pegawai' => $id, 'hak_akses' => 'user', 'status_aktif' => 'Y']);
        }
        DB::table('payroll_entries')->insert(['payroll_import_id' => 1, 'employee_id' => $id, 'office_code' => $office, 'keris' => 250000, 'jumlah_gaji' => 4000000, 'jumlah_potongan' => 250000, 'gaji_bersih' => 3750000, 'total' => 3750000]);
    }

    private function payload(array $changes = []): array
    {
        return array_replace(['tahun' => 2026, 'bulan' => 11, 'target' => 'all', 'offices' => [], 'employees' => [], 'resend' => false, 'resend_reason' => null, 'template' => app(PayrollEmailTemplateService::class)->defaults()], $changes);
    }

    private function enqueue(array $changes = []): int
    {
        $payload = $this->payload($changes);
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $payload)->assertOk()->json();
        $this->withSession($this->admin)->post('/payroll/publications/email', [...$payload, 'preview_token' => $preview['token'], 'confirmed' => true])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('payroll_email_batches')->max('id');
    }

    public function test_position_target_uses_latest_active_position_and_deduplicates_employees(): void
    {
        DB::table('tb_jabatan')->insert([
            ['id_peg' => 'E1', 'jabatan' => ' Teller ', 'status_jab' => 'Aktif', 'unit_kerja' => '000000'],
            ['id_peg' => 'E2', 'jabatan' => 'Teller', 'status_jab' => 'Nonaktif', 'unit_kerja' => '001000'],
        ]);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'positions', 'positions' => [' TELLER ']]))
            ->assertOk()->assertJsonPath('ready', 1)->assertJsonPath('recipients.0.employee_id', 'E1');
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'positions', 'positions' => ['staf', 'teller']]))
            ->assertOk()->assertJsonCount(2, 'recipients');
        $this->withSession($this->admin)->get('/payroll/publications/email')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payroll/Email')->has('positions', 2)
                ->where('positions.0.id', 'staf')->where('positions.0.total', 1)
                ->where('positions.1.id', 'teller')->where('positions.1.total', 1));
        $this->enqueue(['target' => 'positions', 'positions' => ['teller']]);
        $this->assertDatabaseCount('payroll_email_recipients', 1);
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'pending']);
        Mail::assertNothingSent();
    }

    public function test_position_selection_requires_values_and_stays_within_supervisor_office_scope(): void
    {
        config(['rbac.default_role_permissions.kepala' => [...config('rbac.default_role_permissions.kepala'), 'payroll.email.send']]);
        DB::table('tb_user')->where('id_user', 'user-E2')->update(['hak_akses' => 'kepala']);
        $head = ['id_user' => 'user-E2', 'id_pegawai' => 'E2', 'hak_akses' => 'kepala'];
        $this->withSession($head)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'positions', 'positions' => ['staf']]))
            ->assertOk()->assertJsonCount(1, 'recipients')->assertJsonPath('recipients.0.employee_id', 'E2');
        $this->withSession($head)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'positions', 'positions' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('positions');
    }

    public function test_position_change_after_preview_requires_a_new_recipient_preview(): void
    {
        $payload = $this->payload(['target' => 'positions', 'positions' => ['staf']]);
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $payload)->assertOk()->json();
        DB::table('tb_jabatan')->where('id_peg', 'E1')->update(['jabatan' => 'Teller']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email', [...$payload, 'preview_token' => $preview['token'], 'confirmed' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('preview');
        $this->assertDatabaseCount('payroll_email_batches', 0);
    }

    public function test_preview_checks_master_emails_without_requiring_local_accounts(): void
    {
        $this->person('E3', 'bad');
        $this->person('E4', 'four@example.test', account: false);
        $this->person('E5', 'shared@example.test');
        $this->person('E6', 'SHARED@example.test');
        $all = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload())->assertOk()->assertJsonPath('ready', 3)->json();
        $this->assertCount(6, $all['recipients']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'offices', 'offices' => ['001000']]))->assertOk()->assertJsonCount(1, 'recipients')->assertJsonPath('recipients.0.employee_id', 'E2');
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1']]))->assertOk()->assertJsonCount(1, 'recipients');
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_worker_sends_to_master_email_without_linked_or_active_recipient_account(): void
    {
        $this->freezeTime();
        $this->person('E4', 'four@example.test', account: false);
        DB::table('tb_user')->where('id_user', 'user-E1')->update(['status_aktif' => 'N']);
        $this->enqueue(['target' => 'employees', 'employees' => ['E4', 'E1']]);
        $this->assertDatabaseCount('payroll_email_recipients', 2);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->twice()->andReturn('%PDF-synthetic');
        app(PayrollEmailService::class)->processNext();
        $this->travel(7)->seconds();
        app(PayrollEmailService::class)->processNext();
        Mail::assertSent(PayrollSlipMail::class, 2);
        Mail::assertSent(PayrollSlipMail::class, fn ($mail) => $mail->hasTo('four@example.test') && $mail->pdf === '%PDF-synthetic');
        Mail::assertSent(PayrollSlipMail::class, fn ($mail) => $mail->hasTo('satu@example.test'));
        $this->assertSame(2, DB::table('payroll_email_recipients')->where('status', 'accepted')->count());
    }

    public function test_email_history_displays_wib_without_changing_stored_utc_timestamps(): void
    {
        config(['app.timezone' => 'UTC']);
        $id = $this->enqueue();
        DB::table('payroll_email_batches')->where('id', $id)->update(['created_at' => '2026-12-23 07:25:24']);
        DB::table('payroll_email_bounce_state')->updateOrInsert(['id' => 1], ['succeeded_at' => '2026-12-23 18:09:12']);
        $this->withSession($this->admin)->get('/payroll/publications/email')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payroll/Email')
                ->where('batches.0.created_at_wib', '23-12-2026 14:25:24 WIB')
                ->where('bounceMonitor.state.succeeded_at_wib', '24-12-2026 01:09:12 WIB'));
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $id, 'created_at' => '2026-12-23 07:25:24']);
        $this->assertDatabaseHas('payroll_email_bounce_state', ['id' => 1, 'succeeded_at' => '2026-12-23 18:09:12']);
        DB::table('payroll_email_bounce_state')->where('id', 1)->update(['succeeded_at' => null]);
        $this->withSession($this->admin)->get('/payroll/publications/email')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payroll/Email')->where('bounceMonitor.state.succeeded_at_wib', null));
        Mail::assertNothingSent();
    }

    public function test_enqueue_snapshots_template_prevents_duplicates_and_never_sends_in_http_request(): void
    {
        $id = $this->enqueue();
        $this->assertDatabaseCount('payroll_email_recipients', 2);
        Queue::assertPushed(DispatchPayrollEmail::class, fn ($job) => $job->connection === 'payroll-mail' && $job->queue === 'payroll-mail');
        Mail::assertNothingSent();
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload())->assertOk()->assertJsonPath('ready', 0);
        $template = $this->payload()['template'];
        $template['subject'] = 'Default baru';
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $this->assertNotSame('Default baru', json_decode(DB::table('payroll_email_batches')->find($id)->template, true)['subject']);
    }

    public function test_changed_recipient_invalidates_preview_and_requires_confirmation(): void
    {
        $payload = $this->payload();
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $payload)->assertOk()->json();
        DB::table('tb_pegawai')->where('id_peg', 'E1')->update(['email' => 'changed@example.test']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email', [...$payload, 'preview_token' => $preview['token'], 'confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('preview');
        $this->withSession($this->admin)->postJson('/payroll/publications/email', [...$payload, 'preview_token' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->assertDatabaseCount('payroll_email_batches', 0);
    }

    public function test_worker_uses_canonical_pdf_and_rate_limit_shared_between_batches(): void
    {
        $this->freezeTime();
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->enqueue(['target' => 'employees', 'employees' => ['E2']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->twice()->withArgs(function ($slip) {
            return collect($slip['deductions'])->contains(fn ($row) => $row['field'] === 'keris' && (float) $row['amount'] === 250000.0);
        })->andReturn('%PDF-synthetic');
        $service = app(PayrollEmailService::class);
        $service->processNext();
        Mail::assertSent(PayrollSlipMail::class, 1);
        $service->processNext();
        Mail::assertSent(PayrollSlipMail::class, 1);
        $this->travel(7)->seconds();
        $service->processNext();
        Mail::assertSent(PayrollSlipMail::class, 2);
        $this->assertSame(2, DB::table('payroll_email_recipients')->where('status', 'accepted')->count());
        Mail::assertSent(PayrollSlipMail::class, fn ($mail) => $mail->pdf === '%PDF-synthetic' && str_contains($mail->template['subject'], 'November 2026'));
    }

    public function test_global_rolling_window_caps_at_fifty_even_with_multiple_batches(): void
    {
        $this->freezeTime();
        $id = $this->enqueue();
        for ($i = 0; $i < 50; $i++) {
            DB::table('payroll_email_recipients')->insert(['batch_id' => $id, 'employee_id' => 'OLD'.$i, 'employee_name' => 'Test', 'tahun' => 2026, 'bulan' => 11, 'status' => 'accepted', 'attempted_at' => now()]);
        }
        app(PayrollEmailService::class)->processNext();
        Mail::assertNothingSent();
        $this->assertSame(2, DB::table('payroll_email_recipients')->where('status', 'pending')->count());
    }

    public function test_pause_cancel_and_stale_publication_email_or_permissions_are_enforced(): void
    {
        $id = $this->enqueue();
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'pause'])->assertSessionHasNoErrors();
        app(PayrollEmailService::class)->processNext();
        Mail::assertNothingSent();
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'resume'])->assertSessionHasNoErrors();
        DB::table('tb_pegawai')->where('id_peg', 'E1')->update(['email' => 'other@example.test']);
        app(PayrollEmailService::class)->processNext();
        Mail::assertNothingSent();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'skipped']);
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'cancel'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E2', 'status' => 'cancelled']);
    }

    public function test_unpublished_revised_and_revoked_sender_never_send_sensitive_pdf(): void
    {
        $this->freezeTime();
        $this->enqueue();
        DB::table('payroll_publications')->update(['status' => 'cancelled']);
        app(PayrollEmailService::class)->processNext();
        $this->travel(7)->seconds();
        DB::table('tb_user')->where('id_user', 'admin-test')->update(['status_aktif' => 'N']);
        app(PayrollEmailService::class)->processNext();
        Mail::assertNothingSent();
        $this->assertSame(2, DB::table('payroll_email_recipients')->where('status', 'skipped')->count());
    }

    public function test_expired_worker_lease_is_uncertain_and_not_automatically_retried(): void
    {
        $id = $this->enqueue();
        $recipient = DB::table('payroll_email_recipients')->where('employee_id', 'E1')->first();
        DB::table('payroll_email_recipients')->where('id', $recipient->id)->update(['status' => 'processing']);
        DB::table('payroll_email_dispatch_state')->update(['recipient_id' => $recipient->id, 'lease_until' => now()->subSecond()]);
        DB::table('payroll_email_batches')->where('id', $id)->update(['status' => 'paused']);
        app(PayrollEmailService::class)->processNext();
        $this->assertDatabaseHas('payroll_email_recipients', ['id' => $recipient->id, 'status' => 'uncertain']);
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'retry'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_email_recipients', ['id' => $recipient->id, 'status' => 'uncertain']);
        Mail::assertNothingSent();
    }

    public function test_template_removes_active_html_escapes_employee_data_and_disallows_unknown_tokens(): void
    {
        $service = app(PayrollEmailTemplateService::class);
        $template = $service->defaults();
        $template['body'] = '<script>alert(1)</script><p onclick="bad()"><strong>{{nama_pegawai}}</strong><img src=x onerror=bad()><a href="javascript:bad()">Tautan</a></p>';
        $rendered = $service->render($template, ['employee_name' => '<img src=x>', 'employee_id' => 'E1', 'office_name' => 'Pusat'], 2026, 11);
        $this->assertStringNotContainsString('<script', $rendered['body']);
        $this->assertStringNotContainsString('onclick', $rendered['body']);
        $this->assertStringNotContainsString('javascript:', $rendered['body']);
        $this->assertStringContainsString('&lt;img src=x&gt;', $rendered['body']);
        $template['subject'] = '{{password}}';
        $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])->assertUnprocessable();
    }

    public function test_user_is_denied_and_test_email_is_queued_with_synthetic_data_only(): void
    {
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])->get('/payroll/publications/email')->assertForbidden();
        $this->withSession($this->admin)->post('/payroll/publications/email/test', ['email' => 'test@example.test', 'template' => $this->payload()['template'], 'confirmed' => true])->assertSessionHasNoErrors();
        $recipient = DB::table('payroll_email_recipients')->first();
        $this->assertSame('__TEST__', $recipient->employee_id);
        $this->assertNull($recipient->entry_id);
        app(PayrollEmailService::class)->processNext();
        Mail::assertSent(PayrollSlipMail::class, fn ($mail) => $mail->isTest && $mail->pdf === null && str_contains($mail->template['body'], 'Pegawai Contoh'));
    }

    public function test_page_and_batch_details_show_queue_progress_with_server_side_pagination(): void
    {
        $this->withSession($this->admin)->get('/payroll/publications/email')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payroll/Email')->where('smtpReady', true)->has('employees', 2));
        $id = $this->enqueue();
        $this->withSession($this->admin)->getJson("/payroll/publications/email/{$id}")->assertOk()->assertJsonPath('recipients.total', 2);
    }

    public function test_granted_supervisor_access_stays_within_own_office_and_cannot_manage_default_template(): void
    {
        config(['rbac.default_role_permissions.kepala' => [...config('rbac.default_role_permissions.kepala'), 'payroll.email.send']]);
        DB::table('tb_user')->where('id_user', 'user-E2')->update(['hak_akses' => 'kepala']);
        $head = ['id_user' => 'user-E2', 'id_pegawai' => 'E2', 'hak_akses' => 'kepala'];
        $this->withSession($head)->postJson('/payroll/publications/email/preview', $this->payload())->assertOk()->assertJsonCount(1, 'recipients')->assertJsonPath('recipients.0.employee_id', 'E2');
        $this->withSession($head)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1']]))->assertOk()->assertJsonPath('ready', 0);
        $this->withSession($head)->putJson('/payroll/publications/email/template', ['template' => $this->payload()['template']])->assertForbidden();
        $id = $this->enqueue();
        $this->withSession($head)->getJson("/payroll/publications/email/{$id}")->assertForbidden();
    }

    public function test_resend_requires_a_reason_and_failed_retry_does_not_repeat_accepted_email(): void
    {
        $id = $this->enqueue();
        DB::table('payroll_email_recipients')->where('employee_id', 'E1')->update(['status' => 'accepted']);
        DB::table('payroll_email_recipients')->where('employee_id', 'E2')->update(['status' => 'failed']);
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'retry'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'accepted']);
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E2', 'status' => 'pending']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['resend' => true]))->assertUnprocessable()->assertJsonValidationErrors('resend_reason');
        $this->enqueue(['resend' => true, 'resend_reason' => 'Koreksi setelah pemeriksaan SMTP']);
        $this->assertDatabaseCount('payroll_email_batches', 2);
    }

    public function test_smtp_timeout_is_not_reported_as_success_or_blindly_retried(): void
    {
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->once()->andReturn('%PDF-test');
        Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
        Mail::shouldReceive('to')->with('satu@example.test')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('synthetic SMTP timeout'));
        app(PayrollEmailService::class)->processNext();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'uncertain', 'accepted_at' => null]);
    }

    public function test_email_attaches_pdf_bytes_without_writing_a_file_and_test_email_has_no_attachment(): void
    {
        $template = app(PayrollEmailTemplateService::class)->render($this->payload()['template'], ['employee_name' => 'Nama Uji', 'employee_id' => 'E1', 'office_name' => 'Pusat'], 2026, 11);
        $mail = new PayrollSlipMail($template, '%PDF-content', 'Slip-E1.pdf');
        $mail->build();
        $this->assertSame('%PDF-content', $mail->rawAttachments[0]['data']);
        $this->assertSame('Slip-E1.pdf', $mail->rawAttachments[0]['name']);
        $this->assertSame('application/pdf', $mail->rawAttachments[0]['options']['mime']);
        $this->assertStringContainsString('Nama Uji', $mail->render());
        $testMail = new PayrollSlipMail($template, isTest: true);
        $testMail->build();
        $this->assertSame([], $testMail->rawAttachments);
        $this->assertStringStartsWith('[UJI TEMPLATE]', $testMail->subject);
    }

    public function test_header_colors_and_titles_persist_render_and_remain_frozen_per_batch(): void
    {
        $templates = app(PayrollEmailTemplateService::class);
        $template = [...$templates->defaults(), 'header_title' => 'SDM & Payroll', 'header_subtitle' => 'Slip {{bulan}} {{tahun}}',
            'header_background' => '#123456', 'header_text_color' => '#fedcba', 'button_color' => '#654321', 'body_background' => '#fff7df', 'body_text_color' => '#332211', 'button_enabled' => true];
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $this->assertSame('#123456', $templates->saved()['header_background']);
        $html = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['template' => $template]))->assertOk()->json('html');
        foreach (['SDM &amp; Payroll', 'Slip November 2026', 'background:#123456', 'color:#fedcba', 'background:#654321', 'background:#fff7df', 'color:#332211'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $id = $this->enqueue(['template' => $template]);
        $template['header_background'] = '#000000';
        $template['body_background'] = '#ffffff';
        $template['body_text_color'] = '#000000';
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $snapshot = json_decode(DB::table('payroll_email_batches')->find($id)->template, true);
        $this->assertSame('#123456', $snapshot['header_background']);
        $this->assertSame('#fff7df', $snapshot['body_background']);
        $this->assertSame('#332211', $snapshot['body_text_color']);
        $rendered = $templates->render($snapshot, ['employee_name' => 'Uji', 'employee_id' => 'E1', 'office_name' => 'Pusat'], 2026, 11);
        $this->assertStringContainsString('background:#123456', (new PayrollSlipMail($rendered))->render());
        $this->assertStringContainsString('background:#fff7df;color:#332211', (new PayrollSlipMail($rendered))->render());
        $legacy = $templates->defaults();
        foreach (['header_title', 'header_subtitle', 'header_background', 'header_text_color', 'button_color', 'body_background', 'body_text_color'] as $key) {
            unset($legacy[$key]);
        }
        $this->assertSame('#17345b', $templates->clean($legacy)['header_background']);
        $this->assertSame('#ffffff', $templates->clean($legacy)['body_background']);
        $this->assertSame('#1e293b', $templates->clean($legacy)['body_text_color']);
        $template['header_subtitle'] = '';
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $this->assertSame('', $templates->saved()['header_subtitle']);
        Mail::assertNothingSent();
    }

    public function test_template_rejects_css_injection_and_invalid_header_input(): void
    {
        foreach (['header_background', 'header_text_color', 'button_color', 'body_background', 'body_text_color'] as $key) {
            $template = [...$this->payload()['template'], $key => '#fff; background:url(https://example.test)'];
            $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])
                ->assertUnprocessable()->assertJsonValidationErrors('template.'.$key);
        }
        $template = [...$this->payload()['template'], 'header_title' => ''];
        $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])
            ->assertUnprocessable()->assertJsonValidationErrors('template.header_title');
        $template['header_title'] = '{{unknown_header}}';
        $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])
            ->assertUnprocessable()->assertJsonValidationErrors('template');
    }

    public function test_email_link_toggle_defaults_off_and_controls_preview_and_delivered_template(): void
    {
        $templates = app(PayrollEmailTemplateService::class);
        $default = $templates->defaults();
        $this->assertFalse($default['button_enabled']);
        $legacy = $default;
        unset($legacy['button_enabled']);
        $this->assertFalse($templates->clean($legacy)['button_enabled']);
        $off = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload())->assertOk()->json('html');
        $this->assertStringNotContainsString('href="'.url('/files').'"', $off);
        $enabled = [...$default, 'button_enabled' => true, 'button_label' => 'Buka slip saya'];
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['template' => $enabled]))->assertOk()->json('html');
        $this->assertStringContainsString('href="'.url('/files').'"', $preview);
        $this->assertStringContainsString('Buka slip saya', $preview);
        $rendered = $templates->render($enabled, ['employee_name' => 'Contoh', 'employee_id' => 'E1', 'office_name' => 'Pusat'], 2026, 11);
        $this->assertTrue($rendered['button_enabled']);
        $this->assertStringContainsString('Buka slip saya', (new PayrollSlipMail($rendered))->render());
        $this->assertStringContainsString('Buka slip saya', (new PayrollSlipMail($rendered, isTest: true))->render());
        $enabled['button_enabled'] = false;
        $withoutLink = $templates->render($enabled, ['employee_name' => 'Contoh', 'employee_id' => 'E1', 'office_name' => 'Pusat'], 2026, 11);
        $this->assertStringNotContainsString('href="'.url('/files').'"', (new PayrollSlipMail($withoutLink))->render());
    }

    public function test_link_toggle_persists_in_defaults_and_batch_snapshot_and_validates_input(): void
    {
        $template = [...$this->payload()['template'], 'button_enabled' => true, 'button_label' => 'Slip saya'];
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $this->assertTrue(app(PayrollEmailTemplateService::class)->saved()['button_enabled']);
        $id = $this->enqueue(['template' => $template]);
        $template['button_enabled'] = false;
        $this->withSession($this->admin)->put('/payroll/publications/email/template', ['template' => $template])->assertSessionHasNoErrors();
        $snapshot = json_decode(DB::table('payroll_email_batches')->find($id)->template, true);
        $this->assertTrue($snapshot['button_enabled']);
        $this->assertFalse(app(PayrollEmailTemplateService::class)->saved()['button_enabled']);
        $template['button_enabled'] = true;
        $template['button_label'] = '';
        $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])->assertUnprocessable()->assertJsonValidationErrors('template.button_label');
        $template['button_enabled'] = 'invalid';
        $this->withSession($this->admin)->putJson('/payroll/publications/email/template', ['template' => $template])->assertUnprocessable()->assertJsonValidationErrors('template.button_enabled');
    }

    private function deliveryReport(string $code = '5.2.2', string $action = 'failed', string $email = 'synthetic@example.test'): string
    {
        return "Reporting-MTA: dns; mx.example.test\r\n\r\nFinal-Recipient: rfc822; {$email}\r\nAction: {$action}\r\nStatus: {$code}\r\nDiagnostic-Code: smtp; secret-raw-response-not-for-ui\r\n";
    }

    private function trackedHistory(string $status = 'accepted'): array
    {
        $id = $this->historyFixture(recipientStatus: $status);
        $messageId = 'simpeg-payroll.'.Str::uuid().'@example.test';
        DB::table('payroll_email_recipients')->where('batch_id', $id)->update(['message_id' => $messageId]);

        return [$id, "Message-ID: <{$messageId}>\r\nTo: synthetic@example.test\r\n"];
    }

    public function test_bounce_report_matches_message_and_recipient_and_is_idempotent(): void
    {
        [$id, $headers] = $this->trackedHistory();
        $bounces = app(PayrollBounceService::class);
        $this->assertSame(0, $bounces->record($this->deliveryReport(email: 'wrong@example.test'), $headers));
        $this->assertSame(0, $bounces->record($this->deliveryReport(), 'Message-ID: <unknown@example.test>'));
        $this->assertSame(1, $bounces->record($this->deliveryReport(), $headers));
        $this->assertDatabaseHas('payroll_email_recipients', ['batch_id' => $id, 'status' => 'bounced', 'delivery_code' => '5.2.2']);
        $note = DB::table('payroll_email_recipients')->where('batch_id', $id)->value('note');
        $this->assertStringContainsString('Inbox penerima penuh', $note);
        $this->assertStringNotContainsString('secret-raw-response', $note);
        $this->assertSame(0, $bounces->record($this->deliveryReport(), $headers));
        $this->withSession($this->admin)->getJson("/payroll/publications/email/{$id}")->assertOk()->assertJsonPath('recipients.data.0.status', 'bounced');
        $this->withSession($this->admin)->post("/payroll/publications/email/{$id}/action", ['action' => 'retry'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_email_recipients', ['batch_id' => $id, 'status' => 'bounced']);
    }

    public function test_delay_can_become_failed_but_late_delay_cannot_overwrite_final_failure(): void
    {
        [$id, $headers] = $this->trackedHistory('uncertain');
        $bounces = app(PayrollBounceService::class);
        $this->assertSame(1, $bounces->record($this->deliveryReport('4.2.2', 'delayed'), $headers));
        $this->assertDatabaseHas('payroll_email_recipients', ['batch_id' => $id, 'status' => 'delayed']);
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $id]);
        $this->assertSame(1, $bounces->record($this->deliveryReport('5.1.1'), $headers));
        $this->assertSame(0, $bounces->record($this->deliveryReport('4.2.2', 'delayed'), $headers));
        $this->assertDatabaseHas('payroll_email_recipients', ['batch_id' => $id, 'status' => 'bounced', 'accepted_at' => null]);
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $id]);
        $this->assertDatabaseHas('payroll_email_receipts', ['employee_id' => 'E1', 'accepted_at' => null]);
    }

    public function test_delivery_parser_ignores_success_malformed_oversized_and_conflicting_fields(): void
    {
        [, $headers] = $this->trackedHistory();
        $parser = app(PayrollDeliveryReport::class);
        foreach ([$this->deliveryReport('2.0.0', 'delivered'), $this->deliveryReport('4.2.2'), 'Inbox full', str_repeat('a', 65537), $this->deliveryReport()."Status: 5.1.1\r\n"] as $dsn) {
            $this->assertSame([], $parser->parse($dsn, $headers));
        }
        $this->assertSame([], $parser->parse($this->deliveryReport(), $headers.$headers));
        $this->assertSame('5.7.1', $parser->parse($this->deliveryReport('5.7.1'), $headers)[0]['code']);
    }

    public function test_worker_adds_unique_message_id_and_return_path_without_changing_pdf(): void
    {
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->once()->andReturn('%PDF-test');
        app(PayrollEmailService::class)->processNext();
        $messageId = DB::table('payroll_email_recipients')->value('message_id');
        $this->assertMatchesRegularExpression('/^simpeg-payroll\.[a-f0-9-]{36}@example\.test$/', $messageId);
        Mail::assertSent(PayrollSlipMail::class, function ($mail) use ($messageId) {
            $mail->build();
            $message = new Email;
            foreach ($mail->callbacks as $callback) {
                $callback($message);
            }
            $this->assertSame($messageId, $message->getHeaders()->get('Message-ID')->getId());
            $this->assertSame(config('payroll-mail.bounce.address'), $message->getReturnPath()->getAddress());

            return $mail->trackingId === $messageId && $mail->pdf === '%PDF-test';
        });
    }

    public function test_explicit_smtp_rejection_is_bounced_while_authentication_is_not_mislabelled(): void
    {
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->once()->andReturn('%PDF-test');
        Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new UnexpectedResponseException('552 5.2.2 Mailbox full', 552));
        app(PayrollEmailService::class)->processNext();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'bounced', 'delivery_code' => '5.2.2', 'accepted_at' => null]);
    }

    public function test_smtp_authentication_error_remains_uncertain_and_does_not_claim_recipient_rejection(): void
    {
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->once()->andReturn('%PDF-test');
        Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new UnexpectedResponseException('535 5.7.8 Incorrect authentication data', 535));
        app(PayrollEmailService::class)->processNext();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'uncertain', 'delivery_code' => null]);
    }

    public function test_bounce_while_smtp_worker_is_finishing_is_not_overwritten_as_accepted(): void
    {
        $this->enqueue(['target' => 'employees', 'employees' => ['E1']]);
        $this->mock(PayslipPdfService::class)->shouldReceive('content')->once()->andReturn('%PDF-test');
        Mail::shouldReceive('mailer')->with('smtp')->andReturnSelf();
        Mail::shouldReceive('to')->andReturnSelf();
        Mail::shouldReceive('send')->once()->andReturnUsing(function ($mail): void {
            $report = $this->deliveryReport(email: 'satu@example.test');
            $this->assertSame(1, app(PayrollBounceService::class)->record($report, "Message-ID: <{$mail->trackingId}>\r\n"));
        });
        app(PayrollEmailService::class)->processNext();
        $this->assertDatabaseHas('payroll_email_recipients', ['employee_id' => 'E1', 'status' => 'bounced']);
        $this->assertDatabaseHas('payroll_email_batches', ['status' => 'completed']);
        $this->assertDatabaseHas('payroll_email_dispatch_state', ['id' => 1, 'recipient_id' => null]);
    }

    public function test_bounce_polling_uses_durable_bounded_uid_windows_and_recovers_without_advancing_on_error(): void
    {
        config(['payroll-mail.bounce.enabled' => true, 'payroll-mail.bounce.host' => 'imap.example.test']);
        [, $headers] = $this->trackedHistory();
        $mailbox = $this->mock(PayrollBounceMailbox::class);
        $mailbox->shouldReceive('open')->times(3)->andReturn(['uid_validity' => 1, 'uid_next' => 1001]);
        $mailbox->shouldReceive('close')->times(3);
        $mailbox->shouldReceive('reports')->once()->with(501, 550)->andReturn([['dsn' => $this->deliveryReport(), 'headers' => $headers]]);
        $mailbox->shouldReceive('reports')->once()->with(551, 600)->andThrow(new \RuntimeException('imap_read_failed'));
        $mailbox->shouldReceive('reports')->once()->with(551, 600)->andReturn([]);
        $this->artisan('payroll:sync-email-bounces')->assertSuccessful();
        $this->assertDatabaseHas('payroll_email_bounce_state', ['last_uid' => 550, 'error_code' => null]);
        $this->artisan('payroll:sync-email-bounces')->assertFailed();
        $this->assertDatabaseHas('payroll_email_bounce_state', ['last_uid' => 550, 'error_code' => 'imap_read_failed']);
        $this->artisan('payroll:sync-email-bounces')->assertSuccessful();
        $this->assertDatabaseHas('payroll_email_bounce_state', ['last_uid' => 600, 'error_code' => null]);
    }

    public function test_disabled_bounce_polling_never_connects_to_mailbox(): void
    {
        config(['payroll-mail.bounce.enabled' => false]);
        $this->mock(PayrollBounceMailbox::class)->shouldNotReceive('open');
        $this->artisan('payroll:sync-email-bounces')->assertSuccessful();
    }

    private function historyFixture(string $batchStatus = 'completed', string $recipientStatus = 'accepted', int $age = 100, bool $isTest = false, string $actor = 'admin-test', string $office = '000000'): int
    {
        $batchId = DB::table('payroll_email_batches')->insertGetId([
            'tahun' => 2026, 'bulan' => 11, 'created_by' => $actor, 'status' => $batchStatus,
            'template' => json_encode($this->payload()['template']), 'office_scope' => json_encode(['restricted' => false, 'codes' => []]),
            'is_test' => $isTest, 'created_at' => now()->subDays($age), 'updated_at' => now()->subDays($age),
        ]);
        DB::table('payroll_email_recipients')->insert([
            'batch_id' => $batchId, 'entry_id' => 1, 'employee_id' => $isTest ? '__TEST__' : 'E1', 'employee_name' => 'Synthetic Employee',
            'office_code' => $office, 'office_name' => 'Synthetic Office', 'email' => 'synthetic@example.test',
            'tahun' => 2026, 'bulan' => 11, 'status' => $recipientStatus, 'attempted_at' => now()->subDays($age),
            'accepted_at' => $recipientStatus === 'accepted' ? now()->subDays($age) : null,
            'created_at' => now()->subDays($age), 'updated_at' => now()->subDays($age),
        ]);

        return $batchId;
    }

    public function test_automatic_history_cleanup_is_bounded_and_preserves_duplicate_protection(): void
    {
        $id = $this->historyFixture();
        $this->artisan('payroll:prune-email-history')->assertSuccessful();
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $id]);
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $id]);
        $this->assertDatabaseMissing('payroll_email_recipients', ['batch_id' => $id]);
        $this->assertDatabaseHas('payroll_email_receipts', ['employee_id' => 'E1', 'tahun' => 2026, 'bulan' => 11]);
        $this->assertDatabaseCount('payroll_entries', 2);
        $this->assertDatabaseCount('payroll_imports', 1);
        $this->assertDatabaseCount('payroll_publications', 1);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1']]))
            ->assertOk()->assertJsonPath('ready', 0)->assertJsonPath('recipients.0.status', 'skipped');
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1'], 'resend' => true, 'resend_reason' => 'Kirim ulang disetujui']))
            ->assertOk()->assertJsonPath('ready', 1);
        Mail::assertNothingSent();
    }

    public function test_history_cleanup_preserves_active_failed_uncertain_recent_and_claimed_work(): void
    {
        $protected = [];
        foreach (['queued', 'paused'] as $status) {
            $protected[] = $this->historyFixture($status);
        }
        foreach (['pending', 'processing', 'uncertain', 'failed'] as $status) {
            $protected[] = $this->historyFixture(recipientStatus: $status);
        }
        $protected[] = $this->historyFixture(age: 10);
        $recentAttempt = $this->historyFixture();
        DB::table('payroll_email_recipients')->where('batch_id', $recentAttempt)->update(['attempted_at' => now()]);
        $protected[] = $recentAttempt;
        $claimed = $this->historyFixture();
        DB::table('payroll_email_dispatch_state')->where('id', 1)->update(['recipient_id' => DB::table('payroll_email_recipients')->where('batch_id', $claimed)->value('id')]);
        $protected[] = $claimed;
        $eligible = $this->historyFixture();
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        foreach ($protected as $id) {
            $this->assertDatabaseHas('payroll_email_batches', ['id' => $id]);
        }
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $eligible]);
    }

    public function test_manual_history_delete_requires_preview_and_confirmation_and_keeps_receipt(): void
    {
        $this->freezeTime();
        $id = $this->historyFixture(age: 1);
        $payload = ['days' => 0, 'batch_id' => $id];
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', $payload)->assertOk()->assertJsonPath('batch_count', 1)->json();
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/clear', [...$payload, 'preview_token' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->withSession($this->admin)->post('/payroll/publications/email/history/clear', [...$payload, 'confirmed' => true, 'preview_token' => $preview['token']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $id]);
        $this->assertDatabaseHas('payroll_email_receipts', ['employee_id' => 'E1']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', ['days' => 0])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
    }

    public function test_stale_cleanup_preview_and_deleted_recipients_do_not_bypass_protection(): void
    {
        $id = $this->historyFixture();
        $payload = ['days' => 90];
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', $payload)->assertOk()->json();
        DB::table('payroll_email_recipients')->where('batch_id', $id)->update(['status' => 'uncertain']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/clear', [...$payload, 'confirmed' => true, 'preview_token' => $preview['token']])
            ->assertUnprocessable()->assertJsonValidationErrors('history');
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $id]);
    }

    public function test_special_uncertain_cleanup_requires_extra_confirmation_and_preserves_duplicate_guard(): void
    {
        $id = $this->historyFixture(recipientStatus: 'uncertain');
        $payload = ['days' => 0, 'batch_id' => $id, 'include_uncertain' => true];
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', $payload)
            ->assertOk()->assertJsonPath('batch_count', 1)->assertJsonPath('uncertain_count', 1)->json();
        $delete = [...$payload, 'confirmed' => true, 'preview_token' => $preview['token']];
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/clear', $delete)
            ->assertUnprocessable()->assertJsonValidationErrors('uncertain_confirmed');
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $id]);
        $this->withSession($this->admin)->post('/payroll/publications/email/history/clear', [...$delete, 'uncertain_confirmed' => true])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $id]);
        $this->assertDatabaseHas('payroll_email_receipts', ['employee_id' => 'E1', 'accepted_at' => null]);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1']]))
            ->assertOk()->assertJsonPath('ready', 0);
        Mail::assertNothingSent();
    }

    public function test_special_cleanup_cannot_be_bulk_or_bypass_active_failed_recent_and_scope_protection(): void
    {
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', ['days' => 90, 'include_uncertain' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('include_uncertain');
        foreach (['queued', 'paused'] as $status) {
            $id = $this->historyFixture($status, 'uncertain');
            $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', ['days' => 0, 'batch_id' => $id, 'include_uncertain' => true])
                ->assertOk()->assertJsonPath('batch_count', 0);
        }
        foreach (['processing', 'failed'] as $status) {
            $id = $this->historyFixture(recipientStatus: $status);
            $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', ['days' => 0, 'batch_id' => $id, 'include_uncertain' => true])
                ->assertOk()->assertJsonPath('batch_count', 0);
        }
        $id = $this->historyFixture(recipientStatus: 'uncertain', age: 0);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/history/preview', ['days' => 0, 'batch_id' => $id, 'include_uncertain' => true])
            ->assertOk()->assertJsonPath('batch_count', 0);
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])
            ->postJson('/payroll/publications/email/history/preview', ['days' => 0, 'batch_id' => $id, 'include_uncertain' => true])->assertForbidden();
    }

    public function test_test_emails_cancelled_and_skipped_cleanup_does_not_create_real_delivery_receipts(): void
    {
        $this->historyFixture(isTest: true);
        $this->historyFixture('cancelled', 'cancelled');
        $this->historyFixture(recipientStatus: 'skipped');
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseCount('payroll_email_batches', 0);
        $this->assertDatabaseCount('payroll_email_recipients', 0);
        $this->assertDatabaseCount('payroll_email_receipts', 0);
    }

    public function test_cleanup_respects_permission_and_supervisor_office_scope(): void
    {
        $this->withSession(['id_user' => 'user-E1', 'id_pegawai' => 'E1', 'hak_akses' => 'user'])
            ->postJson('/payroll/publications/email/history/preview', ['days' => 90])->assertForbidden();
        config(['rbac.default_role_permissions.kepala' => [...config('rbac.default_role_permissions.kepala'), 'payroll.email.send', 'payroll.email.history.clear']]);
        DB::table('tb_user')->where('id_user', 'user-E2')->update(['hak_akses' => 'kepala']);
        $head = ['id_user' => 'user-E2', 'id_pegawai' => 'E2', 'hak_akses' => 'kepala'];
        $own = $this->historyFixture(actor: 'user-E2', office: '001000');
        $outside = $this->historyFixture(actor: 'user-E2');
        $another = $this->historyFixture();
        $preview = $this->withSession($head)->postJson('/payroll/publications/email/history/preview', ['days' => 90])->assertOk()->assertJsonPath('batch_count', 1)->json();
        $this->withSession($head)->post('/payroll/publications/email/history/clear', ['days' => 90, 'confirmed' => true, 'preview_token' => $preview['token']])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('payroll_email_batches', ['id' => $own]);
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $outside]);
        $this->assertDatabaseHas('payroll_email_batches', ['id' => $another]);
    }

    public function test_cleanup_limits_work_and_keeps_one_receipt_per_employee_period(): void
    {
        for ($i = 0; $i < 22; $i++) {
            $this->historyFixture();
        }
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseCount('payroll_email_batches', 2);
        $this->assertDatabaseCount('payroll_email_receipts', 1);
        $this->artisan('payroll:prune-email-history', ['--execute' => true])->assertSuccessful();
        $this->assertDatabaseCount('payroll_email_batches', 0);
        $this->assertDatabaseCount('payroll_email_receipts', 1);
    }

    public function test_missing_smtp_never_falls_back_to_log_and_reports_unconfigured_state(): void
    {
        config(['mail.default' => 'log']);
        $payload = $this->payload();
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $payload)->assertOk()->json();
        $this->withSession($this->admin)->postJson('/payroll/publications/email', [...$payload, 'confirmed' => true, 'preview_token' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('smtp');
        Queue::assertNothingPushed();
    }
}
