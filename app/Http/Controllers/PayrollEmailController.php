<?php

namespace App\Http\Controllers;

use App\Services\PayrollEmailHistoryService;
use App\Services\PayrollEmailService;
use App\Services\PayrollEmailTemplateService;
use App\Services\RbacService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class PayrollEmailController extends Controller
{
    public function __construct(private PayrollEmailService $emails, private PayrollEmailTemplateService $templates, private RbacService $rbac, private PayrollEmailHistoryService $history) {}

    private function authorizeMail(Request $request): void
    {
        abort_unless($this->rbac->can($request, 'payroll.email.send') && $this->rbac->can($request, 'payroll.view'), 403);
        abort_unless($this->emails->available(), 503, 'Tabel antrean email belum tersedia. Jalankan migrasi terlebih dahulu.');
    }

    public function index(Request $request)
    {
        $this->authorizeMail($request);
        $scope = $this->emails->scope($request);
        $entries = DB::table('payroll_entries as e')->join('payroll_imports as i', 'i.id', '=', 'e.payroll_import_id')
            ->where('i.is_current', true)->when($scope['restricted'], fn ($q) => $q->whereIn('e.office_code', $scope['codes']));
        $periods = fn () => (clone $entries)->select('i.tahun', 'i.bulan')->distinct()->orderByDesc('i.tahun')->orderByDesc('i.bulan')->get();
        $offices = fn () => DB::table('tb_kantor')->when($scope['restricted'], fn ($q) => $q->whereIn('kode_kantor_detail', $scope['codes']))
            ->orderBy('nama_kantor')->get(['kode_kantor_detail as code', 'nama_kantor as name']);
        $employees = fn () => (clone $entries)->leftJoin('tb_pegawai as p', 'p.id_peg', '=', 'e.employee_id')->select('e.employee_id as id', 'p.nama as name')->distinct()->orderBy('p.nama')->get();
        $positions = fn () => $this->emails->activePositions()
            ->joinSub((clone $entries)->select('e.employee_id')->distinct(), 'eligible', fn ($join) => $join->on('eligible.employee_id', '=', 'position.id_peg'))
            ->whereNotNull('position.jabatan')->whereRaw("TRIM(position.jabatan) != ''")
            ->selectRaw('LOWER(TRIM(position.jabatan)) as id, MIN(TRIM(position.jabatan)) as name, COUNT(DISTINCT position.id_peg) as total')
            ->groupByRaw('LOWER(TRIM(position.jabatan))')->orderBy('name')->get();
        $batches = DB::table('payroll_email_batches as b')->when($scope['restricted'], fn ($q) => $q->where('created_by', (string) $request->session()->get('id_user')))
            ->orderByDesc('b.id')->limit(30)->get(['b.id', 'b.tahun', 'b.bulan', 'b.status', 'b.is_test', 'b.created_at', 'b.created_by']);
        $counts = DB::table('payroll_email_recipients')->whereIn('batch_id', $batches->pluck('id'))
            ->selectRaw('batch_id, status, COUNT(*) as total')->groupBy('batch_id', 'status')->get()->groupBy('batch_id');
        $canClearHistory = $this->rbac->can($request, 'payroll.email.history.clear') && $this->history->available();
        $clearableIds = $canClearHistory ? $this->history->eligible(0, $scope, (string) $request->session()->get('id_user'))->whereIn('b.id', $batches->pluck('id'))->pluck('b.id')->all() : [];
        // Evaluate each visible batch explicitly; special cleanup is never a bulk operation.
        $batches->each(function ($batch) use ($counts, $clearableIds, $canClearHistory, $scope, $request): void {
            $batch->created_at_wib = $this->displayWib($batch->created_at);
            $batch->can_clear_history = in_array($batch->id, $clearableIds, true);
            $batch->counts = ($counts[$batch->id] ?? collect())->pluck('total', 'status');
            $batch->can_clear_uncertain = $canClearHistory && ($batch->counts['uncertain'] ?? 0) > 0
                && $this->history->eligible(0, $scope, (string) $request->session()->get('id_user'), (int) $batch->id, true)->exists();
        });

        $bounceState = Schema::hasTable('payroll_email_bounce_state') ? DB::table('payroll_email_bounce_state')->where('id', 1)->first(['succeeded_at', 'error_code']) : null;
        if ($bounceState) {
            $bounceState->succeeded_at_wib = $this->displayWib($bounceState->succeeded_at);
        }

        return Inertia::render('Payroll/Email', [
            'template' => $this->templates->saved(), 'defaultTemplate' => $this->templates->defaults(), 'tokens' => PayrollEmailTemplateService::TOKENS,
            'periods' => $periods, 'offices' => $offices, 'employees' => $employees, 'positions' => $positions, 'batches' => $batches,
            'bounceMonitor' => [
                'enabled' => (bool) config('payroll-mail.bounce.enabled'),
                'state' => $bounceState,
            ],
            'canClearHistory' => $canClearHistory, 'historyRetentionDays' => PayrollEmailHistoryService::RETENTION_DAYS,
            'smtpReady' => $this->emails->smtpReady(), 'canManageTemplate' => $this->rbac->can($request, 'payroll.email.template.manage'),
        ]);
    }

    private function displayWib(?string $timestamp): ?string
    {
        return $timestamp ? Carbon::parse($timestamp, config('app.timezone', 'UTC'))->setTimezone('Asia/Jakarta')->format('d-m-Y H:i:s').' WIB' : null;
    }

    private function historyInput(Request $request): array
    {
        $this->authorizeMail($request);
        abort_unless($this->rbac->can($request, 'payroll.email.history.clear'), 403);
        abort_unless($this->history->available(), 503, 'Jalankan migrasi catatan pengiriman terlebih dahulu.');
        $input = $request->validate(['days' => ['required', 'integer', Rule::in([0, 30, 90, 180, 365])], 'batch_id' => ['nullable', 'integer', 'min:1', 'required_if:days,0'], 'include_uncertain' => ['sometimes', 'boolean']]);
        $batchId = isset($input['batch_id']) ? (int) $input['batch_id'] : null;
        if ($batchId !== null) {
            $this->authorizeBatch($request, $batchId);
        }

        $includeUncertain = (bool) ($input['include_uncertain'] ?? false);
        if ($includeUncertain && ($batchId === null || (int) $input['days'] !== 0)) {
            throw ValidationException::withMessages(['include_uncertain' => 'Hapus khusus hanya dapat dilakukan untuk satu batch.']);
        }

        return [(int) $input['days'], $batchId, $includeUncertain];
    }

    public function previewHistoryCleanup(Request $request)
    {
        [$days, $batchId, $includeUncertain] = $this->historyInput($request);

        return response()->json($this->history->preview($days, $this->emails->scope($request), (string) $request->session()->get('id_user'), $batchId, $includeUncertain))
            ->header('Cache-Control', 'no-store');
    }

    public function clearHistory(Request $request)
    {
        [$days, $batchId, $includeUncertain] = $this->historyInput($request);
        $request->validate(['confirmed' => ['accepted'], 'preview_token' => ['required', 'string']]);
        if ($includeUncertain) {
            $request->validate(['uncertain_confirmed' => ['accepted']]);
        }
        $result = $this->history->prune($days, $this->emails->scope($request), (string) $request->session()->get('id_user'), $batchId, $request->string('preview_token')->toString(), $includeUncertain);

        return back()->with('success', "{$result['deleted_batches']} batch riwayat email dibersihkan. Catatan pencegah kirim ganda, slip, dan data payroll tetap dipertahankan.");
    }

    private function input(Request $request): array
    {
        $input = $request->validate([
            'tahun' => ['required', 'integer', 'between:2000,2200'], 'bulan' => ['required', 'integer', 'between:1,12'],
            'target' => ['required', Rule::in(['all', 'offices', 'employees', 'positions'])],
            'offices' => ['array', 'max:1000', 'required_if:target,offices'], 'offices.*' => ['string', 'max:30'],
            'employees' => ['array', 'max:10000', 'required_if:target,employees'], 'employees.*' => ['string', 'max:100'],
            'positions' => ['array', 'max:1000', 'required_if:target,positions'], 'positions.*' => ['string', 'max:255'],
            'resend' => ['required', 'boolean'], 'resend_reason' => ['nullable', 'string', 'max:300', 'required_if:resend,true'],
        ]);
        $input['tahun'] = (int) $input['tahun'];
        $input['bulan'] = (int) $input['bulan'];
        $input['resend'] = (bool) $input['resend'];
        $input['offices'] = array_values(array_unique($input['offices'] ?? []));
        $input['employees'] = array_values(array_unique($input['employees'] ?? []));
        $input['positions'] = array_values(array_unique(array_map(fn (string $position) => mb_strtolower(trim($position)), $input['positions'] ?? [])));
        $input['resend_reason'] = $input['resend'] ? trim($input['resend_reason']) : null;

        return $input;
    }

    private function templateInput(Request $request): array
    {
        $validated = $request->validate([
            'template' => ['required', 'array'], 'template.subject' => ['required', 'string', 'max:250'],
            'template.header_title' => ['sometimes', 'required', 'string', 'max:120'],
            'template.header_subtitle' => ['sometimes', 'nullable', 'string', 'max:180'],
            'template.header_background' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'template.header_text_color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'template.button_color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'template.body_background' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'template.body_text_color' => ['sometimes', 'required', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'template.button_enabled' => ['sometimes', 'boolean'],
            'template.body' => ['required', 'string', 'max:30000'], 'template.button_label' => ['nullable', 'string', 'max:100'],
            'template.signature' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->templates->clean($validated['template']);
    }

    public function preview(Request $request)
    {
        $this->authorizeMail($request);
        $input = $this->input($request);
        $template = $this->templateInput($request);
        $people = $this->emails->candidates($input, $this->emails->scope($request));
        $sample = $people[0] ?? ['employee_name' => 'Pegawai Contoh', 'employee_id' => 'CONTOH', 'office_name' => 'Kantor Contoh'];
        $content = $this->templates->render($template, $sample, $input['tahun'], $input['bulan']);

        return response()->json([
            'recipients' => $people, 'ready' => collect($people)->where('status', 'pending')->count(),
            'token' => $this->emails->fingerprint($input, $people, $template),
            'subject' => $content['subject'], 'html' => view('mail.payroll-slip', ['template' => $content, 'isTest' => false, 'isPreview' => true])->render(),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request)
    {
        $this->authorizeMail($request);
        $input = $this->input($request);
        $template = $this->templateInput($request);
        $request->validate(['preview_token' => ['required', 'string'], 'confirmed' => ['accepted']]);
        $id = $this->emails->enqueue($request, $input, $template, $request->string('preview_token')->toString());

        return back()->with('success', "Batch #{$id} masuk antrean. Maksimal 50 email per 5 menit untuk seluruh batch.");
    }

    public function saveTemplate(Request $request)
    {
        $this->authorizeMail($request);
        abort_unless($this->rbac->can($request, 'payroll.email.template.manage'), 403);
        DB::table('payroll_email_templates')->updateOrInsert(['id' => 1], [
            'content' => json_encode($this->templateInput($request)), 'updated_by' => (string) $request->session()->get('id_user'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return back()->with('success', 'Template default email disimpan. Batch yang sudah dibuat tetap memakai templatenya sendiri.');
    }

    public function test(Request $request)
    {
        $this->authorizeMail($request);
        $request->validate(['email' => ['required', 'email:rfc', 'max:254'], 'confirmed' => ['accepted']]);
        $id = $this->emails->enqueue($request, ['tahun' => (int) now()->year, 'bulan' => (int) now()->month], $this->templateInput($request), null, $request->string('email')->toString());

        return back()->with('success', "Email uji #{$id} masuk antrean, memakai data contoh tanpa lampiran slip pegawai.");
    }

    private function authorizeBatch(Request $request, int $id): object
    {
        $this->authorizeMail($request);
        $batch = DB::table('payroll_email_batches')->find($id);
        abort_unless($batch, 404);
        $scope = $this->emails->scope($request);
        if ($scope['restricted']) {
            abort_unless($batch->created_by === (string) $request->session()->get('id_user'), 403);
            abort_if(DB::table('payroll_email_recipients')->where('batch_id', $id)->whereNotNull('office_code')->whereNotIn('office_code', $scope['codes'])->exists(), 403);
        }

        return $batch;
    }

    public function details(Request $request, int $batch)
    {
        $record = $this->authorizeBatch($request, $batch);

        return response()->json([
            'batch' => ['id' => $record->id, 'status' => $record->status, 'created_by' => $record->created_by, 'resend_reason' => $record->resend_reason],
            'recipients' => DB::table('payroll_email_recipients')->where('batch_id', $batch)->orderBy('id')->paginate(50, ['id', 'employee_id', 'employee_name', 'office_name', 'email', 'status', 'note', 'attempts', 'accepted_at']),
        ])->header('Cache-Control', 'no-store');
    }

    public function action(Request $request, int $batch)
    {
        $this->authorizeBatch($request, $batch);
        $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'cancel', 'retry'])]]);
        DB::transaction(function () use ($request, $batch): void {
            DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
            $record = DB::table('payroll_email_batches')->where('id', $batch)->lockForUpdate()->first();
            $action = $request->input('action');
            if ($action === 'pause' && $record->status === 'queued') {
                DB::table('payroll_email_batches')->where('id', $batch)->update(['status' => 'paused', 'updated_at' => now()]);
            } elseif ($action === 'resume' && $record->status === 'paused') {
                DB::table('payroll_email_batches')->where('id', $batch)->update(['status' => 'queued', 'updated_at' => now()]);
            } elseif ($action === 'cancel' && in_array($record->status, ['queued', 'paused'], true)) {
                DB::table('payroll_email_batches')->where('id', $batch)->update(['status' => 'cancelled', 'updated_at' => now()]);
                DB::table('payroll_email_recipients')->where('batch_id', $batch)->where('status', 'pending')->update(['status' => 'cancelled', 'note' => 'Dibatalkan admin sebelum dikirim.', 'updated_at' => now()]);
            } elseif ($action === 'retry' && $record->status !== 'cancelled') {
                // SMTP-uncertain recipients require an explicit new resend batch, never blind retries.
                $changed = DB::table('payroll_email_recipients')->where('batch_id', $batch)->where('status', 'failed')->update(['status' => 'pending', 'note' => null, 'updated_at' => now()]);
                if ($changed) {
                    DB::table('payroll_email_batches')->where('id', $batch)->update(['status' => 'queued', 'updated_at' => now()]);
                }
            }
            DB::afterCommit(fn () => $this->emails->kick());
        });

        return back()->with('success', 'Status batch diperbarui. Email yang sedang dikirim dapat tetap selesai.');
    }
}
