<?php

namespace App\Modules\Accounting\Mail;

use App\Modules\Accounting\Models\Document;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The document as its sender meant it: the template's words, the PDF as it
 * renders today, and the same file the desk shows.
 */
class DocumentMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Document $document,
        public readonly string $subjectLine,
        public readonly string $greeting,
        public readonly string $body,
        public readonly string $terms,
        public readonly string $footer,
        public readonly string $pdfContents,
        public readonly string $pdfFilename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.document');
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return $this->pdfContents === ''
            ? []
            : [Attachment::fromData($this->pdfFilename, fn () => $this->pdfContents)->mime('application/pdf')];
    }
}
