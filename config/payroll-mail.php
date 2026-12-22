<?php

return [
    'bounce' => [
        'enabled' => (bool) env('PAYROLL_BOUNCE_ENABLED', false),
        'host' => env('PAYROLL_BOUNCE_HOST'),
        'port' => (int) env('PAYROLL_BOUNCE_PORT', 993),
        'username' => env('PAYROLL_BOUNCE_USERNAME', env('MAIL_USERNAME')),
        'password' => env('PAYROLL_BOUNCE_PASSWORD', env('MAIL_PASSWORD')),
        'folder' => env('PAYROLL_BOUNCE_FOLDER', 'INBOX'),
        'address' => env('PAYROLL_BOUNCE_ADDRESS', env('MAIL_FROM_ADDRESS')),
    ],
];
