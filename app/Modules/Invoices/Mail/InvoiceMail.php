<?php

namespace App\Modules\Invoices\Mail;

use App\Modules\Invoices\Support\InvoiceDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class InvoiceMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly InvoiceDocument $document,
        public readonly string $pdf,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->document->serviceLabel.' receipt '.$this->document->number,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.invoice',
            with: [
                'document' => $this->document,
            ],
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdf, $this->filename())
                ->withMime('application/pdf'),
        ];
    }

    public function filename(): string
    {
        return Str::slug($this->document->service.'-'.$this->document->number).'.pdf';
    }
}
