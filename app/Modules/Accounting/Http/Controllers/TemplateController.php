<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Accounting\Services\DocumentCommunicationService;
use App\Modules\Accounting\Services\TemplateService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The wording a workspace sends its documents out in.
 *
 * Templates are read by the send path rather than by the desk list alone, so the
 * payload here stays small: what the template says, which kind it speaks to, and
 * how often it chases.
 */
class TemplateController extends AccountingController
{
    public function __construct(
        private readonly TemplateService $templates,
        private readonly DocumentCommunicationService $communication,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:all,'.implode(',', Document::KINDS).',any'],
            'status' => ['nullable', 'string', 'in:active,archived,all'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $rows = $this->templates->list($workspace, $validated['kind'] ?? null, $validated['status'] ?? 'active', $validated['q'] ?? null);

        return response()->json([
            'data' => $rows->map(static fn (DocumentTemplate $template): array => BooksPayload::documentTemplate($template))->all(),
            'meta' => [
                'total' => $rows->count(),
                'max' => (int) config('atutu.suite.documents.templates_max', 20),
                'layouts' => DocumentTemplate::LAYOUTS,
                'paper_sizes' => DocumentTemplate::PAPER_SIZES,
                'kinds' => Document::KINDS,
                'merge_fields' => DocumentTemplate::MERGE_FIELDS,
            ],
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $this->guardCount($workspace);

        $template = $this->templates->save($workspace, $request->validate($this->rules()));

        return response()->json(['template' => BooksPayload::documentTemplate($template)], 201);
    }

    public function update(Request $request, SuiteContext $context, int $template): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, DocumentTemplate::class, $template, 'No such template in this workspace.');

        return response()->json(['template' => BooksPayload::documentTemplate($this->templates->save($workspace, $request->validate($this->rules(false)), $row))]);
    }

    public function archive(SuiteContext $context, int $template): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, DocumentTemplate::class, $template, 'No such template in this workspace.');

        return response()->json(['template' => BooksPayload::documentTemplate($this->templates->archive($workspace, $row))]);
    }

    /**
     * The template's own words with a real document poured into them, so a
     * merchant can see what a customer will read before sending it.
     */
    public function preview(Request $request, SuiteContext $context, int $template): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'document_id' => ['required', 'integer'],
        ]);
        $row = $this->find($context, DocumentTemplate::class, $template, 'No such template in this workspace.');
        $document = $this->find($context, Document::class, (int) $validated['document_id'], 'No such document in this workspace.');

        $values = $this->templates->values($document);

        return response()->json([
            'data' => [
                'subject' => $this->templates->render($row->subject, $values),
                'greeting' => $this->templates->render($row->greeting, $values),
                'body' => $this->templates->render($row->body, $values),
                'terms' => $this->templates->render($row->terms, $values),
                'footer' => $this->templates->render($row->footer, $values),
                'reminder_subject' => $this->templates->render($row->reminder_subject, $values),
                'reminder_body' => $this->templates->render($row->reminder_body, $values),
            ],
        ]);
    }

    /**
     * What the send path would pick for a document — the template a merchant
     * never chose but gets anyway.
     */
    public function chosen(SuiteContext $context, int $document): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $template = $this->templates->chooseFor($row);

        return response()->json([
            'data' => $template === null ? null : BooksPayload::documentTemplate($template),
        ]);
    }

    private function guardCount(SuiteWorkspace $workspace): void
    {
        $max = (int) config('atutu.suite.documents.templates_max', 20);

        if ($max > 0 && DocumentTemplate::query()->where('workspace_id', $workspace->id)->count() >= $max) {
            abort(422, 'This workspace already keeps '.$max.' templates. Archive one before adding another.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:2', 'max:80'],
            'kind' => ['nullable', 'string', 'in:'.implode(',', Document::KINDS).',any'],
            'subject' => ['nullable', 'string', 'max:240'],
            'greeting' => ['nullable', 'string', 'max:2000'],
            'body' => ['nullable', 'string', 'max:8000'],
            'terms' => ['nullable', 'string', 'max:4000'],
            'footer' => ['nullable', 'string', 'max:2000'],
            'layout' => ['nullable', 'string', 'in:'.implode(',', DocumentTemplate::LAYOUTS)],
            'paper_size' => ['nullable', 'string', 'in:'.implode(',', DocumentTemplate::PAPER_SIZES)],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'reminder_subject' => ['nullable', 'string', 'max:240'],
            'reminder_body' => ['nullable', 'string', 'max:8000'],
            'remind_before' => ['nullable', 'integer', 'min:0', 'max:90'],
            'remind_every' => ['nullable', 'integer', 'min:1', 'max:90'],
            'reminders_max' => ['nullable', 'integer', 'min:0', 'max:12'],
        ];
    }
}
