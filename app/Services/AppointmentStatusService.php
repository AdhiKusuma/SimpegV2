<?php

namespace App\Services;

use App\Models\Legacy\TbAngkat;
use App\Models\Legacy\TbPegawai;
use Illuminate\Support\Facades\DB;

final class AppointmentStatusService
{
    public function effectiveAppointment(string $employeeId): ?TbAngkat
    {
        // The destination ID owns the appointment. Only genuinely old rows
        // without a destination ID may fall back to the source employee ID.
        return TbAngkat::query()
            ->whereRaw("COALESCE(NULLIF(TRIM(id_peg_baru), ''), TRIM(id_peg)) = ?", [$employeeId])
            ->whereIn('jns_mutasi', ['Kontrak', 'Calon Pegawai', 'Tetap'])
            ->whereDate('tmt', '<=', today()->toDateString())
            ->orderByDesc('tmt')->orderByDesc('tgl_mutasi')->orderByDesc('id_angkat')
            ->first();
    }

    public function preview(string $employeeId): ?array
    {
        $employee = TbPegawai::query()->find($employeeId);
        if (! $employee) {
            return null;
        }
        $tracking = DB::table('employee_appointment_statuses')->where('employee_id', $employeeId)->first();
        $appointment = $this->effectiveAppointment($employeeId);
        $target = $appointment?->jns_mutasi;
        if (! $appointment) {
            // Do not overwrite a later manual correction with an old snapshot.
            if (! $tracking || $employee->status_kepeg !== $tracking->applied_status) {
                return null;
            }
            $target = $tracking->original_status;
        }

        return ['employee_id' => $employeeId, 'before' => $employee->status_kepeg, 'after' => $target, 'appointment_id' => $appointment?->id_angkat];
    }

    public function sync(string $employeeId, bool $enroll = false): bool
    {
        return DB::transaction(function () use ($employeeId, $enroll): bool {
            $employee = TbPegawai::query()->whereKey($employeeId)->lockForUpdate()->first();
            if (! $employee) {
                return false;
            }
            $hasAppointments = TbAngkat::query()
                ->whereRaw("COALESCE(NULLIF(TRIM(id_peg_baru), ''), TRIM(id_peg)) = ?", [$employeeId])
                ->whereIn('jns_mutasi', ['Kontrak', 'Calon Pegawai', 'Tetap'])->exists();
            if ($enroll && $hasAppointments) {
                $previous = DB::table('employee_appointment_statuses')->where('employee_id', $employeeId)->first();
                if ($previous && $previous->applied_status !== $employee->status_kepeg) {
                    // A manual correction becomes the new rollback baseline
                    // when an administrator starts another appointment flow.
                    DB::table('employee_appointment_statuses')->where('employee_id', $employeeId)->update([
                        'original_status' => $employee->status_kepeg, 'applied_status' => $employee->status_kepeg,
                        'appointment_id' => null, 'updated_at' => now(),
                    ]);
                }
                DB::table('employee_appointment_statuses')->insertOrIgnore([
                    'employee_id' => $employeeId, 'original_status' => $employee->status_kepeg,
                    'applied_status' => $employee->status_kepeg, 'appointment_id' => null, 'updated_at' => now(),
                ]);
            }
            $change = $this->preview($employeeId);
            if (! $change) {
                return false;
            }
            $tracking = DB::table('employee_appointment_statuses')->where('employee_id', $employeeId)->first();
            if ($change['appointment_id'] !== null || $hasAppointments) {
                DB::table('employee_appointment_statuses')->updateOrInsert(['employee_id' => $employeeId], [
                    'original_status' => $tracking ? $tracking->original_status : $change['before'],
                    'applied_status' => $change['after'],
                    'appointment_id' => $change['appointment_id'],
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('employee_appointment_statuses')->where('employee_id', $employeeId)->delete();
            }
            if ($change['before'] === $change['after']) {
                return false;
            }
            // Employment type only. Never reactivate staff, alter their ID,
            // office, payroll, or original start date as a side effect.
            $employee->update(['status_kepeg' => $change['after']]);

            return true;
        });
    }
}
