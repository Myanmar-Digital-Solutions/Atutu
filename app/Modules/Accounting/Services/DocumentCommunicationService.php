<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Mail\DocumentMail;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentEvent;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Accounting\Support\DocumentPdf;
use App\Modules\Suite\Models\SuiteMember;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Getting a document in front of the person who has to read it, and keeping the
 * receipt of having done so.
 *
 * Three verbs: `send` hands a document over, `remind` asks again, `record` notes
 * anything that touched the document without leaving the desk. All three end in
 * one row on `accounting_document_events`, written whether or not the mail
 * server took the message — a send that failed quietly is the failure this table
 * exists to make loud. Delivery itself is guarded the same way the notification
 * mailer guards its own: a broken SMTP must never roll back the invoice the
 * merchant just issued.
 */
class DocumentCommunicationService
{
    public function __construct(private readonly TemplateService $templates) {}

    public function pdf(Document $document, ?DocumentTemplate $template = null): string
    {
        return DocumentPdf::render($document, $template ?? $this->templates->chooseFor($document));
    }

    public function filename(Document $document): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->kind.'-'.$document->number.'.pdf')
            ?? $document->number.'.pdf';
    }

    /**
     * @param  array<string, mixed>  $attributes  to, subject, body, template_id, message
     */
    public function send(Document $document, array $attributes = [], ?SuiteMember $actor = null): DocumentEvent
    {
        return $this->dispatch($document, DocumentEvent::KIND_SENT, $attributes, $actor);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function remind(Document $document, array $attributes = [], ?SuiteMember $actor = null): DocumentEvent
    {
        $event = $this->dispatch($document, DocumentEvent::KIND_REMINDED, $attributes, $actor, useReminderText: true);

        if (! $event->isFailure()) {
            $document->forceFill([
                'reminded_at' => now(),
                'reminder_count' => (int) $document->reminder_count + 1,
            ])->save();
        }

        return $event;
    }

    /**
     * Something that happened to the document but involved no message — a print,
     * a view, the fact that it was issued at all. Kept in the same table so the
     * history a merchant reads is one story rather than two.
     */
    public function record(Document $document, string $kind, array $attributes = []): DocumentEvent
    {
        $status = in_array((string) ($attributes['status'] ?? ''), DocumentEvent::STATUSES, true)
            ? (string) $attributes['status']
            : DocumentEvent::STATUS_SENT;

        return DocumentEvent::query()->create([
            'workspace_id' => $document->workspace_id,
            'document_id' => $document->id,
            'template_id' => $attributes['template_id'] ?? null,
            'kind' => in_array($kind, DocumentEvent::KINDS, true) ? $kind : DocumentEvent::KIND_VIEWED,
            'channel' => in_array((string) ($attributes['channel'] ?? ''), DocumentEvent::CHANNELS, true)
                ? (string) $attributes['channel']
                : DocumentEvent::CHANNEL_DESK,
            'to' => $this->text($attributes['to'] ?? null, 190),
            'subject' => $this->text($attributes['subject'] ?? null, 240),
            'body' => $this->text($attributes['body'] ?? null, 20000),
            'status' => $status,
            'error' => $this->text($attributes['error'] ?? null, 255),
            'created_by' => $attributes['created_by'] ?? null,
            // Only a message that actually left has a sent time. A failed one
            // keeps its place in the trail without claiming to have gone out.
            'sent_at' => $status === DocumentEvent::STATUS_SENT ? now() : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function dispatch(Document $document, string $kind, array $attributes, ?SuiteMember $actor, bool $useReminderText = false): DocumentEvent
    {
        $template = $this->templateFor($document, $attributes);
        $values = $this->templates->values($document);

        if ($document->party_id !== null && $document->party === null) {
            throw ValidationException::withMessages(['to' => 'This document has no contact to send to.']);
        }

        $to = trim((string) ($attributes['to'] ?? $document->party?->email ?? ''));

        if ($to !== '' && ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['to' => [$to.' is not an email address.']]);
        }

        $message = trim((string) ($attributes['message'] ?? ''));
        $subject = $this->templates->render($this->subjectFor($document, $template, $attributes, $useReminderText), $values);
        $body = $this->bodyFor($document, $template, $attributes, $values, $useReminderText);
        $body = $message === '' ? $body : trim($message."\n\n".$body);
        $channel = DocumentEvent::CHANNEL_EMAIL;

        // Recorded first as pending with the send's own words, so a message whose
        // dispatch dies half-way still has its content on file.
        $event = $this->record($document, $kind, [
            'channel' => $channel,
            'template_id' => $template?->id,
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
            'status' => DocumentEvent::STATUS_PENDING,
            'created_by' => $actor?->user_id,
        ]);

        if (! (bool) config('atutu.suite.documents.mail_enabled', true)) {
            $event->forceFill(['status' => DocumentEvent::STATUS_PENDING, 'error' => 'Mail is switched off on this deployment.'])->save();

            return $event->refresh();
        }

        if ($to === '') {
            $event->forceFill(['status' => DocumentEvent::STATUS_FAILED, 'error' => 'No email address to send to.'])->save();

            return $event->refresh();
        }

        try {
            Mail::to($to)->send(new DocumentMail(
                document: $document,
                subjectLine: $subject,
                greeting: $this->templates->render((string) $template?->greeting, $values),
                body: $body,
                terms: $this->templates->render((string) $template?->terms, $values),
                footer: $this->templates->render((string) $template?->footer, $values),
                pdfContents: $this->pdf($document, $template),
                pdfFilename: $this->filename($document),
            ));
        } catch (\Throwable $exception) {
            Log::warning('Document email failed.', [
                'document_id' => $document->id,
                'kind' => $kind,
                'error' => $exception->getMessage(),
            ]);

            $event->forceFill(['status' => DocumentEvent::STATUS_FAILED, 'error' => mb_substr($exception->getMessage(), 0, 255)])->save();

            return $event->refresh();
        }

        $event->forceFill(['status' => DocumentEvent::STATUS_SENT, 'sent_at' => now()])->save();

        if ($kind === DocumentEvent::KIND_SENT && $document->mailed_at === null) {
            $document->forceFill(['mailed_at' => now()])->save();
        }

        return $event;
    }

    private function templateFor(Document $document, array $attributes): ?DocumentTemplate
    {
        $id = (int) ($attributes['template_id'] ?? 0);

        if ($id <= 0) {
            return $this->templates->chooseFor($document);
        }

        $template = DocumentTemplate::query()
            ->where('workspace_id', $document->workspace_id)
            ->whereKey($id)
            ->first();

        if ($template === null) {
            throw ValidationException::withMessages(['template_id' => 'No such template in this workspace.']);
        }

        return $template;
    }

    private function subjectFor(Document $document, ?DocumentTemplate $template, array $attributes, bool $useReminderText): string
    {
        $explicit = trim((string) ($attributes['subject'] ?? ''));

        if ($explicit !== '') {
            return $explicit;
        }

        $fromTemplate = (string) ($useReminderText ? $template?->reminder_subject : $template?->subject);

        return trim($fromTemplate) !== ''
            ? $fromTemplate
            : ($useReminderText
                ? 'Still open: {kind} {number} from {company}'
                : '{kind} {number} from {company}');
    }

    /**
     * @param  array<string, string>  $values
     */
    private function bodyFor(Document $document, ?DocumentTemplate $template, array $attributes, array $values, bool $useReminderText): string
    {
        $explicit = trim((string) ($attributes['body'] ?? ''));

        if ($explicit !== '') {
            return $this->templates->render($explicit, $values);
        }

        $fromTemplate = trim((string) ($useReminderText ? $template?->reminder_body : $template?->body));

        if ($fromTemplate !== '') {
            return $this->templates->render($fromTemplate, $values);
        }

        return $this->templates->render($useReminderText
            ? "Our records show {kind} {number} is still unpaid.\n\nAmount outstanding: {balance}\nDue: {due_date}\n\nPlease arrange payment, or reply to this email if it has already been settled."
            : "Please find {kind} {number} attached.\n\nTotal: {total}\nDue: {due_date}\n\nThank you for your business.", $values);
    }

    private function text(mixed $value, int $max): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
