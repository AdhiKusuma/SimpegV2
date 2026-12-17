<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class EmployeePositionMapping
{
    /** Exact office only: a three-digit legacy code denotes the head office. */
    public static function officeCodes(string $code): array
    {
        $code = trim($code);
        if (preg_match('/^\d{3}$/', $code)) {
            return [$code, $code.'000'];
        }
        if (preg_match('/^\d{3}000$/', $code)) {
            return [$code, substr($code, 0, 3)];
        }

        return [$code];
    }

    /** Aliases are internal constants supplied by controllers, never user input. */
    public static function joinMaster(Builder|QueryBuilder $query, string $job, string $master, string $office): void
    {
        $query->leftJoin("tb_kantor as {$office}", function ($join) use ($job, $office): void {
            $join->whereRaw("{$office}.kode_kantor_detail = (SELECT mapped.kode_kantor_detail FROM tb_kantor AS mapped
                WHERE TRIM(mapped.kode_kantor_detail) = TRIM({$job}.unit_kerja)
                    OR (LENGTH(TRIM({$job}.unit_kerja)) = 3
                        AND SUBSTR(mapped.kode_kantor_detail, 1, 3) = TRIM({$job}.unit_kerja)
                        AND SUBSTR(mapped.kode_kantor_detail, 4) = '000')
                ORDER BY LENGTH(mapped.kode_kantor_detail) LIMIT 1)");
        });
        $query->leftJoin("tb_master_jabatan as {$master}", function ($join) use ($job, $master, $office): void {
            $join->on("{$master}.kode_jabatan", '=', DB::raw("(SELECT resolved.kode_jabatan
                FROM tb_master_jabatan AS resolved
                WHERE (NULLIF(TRIM({$job}.jabatan), '') IS NOT NULL
                    AND LOWER(TRIM(resolved.nama_jabatan)) = LOWER(TRIM({$job}.jabatan))
                    AND UPPER(TRIM(resolved.lingkup)) = CASE
                        WHEN UPPER(TRIM({$office}.level)) IN ('KP', 'KANWIL') THEN UPPER(TRIM({$office}.level))
                        WHEN UPPER(TRIM({$office}.level)) IN ('KW', 'WILAYAH')
                            OR UPPER(TRIM({$office}.nama_kantor)) LIKE '%WILAYAH%'
                            OR UPPER(TRIM({$office}.nama_kantor)) LIKE '%KANWIL%' THEN 'KANWIL'
                        WHEN {$office}.kode_cabang = '000' THEN 'KP'
                        ELSE 'KC' END)
                    OR (NULLIF(TRIM({$job}.jabatan), '') IS NULL AND resolved.kode_jabatan = {$job}.kode_jabatan)
                ORDER BY resolved.kode_jabatan LIMIT 1)"));
        });
    }
}
