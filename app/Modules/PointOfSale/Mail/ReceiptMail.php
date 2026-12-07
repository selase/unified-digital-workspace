<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A till receipt by email. It carries the receipt as plain data rather than the sale model, because a queue
 * worker does not have the organisation's database connection set up to load it again.
 */
final class ReceiptMail extends Mailable implements ShouldQueue
{
    use Queueable;

    /** @param  array<string, mixed>  $receipt */
    public function __construct(public readonly array $receipt, public readonly string $webUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->receipt['is_refund'] ? 'Refund ' : 'Receipt ').$this->receipt['number'].' from '.$this->receipt['business']['name']);
    }

    public function content(): Content
    {
        return new Content(view: 'point-of-sale::emails.receipt');
    }
}
