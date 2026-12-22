<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class PayrollEmailHistoryService
{
    public const RETENTION_DAYS = 90;

    public const MAX_BATCHES = 20;

    public function available(): bool
    {
        return Schema::hasTable('payroll_email_receipts') && Schema::hasTable('payroll_email_batches');
    }

    public function eligible(int $days, array $scope, ?string $actorId = null, ?int $batchId = null, bool $includeUncertain = false): Builder
    {
        $includeUncertain = $includeUncertain && $batchId !== null && $days === 0;

        return DB::table('payroll_email_batches as b')
            ->whereIn('b.status', ['completed', 'cancelled'])
            ->when($days > 0, fn ($q) => $q->where('b.updated_at', '<', now()->subDays($days)))
            ->when($batchId !== null, fn ($q) => $q->where('b.id', $batchId))
            ->when($scope['restricted'], function ($q) use ($scope, $actorId): void {
                $q->where('b.created_by', $actorId)->whereNotExists(fn ($r) => $r->selectRaw('1')->from('payroll_email_recipients as outside')
                    ->whereColumn('outside.batch_id', 'b.id')->whereNotNull('outside.office_code')->whereNotIn('outside.office_code', $scope['codes']));
            })
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payroll_email_recipients as protected')
                ->whereColumn('protected.batch_id', 'b.id')->where(function ($q) use ($includeUncertain): void {
                    // Preserve pending work, uncertain outcomes, failed recipients eligible for retry,
                    // and all attempts still counted by the global five-minute rate limiter.
                    $q->whereNotIn('protected.status', ($includeUncertain ? ['accepted', 'skipped', 'cancelled', 'uncertain', 'bounced'] : ['accepted', 'skipped', 'cancelled', 'bounced']))
                        ->orWhere('protected.attempted_at', '>', now()->subSeconds(300));
                }))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payroll_email_dispatch_state as lane')
                ->join('payroll_email_recipients as processing', 'processing.id', '=', 'lane.recipient_id')
                ->whereColumn('processing.batch_id', 'b.id'));
    }

    public function preview(int $days, array $scope, ?string $actorId = null, ?int $batchId = null, bool $includeUncertain = false): array
    {
        $query = $this->eligible($days, $scope, $actorId, $batchId, $includeUncertain);
        $total = (clone $query)->count();
        $batches = $query->orderBy('b.id')->limit(self::MAX_BATCHES)->get(['b.id', 'b.updated_at']);
        $ids = $batches->pluck('id')->all();
        $recipients = DB::table('payroll_email_recipients')->whereIn('batch_id', $ids)->count();
        $accepted = DB::table('payroll_email_recipients as r')->join('payroll_email_batches as b', 'b.id', '=', 'r.batch_id')
            ->whereIn('r.batch_id', $ids)->where('b.is_test', false)->where('r.status', 'accepted')->count();
        $uncertain = DB::table('payroll_email_recipients')->whereIn('batch_id', $ids)->where('status', 'uncertain')->count();
        $result = ['uncertain_count' => $uncertain, 'batch_count' => count($ids), 'recipient_count' => $recipients, 'accepted_count' => $accepted, 'remaining_batches' => max(0, $total - count($ids))];
        $result['token'] = hash_hmac('sha256', json_encode([$days, $scope, $actorId, $batchId, $includeUncertain, $batches->all(), $result]), (string) config('app.key'));

        return $result;
    }

    /** Each invocation handles at most 20 batches; receipt copying is bounded to 200 rows. */
    public function prune(int $days, array $scope, ?string $actorId = null, ?int $batchId = null, ?string $token = null, bool $includeUncertain = false): array
    {
        if (! $this->available()) {
            throw ValidationException::withMessages(['history' => 'Jalankan migrasi catatan pengiriman sebelum membersihkan riwayat.']);
        }

        return DB::transaction(function () use ($days, $scope, $actorId, $batchId, $token, $includeUncertain): array {
            // Same serialization lane as sender/enqueue/retry: no race with duplicate checks.
            DB::table('payroll_email_dispatch_state')->where('id', 1)->lockForUpdate()->first();
            $preview = $this->preview($days, $scope, $actorId, $batchId, $includeUncertain);
            if ($token !== null && ! hash_equals($preview['token'], $token)) {
                throw ValidationException::withMessages(['history' => 'Riwayat berubah. Periksa jumlah riwayat kembali sebelum menghapus.']);
            }
            $batches = $this->eligible($days, $scope, $actorId, $batchId, $includeUncertain)->orderBy('b.id')->limit(self::MAX_BATCHES)->get(['b.id', 'b.is_test']);
            $deleted = 0;
            foreach ($batches as $batch) {
                if (! $batch->is_test) {
                    DB::table('payroll_email_recipients')->where('batch_id', $batch->id)->whereIn('status', ['accepted', 'uncertain', 'bounced'])
                        ->select('id', 'employee_id', 'tahun', 'bulan', 'accepted_at')->chunkById(200, function ($rows): void {
                            DB::table('payroll_email_receipts')->insertOrIgnore($rows->map(fn ($row) => [
                                'employee_id' => $row->employee_id, 'tahun' => $row->tahun, 'bulan' => $row->bulan, 'accepted_at' => $row->accepted_at,
                            ])->all());
                        });
                }
                // FK cascade removes recipient details, names, addresses, notes and template snapshots.
                $deleted += DB::table('payroll_email_batches')->where('id', $batch->id)->delete();
            }

            return ['deleted_batches' => $deleted, 'deleted_recipients' => $preview['recipient_count'], 'remaining_batches' => $preview['remaining_batches']];
        });
    }
}
