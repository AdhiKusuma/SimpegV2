<?php

namespace App\Services;

use App\Http\Controllers\FilesController;
use App\Jobs\DispatchPayrollEmail;
use App\Mail\PayrollSlipMail;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

class PayrollEmailService
{
    public function __construct(private FilesController $files, private PayrollEmailTemplateService $templates, private RbacService $rbac) {}

    public function available(): bool
    {
        return Schema::hasTable('payroll_email_batches') && Schema::hasTable('payroll_email_dispatch_state') && Schema::hasTable('jobs');
    }

    public function smtpReady(): bool
    {
        return config('mail.default') === 'smtp'
            && filled(config('mail.mailers.smtp.host'))
            && filled(config('mail.mailers.smtp.username'))
            && filled(config('mail.mailers.smtp.password'))
            && config('mail.mailers.smtp.password') !== '*****'
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL);
    }

    public function scope(Request $request): array
    {
        return $this->files->officeScope($request);
    }

    /** Same active-position rule used by the Files payslip: latest active row per employee. */
    public function activePositions()
    {
        $latest = DB::table('tb_jabatan')->where('status_jab', 'Aktif')
            ->select('id_peg')->selectRaw('MAX(id_jab) as latest_id')->groupBy('id_peg');

        return DB::table('tb_jabatan as position')->joinSub($latest, 'latest', fn ($join) => $join->on('position.id_jab', '=', 'latest.latest_id'));
    }

    public function candidates(array $input, array $scope): array
    {
        $query = DB::table('payroll_entries as e')->join('payroll_imports as i', 'i.id', '=', 'e.payroll_import_id')
            ->leftJoin('tb_pegawai as p', 'p.id_peg', '=', 'e.employee_id')
            ->leftJoin('tb_kantor as k', 'k.kode_kantor_detail', '=', 'e.office_code')
            ->where('i.is_current', true)->where('i.tahun', $input['tahun'])->where('i.bulan', $input['bulan'])
            ->when($scope['restricted'], fn ($q) => $q->whereIn('e.office_code', $scope['codes']))
            ->when($input['target'] === 'offices', fn ($q) => $q->whereIn('e.office_code', $input['offices'] ?? []))
            ->when($input['target'] === 'employees', fn ($q) => $q->whereIn('e.employee_id', $input['employees'] ?? []))
            ->when($input['target'] === 'positions', fn ($q) => $q->whereIn('e.employee_id', $this->activePositions()
                ->whereIn(DB::raw('LOWER(TRIM(position.jabatan))'), $input['positions'] ?? [])->select('position.id_peg')));
        if (Schema::hasTable('payroll_publications')) {
            $query->leftJoin('payroll_publications as pub', 'pub.payroll_import_id', '=', 'i.id')
                ->where(fn ($q) => $q->whereNull('pub.id')->orWhere('pub.status', 'sent'));
        }
        $rows = $query->orderBy('p.nama')->get(['e.id as entry_id', 'e.employee_id', 'p.nama as employee_name', 'p.email', 'e.office_code', 'k.nama_kantor as office_name']);
        $accounts = DB::table('tb_user')->whereIn('id_pegawai', $rows->pluck('employee_id'))
            ->where(fn ($q) => $q->whereNull('status_aktif')->orWhere('status_aktif', '!=', 'N'))->pluck('id_pegawai')->all();
        $duplicates = DB::table('payroll_email_recipients')->where('tahun', $input['tahun'])->where('bulan', $input['bulan'])
            ->whereIn('status', ['pending', 'processing', 'accepted', 'uncertain', 'bounced', 'delayed'])->whereIn('employee_id', $rows->pluck('employee_id'))->pluck('employee_id')->all();
        if (Schema::hasTable('payroll_email_receipts')) {
            $duplicates = array_unique([...$duplicates, ...DB::table('payroll_email_receipts')->where('tahun', $input['tahun'])->where('bulan', $input['bulan'])
                ->whereIn('employee_id', $rows->pluck('employee_id'))->pluck('employee_id')->all()]);
        }
        $emailCounts = DB::table('tb_pegawai')->whereNotNull('email')->selectRaw('LOWER(TRIM(email)) as address, COUNT(DISTINCT id_peg) as total')
            ->groupByRaw('LOWER(TRIM(email))')->pluck('total', 'address');

        return $rows->map(function ($row) use ($accounts, $duplicates, $input, $emailCounts): array {
            $person = (array) $row;
            $person['email'] = trim((string) $person['email']);
            $person['employee_name'] = $person['employee_name'] ?: $person['employee_id'];
            $person['office_name'] = $person['office_name'] ?: $person['office_code'];
            $person['note'] = ! in_array($row->employee_id, $accounts, true) ? 'Akun pegawai belum aktif/terhubung'
                : (! filter_var($person['email'], FILTER_VALIDATE_EMAIL) ? 'Email pegawai kosong atau tidak valid'
                    : (($emailCounts[strtolower($person['email'])] ?? 0) > 1 ? 'Email dipakai lebih dari satu pegawai; periksa master email'
                        : (in_array($row->employee_id, $duplicates, true) && empty($input['resend']) ? 'Sudah dikirim atau berada dalam antrean; gunakan kirim ulang bila diperlukan' : null)));
            $person['status'] = $person['note'] ? 'skipped' : 'pending';

            return $person;
        })->all();
    }

    public function fingerprint(array $input, array $people, array $template): string
    {
        return hash_hmac('sha256', json_encode([$input, $people, $template]), (string) config('app.key'));
    }

    public function enqueue(Request $request, array $input, array $template, ?string $previewToken, ?string $testAddress = null): int
    {
        if (! $this->smtpReady()) {
            throw ValidationException::withMessages(['smtp' => 'Konfigurasi SMTP belum lengkap. Lengkapi konfigurasi server sebelum mengirim email.']);
        }
        $scope = $this->scope($request);

        return DB::transaction(function () use ($request, $input, $template, $previewToken, $testAddress, $scope): int {
            // Serializes duplicate checks and queue creation across administrators.
            DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
            $people = $testAddress ? [[
                'entry_id' => null, 'employee_id' => '__TEST__', 'employee_name' => 'Pegawai Contoh', 'office_code' => null,
                'office_name' => 'Kantor Contoh', 'email' => $testAddress, 'status' => 'pending', 'note' => null,
            ]] : $this->candidates($input, $scope);
            if (! $testAddress && (! $previewToken || ! hash_equals($this->fingerprint($input, $people, $template), $previewToken))) {
                throw ValidationException::withMessages(['preview' => 'Pilihan atau data penerima berubah. Periksa pratinjau kembali sebelum mengirim.']);
            }
            if (! collect($people)->contains('status', 'pending')) {
                throw ValidationException::withMessages(['preview' => 'Tidak ada penerima yang siap dikirim.']);
            }
            $id = DB::table('payroll_email_batches')->insertGetId([
                'tahun' => $input['tahun'], 'bulan' => $input['bulan'], 'created_by' => (string) $request->session()->get('id_user'),
                'status' => 'queued', 'template' => json_encode($template), 'office_scope' => json_encode($scope), 'is_test' => $testAddress !== null,
                'resend_reason' => ! empty($input['resend']) ? $input['resend_reason'] : null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (array_chunk($people, 100) as $chunk) {
                DB::table('payroll_email_recipients')->insert(array_map(fn ($person) => [
                    ...$person, 'batch_id' => $id, 'tahun' => $input['tahun'], 'bulan' => $input['bulan'], 'created_at' => now(), 'updated_at' => now(),
                ], $chunk));
            }
            DB::afterCommit(fn () => $this->kick());

            return $id;
        });
    }

    public function kick(int $delay = 0): void
    {
        DispatchPayrollEmail::dispatch()->delay(now()->addSeconds($delay));
    }

    public function actorRequest(string $id): ?Request
    {
        $actor = DB::table('tb_user')->where('id_user', $id)->first();
        if (! $actor || $actor->status_aktif === 'N') {
            return null;
        }
        $request = Request::create('/payroll/publications/email');
        $session = new Store('payroll-mail-worker', new ArraySessionHandler(120));
        $session->put(['id_user' => $id, 'id_pegawai' => (string) $actor->id_pegawai, 'hak_akses' => strtolower($actor->hak_akses)]);
        if (strtolower($actor->hak_akses) === 'kepala') {
            $session->put('kode_kantor', DB::table('tb_jabatan')->where('id_peg', $actor->id_pegawai)->where('status_jab', 'Aktif')->orderByDesc('id_jab')->value('unit_kerja'));
        }
        $request->setLaravelSession($session);

        return $this->rbac->can($request, 'payroll.email.send') && $this->rbac->can($request, 'payroll.view') ? $request : null;
    }

    /** One message per invocation, one sender lane shared by all batches/workers. */
    public function processNext(): void
    {
        $recipient = DB::transaction(function () {
            $lane = DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
            if ($lane->lease_until && Carbon::parse($lane->lease_until)->isFuture()) {
                return null;
            }
            if ($lane->recipient_id) {
                DB::table('payroll_email_recipients')->where('id', $lane->recipient_id)->where('status', 'processing')->update([
                    'status' => 'uncertain', 'note' => 'Worker terhenti. Periksa SMTP sebelum kirim ulang untuk menghindari duplikasi.', 'updated_at' => now(),
                ]);
                DB::table('payroll_email_dispatch_state')->where('id', 1)->update(['recipient_id' => null, 'lease_until' => null]);
            }
            $recent = DB::table('payroll_email_recipients')->where('attempted_at', '>', now()->subSeconds(300))->count();
            if (($lane->next_allowed_at && Carbon::parse($lane->next_allowed_at)->isFuture()) || $recent >= 50) {
                return null;
            }
            $person = DB::table('payroll_email_recipients as r')->join('payroll_email_batches as b', 'b.id', '=', 'r.batch_id')
                ->where('r.status', 'pending')->where('b.status', 'queued')->orderBy('r.id')->select('r.*')->first();
            if (! $person) {
                return null;
            }
            DB::table('payroll_email_recipients')->where('id', $person->id)->update([
                'status' => 'processing', 'attempts' => $person->attempts + 1, 'attempted_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('payroll_email_dispatch_state')->where('id', 1)->update([
                'next_allowed_at' => now()->addSeconds(6)->ceilSecond(), 'lease_until' => now()->addSeconds(120), 'recipient_id' => $person->id,
            ]);

            return $person;
        });
        if (! $recipient) {
            $this->finishBatches();

            return;
        }
        $status = 'skipped';
        $note = null;
        $sending = false;
        $deliveryCode = null;
        $tracking = Schema::hasTable('payroll_email_bounce_state');
        try {
            $batch = DB::table('payroll_email_batches')->find($recipient->batch_id);
            $actor = $this->actorRequest($batch->created_by);
            $allowed = $actor !== null && $batch->status === 'queued';
            $slip = null;
            if ($allowed && ! $batch->is_test) {
                $scope = $this->scope($actor);
                $originalScope = json_decode($batch->office_scope, true);
                $allowed = (! $originalScope['restricted'] || in_array($recipient->office_code, $originalScope['codes'], true))
                    && (! $scope['restricted'] || in_array($recipient->office_code, $scope['codes'], true));
                $email = DB::table('tb_pegawai')->where('id_peg', $recipient->employee_id)->value('email');
                $account = DB::table('tb_user')->where('id_pegawai', $recipient->employee_id)->where(fn ($q) => $q->whereNull('status_aktif')->orWhere('status_aktif', '!=', 'N'))->exists();
                $uniqueEmail = DB::table('tb_pegawai')->whereRaw('LOWER(TRIM(email)) = ?', [strtolower($recipient->email)])->distinct()->count('id_peg') === 1;
                $allowed = $allowed && $account && $uniqueEmail && trim((string) $email) === $recipient->email && filter_var($email, FILTER_VALIDATE_EMAIL);
                if ($allowed) {
                    $slip = $this->files->publishedSlipForEmail($recipient->entry_id, $scope);
                    $allowed = $slip && $slip['employee_id'] === $recipient->employee_id && $slip['office_code'] === $recipient->office_code
                        && $slip['tahun'] === $batch->tahun && $slip['bulan'] === $batch->bulan;
                }
            }
            if (! $allowed) {
                $note = 'Dilewati: izin, email, akun, kantor, atau publikasi slip berubah. Periksa data sebelum membuat batch baru.';
            } elseif (! $this->smtpReady()) {
                $status = 'failed';
                $note = 'SMTP belum siap; lengkapi konfigurasi lalu ulangi pengiriman.';
            } else {
                $content = $this->templates->render(json_decode($batch->template, true), (array) $recipient, $batch->tahun, $batch->bulan);
                $pdf = $slip ? app(PayslipPdfService::class)->content($slip) : null;
                $filename = 'Slip-Gaji-'.preg_replace('/[^a-zA-Z0-9_-]/', '-', $recipient->employee_id).sprintf('-%04d-%02d.pdf', $batch->tahun, $batch->bulan);
                $messageId = null;
                if ($tracking) {
                    $domain = substr(strrchr(config('mail.from.address'), '@'), 1);
                    $messageId = 'simpeg-payroll.'.Str::uuid().'@'.$domain;
                    DB::table('payroll_email_recipients')->where('id', $recipient->id)->update(['message_id' => $messageId, 'delivery_code' => null, 'delivery_reported_at' => null]);
                }
                $sending = true;
                Mail::mailer('smtp')->to($recipient->email)->send(new PayrollSlipMail($content, $pdf, $filename, (bool) $batch->is_test, $messageId));
                $status = 'accepted';
                $note = 'Diterima SMTP; status penerimaan inbox tidak tersedia.';
            }
        } catch (Throwable $error) {
            // Never expose SMTP credentials, server responses, or PDF contents in logs/UI.
            Log::warning('payroll_email_processing_failed', ['batch_id' => $recipient->batch_id, 'recipient_id' => $recipient->id, 'stage' => $sending ? 'smtp' : 'prepare', 'exception_type' => $error::class]);
            $status = $sending ? 'uncertain' : 'failed';
            $note = $sending ? 'SMTP belum mengonfirmasi pengiriman. Periksa log penyedia email sebelum kirim ulang.' : 'Pembuatan slip/email gagal. Periksa konfigurasi dan data slip, lalu coba kembali.';
            // Only explicit permanent rejections are conclusive; timeouts/auth failures remain uncertain.
            if ($sending && $error instanceof UnexpectedResponseException && in_array($error->getCode(), [550, 551, 552, 553, 554], true)
                && preg_match('/\b(5\.\d{1,3}\.\d{1,3})\b/', $error->getMessage(), $match)) {
                $status = 'bounced';
                $deliveryCode = $match[1];
                $note = app(PayrollDeliveryReport::class)->reason($deliveryCode);
            }
        } finally {
            DB::transaction(function () use ($recipient, $status, $note, $tracking, $deliveryCode): void {
                DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
                DB::table('payroll_email_recipients')->where('id', $recipient->id)->where('status', 'processing')->update([
                    'status' => $status, 'note' => $note, 'accepted_at' => $status === 'accepted' ? now() : null, 'updated_at' => now(),
                    ...($tracking ? ['delivery_code' => $deliveryCode, 'delivery_reported_at' => $deliveryCode ? now() : null] : []),
                ]);
                DB::table('payroll_email_dispatch_state')->where('id', 1)->where('recipient_id', $recipient->id)->update(['lease_until' => null, 'recipient_id' => null]);
            });
        }
        $this->finishBatches();
        if (DB::table('payroll_email_recipients as r')->join('payroll_email_batches as b', 'b.id', '=', 'r.batch_id')->where('r.status', 'pending')->where('b.status', 'queued')->exists()) {
            $this->kick(7);
        }
    }

    private function finishBatches(): void
    {
        DB::table('payroll_email_batches')->where('status', 'queued')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payroll_email_recipients as r')
            ->whereColumn('r.batch_id', 'payroll_email_batches.id')->whereIn('r.status', ['pending', 'processing']))->update(['status' => 'completed', 'updated_at' => now()]);
    }
}
