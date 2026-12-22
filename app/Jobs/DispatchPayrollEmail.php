<?php

namespace App\Jobs;

use App\Services\PayrollEmailService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DispatchPayrollEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct()
    {
        $this->onConnection('payroll-mail')->onQueue('payroll-mail');
    }

    public function handle(PayrollEmailService $emails): void
    {
        $emails->processNext();
    }
}
