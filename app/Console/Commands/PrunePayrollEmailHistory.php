<?php

namespace App\Console\Commands;

use App\Services\PayrollEmailHistoryService;
use Illuminate\Console\Command;

class PrunePayrollEmailHistory extends Command
{
    protected $signature = 'payroll:prune-email-history {--days=90 : Umur minimum riwayat, minimal 30 hari} {--execute : Jalankan pembersihan, default pratinjau}';

    protected $description = 'Membersihkan riwayat email terminal secara bertahap sambil mempertahankan pencegahan kirim ganda';

    public function handle(PayrollEmailHistoryService $history): int
    {
        if (! $history->available()) {
            $this->warn('Migrasi riwayat email belum tersedia; pembersihan dilewati.');

            return self::SUCCESS;
        }
        $days = max(30, (int) $this->option('days'));
        $scope = ['restricted' => false, 'codes' => []];
        $preview = $history->preview($days, $scope);
        $this->info("{$preview['batch_count']} batch / {$preview['recipient_count']} penerima dapat dibersihkan. Maksimal 20 batch per eksekusi; {$preview['remaining_batches']} batch menunggu giliran berikutnya.");
        if ($this->option('execute')) {
            $result = $history->prune($days, $scope);
            $this->info("{$result['deleted_batches']} batch dan {$result['deleted_recipients']} rincian penerima dibersihkan. Catatan pencegah kirim ganda tetap disimpan.");
        } else {
            $this->comment('Pratinjau saja. Tambahkan --execute untuk membersihkan.');
        }

        return self::SUCCESS;
    }
}
