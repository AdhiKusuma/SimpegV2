<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

class PayrollSlipMail extends Mailable
{
    public function __construct(public array $template, public ?string $pdf = null, public string $filename = 'Slip-Gaji.pdf', public bool $isTest = false) {}

    public function build(): static
    {
        $this->subject(($this->isTest ? '[UJI TEMPLATE] ' : '').$this->template['subject'])
            ->view('mail.payroll-slip', ['template' => $this->template, 'isTest' => $this->isTest]);
        if ($this->pdf !== null) {
            $this->attachData($this->pdf, $this->filename, ['mime' => 'application/pdf']);
        }

        return $this;
    }
}
