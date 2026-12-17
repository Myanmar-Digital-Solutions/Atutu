<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The words a document is sent with, written once and merged onto every one.
 *
 * A template is not a second copy of the document: it holds the greeting, the
 * terms and the footer a merchant types into every PDF and email, and the
 * reminder rhythm that document kind should follow. Rendering substitutes the
 * braces in the template with live values from the document; anything the
 * template asks for that the document cannot answer is left as the empty
 * string rather than a broken token, because a half-replaced PDF goes out to a
 * customer.
 */
class TemplateService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?DocumentTemplate $template = null): DocumentTemplate
    {
        $name = trim((string) ($attributes['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'A template needs a name.']);
        }

        $kind = in_array((string) ($attributes['kind'] ?? ''), Document::KINDS, true)
            ? (string) $attributes['kind']
            : DocumentTemplate::KIND_ANY;
        $isDefault = (bool) ($attributes['is_default'] ?? false);

        $template ??= new DocumentTemplate(['workspace_id' => $workspace->id]);
        $template->workspace_id = $workspace->id;
        $template->fill([
            'name' => $name,
            'kind' => $kind,
            'subject' => trim((string) ($attributes['subject'] ?? '')),
            'greeting' => (string) ($attributes['greeting'] ?? ''),
            'body' => (string) ($attributes['body'] ?? ''),
            'terms' => (string) ($attributes['terms'] ?? ''),
            'footer' => (string) ($attributes['footer'] ?? ''),
            'reminder_subject' => trim((string) ($attributes['reminder_subject'] ?? '')),
            'reminder_body' => (string) ($attributes['reminder_body'] ?? ''),
        ]);
        $template->layout = in_array((string) ($attributes['layout'] ?? ''), DocumentTemplate::LAYOUTS, true)
            ? (string) $attributes['layout']
            : 'classic';
        $template->paper_size = in_array((string) ($attributes['paper_size'] ?? ''), DocumentTemplate::PAPER_SIZES, true)
            ? (string) $attributes['paper_size']
            : 'a4';
        $template->is_default = $isDefault;
        $template->is_active = (bool) ($attributes['is_active'] ?? true);
        $template->remind_before = max(0, (int) ($attributes['remind_before'] ?? $template->remind_before ?? 0));
        $template->remind_every = max(1, (int) ($attributes['remind_every'] ?? $template->remind_every ?? 7));
        $template->reminders_max = max(0, (int) ($attributes['reminders_max'] ?? $template->reminders_max ?? 2));
        $template->save();

        // One default per kind: making this one the default clears whichever
        // template of the same kind held the mark before it.
        if ($isDefault) {
            DocumentTemplate::query()
                ->where('workspace_id', $workspace->id)
                ->where('kind', $kind)
                ->whereKeyNot($template->id)
                ->update(['is_default' => false]);
        }

        return $template->refresh();
    }

    public function archive(SuiteWorkspace $workspace, DocumentTemplate $template): DocumentTemplate
    {
        $template->update(['is_active' => false, 'is_default' => false]);

        return $template;
    }

    /**
     * @return Collection<int, DocumentTemplate>
     */
    public function list(SuiteWorkspace $workspace, ?string $kind = null, string $status = 'active', ?string $search = null): Collection
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $search).'%';

        return DocumentTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->when($kind !== null && $kind !== 'all', fn ($query) => $query->whereIn('kind', [$kind, DocumentTemplate::KIND_ANY]))
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->when($search !== null && $search !== '', static fn ($query) => $query
                ->where(static fn ($inner) => $inner
                    ->where('name', 'like', $like)
                    ->orWhere('subject', 'like', $like)
                    ->orWhere('body', 'like', $like)))
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get();
    }

    /**
     * The template a document should be sent with: the one it already carries,
     * else the kind's default, else the catch-all default, else nothing — and a
     * document sent without a template is still a document, just an unstyled one.
     */
    public function chooseFor(Document $document): ?DocumentTemplate
    {
        if ($document->template_id !== null && $document->template !== null) {
            return $document->template;
        }

        return DocumentTemplate::query()
            ->where('workspace_id', $document->workspace_id)
            ->active()
            ->forKind($document->kind)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->first();
    }

    public function values(Document $document): array
    {
        $workspace = $document->workspace ?? SuiteWorkspace::query()->find($document->workspace_id);

        return [
            'company' => (string) ($workspace?->name ?? config('app.name', 'Atutu')),
            'contact_name' => (string) ($workspace?->owner?->name ?? $workspace?->name ?? ''),
            'number' => (string) $document->number,
            'kind' => $document->kindLabel(),
            'issue_date' => $document->issue_date?->format('Y-m-d') ?? '',
            'due_date' => $document->due_date?->format('Y-m-d') ?? '',
            'total' => Money::price((int) $document->grand_total),
            'balance' => Money::price((int) $document->balance),
            'reference' => (string) $document->reference,
            'notes' => (string) $document->notes,
        ];
    }

    public function render(?string $text, array $values): string
    {
        return (string) preg_replace_callback(
            '/\{([a-z_]+)\}/',
            static fn (array $match): string => isset($values[$match[1]])
                ? (string) $values[$match[1]]
                : (string) $match[0],
            (string) $text,
        );
    }
}
