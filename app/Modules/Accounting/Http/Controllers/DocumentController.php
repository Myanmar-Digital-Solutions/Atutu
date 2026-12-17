<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentEvent;
use App\Modules\Accounting\Models\DocumentTemplate;
use App\Modules\Accounting\Services\DocumentCommunicationService;
use App\Modules\Accounting\Services\DocumentService;
use App\Modules\Accounting\Services\TemplateService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Estimates, invoices, bills and credit notes.
 *
 * A document is drafted, then issued: only an issued document posts to the ledger,
 * which is what keeps a half-written invoice out of the books.
 */
class DocumentController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, SavedViewService $views): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', Document::KINDS).',all'],
            'status' => ['nullable', 'string', 'in:open,draft,paid,overdue,void,all'],
            'party_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', 'integer'],
        ]);

        $view = $views->requested($workspace, $context->member(), SuiteSubjects::DOCUMENT, $validated['view'] ?? null);

        [$from, $to] = $this->period($request);

        $query = Document::query()
            ->with(['party', 'paidAccount'])
            // A list of expenses is read by what was bought, so the lines and
            // the accounts they landed in belong with the rows, not beside them.
            ->when(($validated['kind'] ?? 'all') === Document::KIND_EXPENSE,
                fn ($q) => $q->with('items.expenseAccount'))
            ->where('workspace_id', $workspace->id)
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->when(($validated['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $validated['kind']))
            ->when($validated['party_id'] ?? null, fn ($q, $id) => $q->where('party_id', (int) $id))
            ->when(($validated['q'] ?? null) !== null, function ($query) use ($validated) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $validated['q']).'%';

                // A merchant searches a document by what they typed on it or who
                // it went to, so the contact's own name belongs in the match.
                $query->where(static fn ($q) => $q
                    ->where('number', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhereHas('party', static fn ($party) => $party
                        ->where('name', 'like', $like)
                        ->orWhere('company', 'like', $like)));
            })
            ->when($this->statusFilter($validated['status'] ?? 'all'), fn ($q, $mode) => match ($mode) {
                'open' => $q->open(),
                'overdue' => $q->open()->where('balance', '>', 0)->whereDate('due_date', '<', now()->toDateString()),
                default => $q->where('status', $mode),
            });

        // The saved rows and the money beside them are read through the same
        // view, so the figures in the header always describe the list below.
        // The view's own sort belongs to the rows only: an aggregate cannot carry it.
        $views->filter($query, $view);

        $rows = $views->sort(clone $query, $view)->latest('id')->paginate($this->perPage($request));
        $totals = $query->clone()
            ->selectRaw('coalesce(sum(grand_total), 0) as grand_total, coalesce(sum(balance), 0) as balance')
            ->first();

        /*
         * What is owed and when it was due, split by how late it is. Read through
         * the same view as the rows above and from the same window, so the figures
         * shown over the table always describe the table beneath them.
         */
        $owed = static function (callable $narrow) use ($query): array {
            $row = $narrow($query->clone()->open()->where('balance', '>', 0))
                ->selectRaw('coalesce(sum(balance), 0) as owed, count(*) as documents')
                ->first();

            return ['amount' => (int) ($row->owed ?? 0), 'documents' => (int) ($row->documents ?? 0)];
        };

        $today = now()->toDateString();
        $within30 = now()->addDays(30)->toDateString();

        return response()->json($this->page(
            $rows,
            static fn (Document $document): array => BooksPayload::document($document),
            [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'value' => (int) ($totals->grand_total ?? 0),
                'outstanding' => (int) ($totals->balance ?? 0),
                'due_today' => $owed(static fn ($q) => $q->whereDate('due_date', '=', $today)),
                'due_soon' => $owed(static fn ($q) => $q
                    ->whereDate('due_date', '>', $today)
                    ->whereDate('due_date', '<=', $within30)),
                'overdue' => $owed(static fn ($q) => $q->whereDate('due_date', '<', $today)),
            ],
        ));
    }

    public function store(Request $request, SuiteContext $context, DocumentService $documents): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate($this->rules($request));

        $document = $documents->create(
            $workspace,
            $context->member(),
            $validated,
            array_values((array) ($validated['items'] ?? [])),
        );

        if (! empty($validated['issue'])) {
            $document = $documents->issue($workspace, $document, $context->member()->user_id);
        }

        return response()->json(['document' => BooksPayload::document($document->load('items', 'party'))], 201);
    }

    public function show(SuiteContext $context, TemplateService $templates, int $document): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'document' => BooksPayload::document($row->load([
                'items.taxRate', 'items.expenseAccount', 'items.incomeAccount', 'items.catalogItem',
                'party', 'paidAccount', 'journal.lines', 'payments', 'template',
            ])),
            // The story is short enough to travel with the document it explains,
            // and a merchant reading an invoice wants to see that it was sent.
            'events' => $row->events->map(static fn (DocumentEvent $event): array => BooksPayload::documentEvent($event))->all(),
            'template' => ($chosen = $templates->chooseFor($row)) === null
                ? null
                : BooksPayload::documentTemplate($chosen),
            'can_send' => $row->party !== null || $row->isExpense() || ! $row->isOpen(),
        ]);
    }

    /**
     * Put a document in front of the person it is addressed to.
     */
    public function send(
        Request $request,
        SuiteContext $context,
        DocumentCommunicationService $communication,
        int $document,
    ): JsonResponse {
        $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $validated = $request->validate([
            'to' => ['nullable', 'string', 'max:190'],
            'template_id' => ['nullable', 'integer'],
            'subject' => ['nullable', 'string', 'max:240'],
            'body' => ['nullable', 'string', 'max:8000'],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        if (! $row->isOpen() && $row->status !== Document::STATUS_SENT && ! $row->isExpense() && ! $row->isReversal()) {
            abort(422, 'Issue the document before sending it.');
        }

        $event = $communication->send($row, $validated, $context->member());

        return $this->sendResult($event, $row);
    }

    /**
     * Ask again, now — the manual half of what the schedule does on its own.
     */
    public function remind(
        Request $request,
        SuiteContext $context,
        DocumentCommunicationService $communication,
        int $document,
    ): JsonResponse {
        $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        if (! $row->isOpen() || (int) $row->balance <= 0) {
            abort(422, 'There is nothing outstanding on this document to remind anybody about.');
        }

        $validated = $request->validate([
            'to' => ['nullable', 'string', 'max:190'],
            'template_id' => ['nullable', 'integer'],
            'message' => ['nullable', 'string', 'max:4000'],
        ]);

        $event = $communication->remind($row, $validated, $context->member());

        return $this->sendResult($event, $row);
    }

    /**
     * A send that the mail server refused is reported as it happened: the status
     * code says the delivery failed, the message says why, and the event rides
     * along so the desk can show the trail either way.
     */
    private function sendResult(DocumentEvent $event, Document $document): JsonResponse
    {
        $payload = [
            'event' => BooksPayload::documentEvent($event),
            'document' => BooksPayload::document($document->fresh()->load('party', 'template')),
        ];

        if ($event->isFailure()) {
            $payload['message'] = $event->error ?? 'The message could not be delivered.';
        }

        return response()->json($payload, $event->isFailure() ? 502 : 200);
    }

    /**
     * The document as paper: rendered now, in the template the send path would
     * have picked, and noted as printed so the history knows it left the desk.
     */
    public function pdf(
        Request $request,
        SuiteContext $context,
        DocumentCommunicationService $communication,
        int $document,
    ): Response {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $validated = $request->validate([
            'template_id' => ['nullable', 'integer'],
            'record' => ['nullable', 'boolean'],
        ]);

        $template = ($validated['template_id'] ?? null) === null
            ? null
            : $this->find($context, DocumentTemplate::class, (int) $validated['template_id'], 'No such template in this workspace.');

        if (! empty($validated['record'])) {
            $communication->record($row, DocumentEvent::KIND_PRINTED, [
                'channel' => DocumentEvent::CHANNEL_PRINT,
                'template_id' => $template?->id,
                'created_by' => $context->member()?->user_id,
            ]);
        }

        return response($communication->pdf($row, $template), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$communication->filename($row).'"',
        ]);
    }

    /**
     * The messages that went out, oldest first.
     */
    public function events(SuiteContext $context, int $document): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'data' => $row->events()->latest('id')->limit(100)->get()
                ->map(static fn (DocumentEvent $event): array => BooksPayload::documentEvent($event))
                ->all(),
        ]);
    }

    public function update(Request $request, SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $validated = $request->validate($this->rules($request, false));

        $items = array_key_exists('items', $validated)
            ? array_values((array) $validated['items'])
            : null;

        unset($validated['items'], $validated['issue'], $validated['kind']);

        $updated = $documents->update($workspace, $row, $validated, $items);

        return response()->json(['document' => BooksPayload::document($updated->load('items', 'party'))]);
    }

    public function issue(SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'document' => BooksPayload::document($documents->issue($workspace, $row, $context->member()->user_id)->load('items', 'party')),
        ]);
    }

    public function void(SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'document' => BooksPayload::document($documents->void($workspace, $row, $context->member()->user_id)->load('items', 'party')),
        ]);
    }

    /**
     * Reduce what is owed instead of deleting the evidence it was ever owed.
     *
     * The service decides whether that is a credit note or a debit note; the
     * side the original sits on settles it, not the caller.
     */
    public function note(
        Request $request,
        SuiteContext $context,
        DocumentService $documents,
        int $document,
    ): JsonResponse {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $validated = $request->validate([
            'issue_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.accounting_item_id' => ['nullable', 'integer'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer'],
        ]);

        $items = $validated['items'] ?? null;

        if ($items === null && isset($validated['amount'])) {
            $items = [[
                'description' => 'Against '.$row->number,
                'quantity' => 1,
                'unit_price' => (int) $validated['amount'],
            ]];
        }

        $note = $documents->note(
            $workspace,
            $row,
            $context->member(),
            $validated,
            $items === null ? null : array_values((array) $items),
        );

        return response()->json([
            'document' => BooksPayload::document($note->load('items', 'party')),
            'original' => BooksPayload::document($row->fresh()->load('party')),
        ], 201);
    }

    /**
     * The customer said yes or no; the estimate is worth nothing until they do.
     */
    public function decide(SuiteContext $context, DocumentService $documents, int $document, bool $accepted): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'document' => BooksPayload::document($documents->decide($row, $accepted)->load('items', 'party')),
        ]);
    }

    public function accept(SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        return $this->decide($context, $documents, $document, true);
    }

    public function reject(SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        return $this->decide($context, $documents, $document, false);
    }

    public function convert(SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $invoice = $documents->convert($workspace, $row, $context->member());

        return response()->json(['document' => BooksPayload::document($invoice->load('items', 'party'))], 201);
    }

    /**
     * Re-label the documents whose due date has passed.
     */
    public function markOverdue(SuiteContext $context, DocumentService $documents): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);

        return response()->json(['marked' => $documents->markOverdue($workspace)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'kind' => [$presence, 'string', 'in:'.implode(',', Document::KINDS)],
            // An expense is money already out of a drawer, and a taxi driver is
            // not a contact worth keeping; every other kind has to say who owes
            // or who is owed.
            'party_id' => [
                $create
                    ? Rule::requiredIf(fn (): bool => (string) $request->input('kind') !== Document::KIND_EXPENSE)
                    : 'sometimes',
                'nullable',
                'integer',
            ],
            'paid_account_id' => ['nullable', 'integer'],
            'price_list_id' => ['nullable', 'integer'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => [$create ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*.item_id' => ['nullable', 'integer'],
            'items.*.accounting_item_id' => ['nullable', 'integer'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:40'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['nullable', 'integer', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer'],
            'items.*.expense_account_id' => ['nullable', 'integer'],
            'items.*.income_account_id' => ['nullable', 'integer'],
            'issue' => ['sometimes', 'boolean'],
        ];
    }

    private function statusFilter(string $status): ?string
    {
        return $status === 'all' ? null : $status;
    }
}
