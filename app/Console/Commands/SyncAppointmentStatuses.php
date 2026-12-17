<?php

namespace App\Console\Commands;

use App\Models\Legacy\TbPegawai;
use App\Services\AppointmentStatusService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncAppointmentStatuses extends Command
{
    protected $signature = 'employees:sync-appointment-status {--employee= : Batasi ke ID pegawai} {--tracked : Hanya pegawai yang sudah dikelola sinkronisasi} {--execute : Simpan perubahan, default hanya preview}';

    protected $description = 'Sinkronkan status kepegawaian dengan pengangkatan terbaru yang TMT-nya sudah berlaku';

    public function handle(AppointmentStatusService $service): int
    {
        $count = 0;
        $execute = (bool) $this->option('execute');
        $query = TbPegawai::query()->when($this->option('employee'), fn ($query, $id) => $query->where('id_peg', $id));
        if ($this->option('tracked')) {
            $query->whereIn('id_peg', DB::table('employee_appointment_statuses')->select('employee_id'));
        }
        foreach ($query->orderBy('id_peg')->lazy(200) as $employee) {
            if ($execute) {
                $count += (int) $service->sync((string) $employee->id_peg, ! $this->option('tracked'));
            } else {
                $change = $service->preview((string) $employee->id_peg);
                if ($change && $change['before'] !== $change['after']) {
                    $this->line($change['employee_id'].': '.($change['before'] ?? '(kosong)').' → '.($change['after'] ?? '(kosong)'));
                    $count++;
                }
            }
        }
        $this->info(($execute ? 'Tersinkron: ' : 'Preview perubahan: ').$count.' pegawai.');
        if (! $execute) {
            $this->comment('Belum ada data diubah. Tambahkan --execute untuk menyimpan.');
        }

        return self::SUCCESS;
    }
}
