<?php

namespace Tests\Feature;

use App\Jobs\DispatchPayrollEmail;
use App\Mail\PayrollSlipMail;
use App\Services\PayrollEmailService;
use App\Services\PayrollEmailTemplateService;
use App\Services\PayslipPdfService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PayrollEmailTest extends TestCase
{
    private array $admin = ['id_user' => 'admin-test', 'id_pegawai' => '', 'hak_akses' => 'admin'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true], 'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.example.test', 'mail.mailers.smtp.username' => 'test', 'mail.mailers.smtp.password' => 'synthetic-test-only', 'mail.from.address' => 'payroll@example.test']);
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

    public function test_preview_checks_emails_accounts_and_office_employee_filters_without_sending(): void
    {
        $this->person('E3', 'bad');
        $this->person('E4', 'four@example.test', account: false);
        $this->person('E5', 'shared@example.test');
        $this->person('E6', 'SHARED@example.test');
        $all = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload())->assertOk()->assertJsonPath('ready', 2)->json();
        $this->assertCount(6, $all['recipients']);
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'offices', 'offices' => ['001000']]))->assertOk()->assertJsonCount(1, 'recipients')->assertJsonPath('recipients.0.employee_id', 'E2');
        $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $this->payload(['target' => 'employees', 'employees' => ['E1']]))->assertOk()->assertJsonCount(1, 'recipients');
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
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

    public function test_missing_smtp_never_falls_back_to_log_and_reports_unconfigured_state(): void
    {
        config(['mail.default' => 'log']);
        $payload = $this->payload();
        $preview = $this->withSession($this->admin)->postJson('/payroll/publications/email/preview', $payload)->assertOk()->json();
        $this->withSession($this->admin)->postJson('/payroll/publications/email', [...$payload, 'confirmed' => true, 'preview_token' => $preview['token']])->assertUnprocessable()->assertJsonValidationErrors('smtp');
        Queue::assertNothingPushed();
    }
}
