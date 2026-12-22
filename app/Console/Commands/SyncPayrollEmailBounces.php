<?php

namespace App\Console\Commands;

use App\Services\PayrollBounceService;
use Illuminate\Console\Command;
use RuntimeException;

class SyncPayrollEmailBounces extends Command
{
    protected $signature = 'payroll:sync-email-bounces';

    protected $description = 'Membaca laporan gagal antar slip gaji dari IMAP, maksimal 50 UID per proses';

    public function handle(PayrollBounceService $bounces): int
    {
        try {
            $result = $bounces->sync();
            $this->info($result['status'] === 'disabled' ? 'Pemantauan bounce belum diaktifkan.' : "Pemantauan bounce: {$result['status']}; {$result['updated']} status diperbarui.");

            return self::SUCCESS;
        } catch (RuntimeException $error) {
            $this->error('Pemantauan bounce gagal: '.$error->getMessage().'. Periksa konfigurasi IMAP/ekstensi dan migrasi.');

            return self::FAILURE;
        }
    }
}
