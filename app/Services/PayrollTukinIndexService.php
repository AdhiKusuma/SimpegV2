<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PayrollTukinIndexService
{
    /** Ratios for the selected month only. Never copy a different month's index. */
    public function forPeriod(int $year, int $month): array
    {
        $indices = config('payroll.tukin_indices.'.sprintf('%04d-%02d', $year, $month), []);
        if (! Schema::hasTable('payroll_tukin_indices')) {
            return $indices;
        }

        foreach (DB::table('payroll_tukin_indices')->where('tahun', $year)->where('bulan', $month)->get() as $row) {
            $indices[$row->branch_code] = (float) $row->percentage / 100;
        }

        return $indices;
    }
}
