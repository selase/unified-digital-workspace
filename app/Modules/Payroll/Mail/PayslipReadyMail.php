<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Tells an employee a payslip is ready. It carries no amounts: the payslip is read after signing in. */
final class PayslipReadyMail extends Mailable
{
    public function __construct(
        public readonly string $name,
        public readonly string $organisation,
        public readonly string $period,
        public readonly string $payDate,
        public readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your payslip for {$this->period} is ready");
    }

    public function content(): Content
    {
        return new Content(markdown: 'payroll::emails.payslip-ready');
    }
}
