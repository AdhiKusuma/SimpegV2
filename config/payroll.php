<?php

return [
    // Initial reference values; saved payroll_tukin_indices override these
    // for the same branch/month in the two-sheet XLSX export only.
    // TUKIN!A3:C31, workbook Gaji November 26 tukin 25%.
    // These are November indices (column C), not prior-month columns G/H
    // or column D, which divides an already fractional index by 100 again.
    'tukin_indices' => [
        '2026-11' => [
            '000' => 0.95, '001' => 0.90, '002' => 0.80, '003' => 1.05,
            '004' => 0.80, '005' => 1.05, '006' => 1.05, '007' => 0.85,
            '008' => 0.80, '009' => 0.75, '010' => 0.80, '011' => 0.65,
            '012' => 1.00, '013' => 0.75, '014' => 0.70, '015' => 0.85,
            '016' => 1.00, '017' => 0.95, '018' => 1.05, '019' => 1.05,
            '020' => 0.80, '021' => 0.75, '022' => 0.95, '023' => 0.90,
            '024' => 0.80, '025' => 0.90, '026' => 0.75, '027' => 0.85,
            '028' => 0.80,
        ],
    ],

    // Keep production cleanup opt-in. Local/testing keeps the feature available
    // for development databases without requiring a deployment setting.
    'allow_production_history_cleanup' => (bool) env('PAYROLL_PRODUCTION_HISTORY_CLEANUP', false),
];
