<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Services\DocumentService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
            'view' => ['nullable', 'integer'],
        ]);

        $view = $views->requested($workspace, $context->member(), SuiteSubjects::DOCUMENT, $validated['view'] ?? null);

        [$from, $to] = $this->period($request);

        $query = Document::query()
            ->with('party')
            ->where('workspace_id', $workspace->id)
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->when(($validated['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $validated['kind']))
            ->when($validated['party_id'] ?? null, fn ($q, $id) => $q->where('party_id', (int) $id))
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
        $totals = $query->selectRaw('coalesce(sum(grand_total), 0) as grand_total, coalesce(sum(balance), 0) as balance')->first();

        return response()->json($this->page(
            $rows,
            static fn (Document $document): array => BooksPayload::document($document),
            [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'value' => (int) ($totals->grand_total ?? 0),
                'outstanding' => (int) ($totals->balance ?? 0),
            ],
        ));
    }

    public function store(Request $request, SuiteContext $context, DocumentService $documents): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate($this->rules());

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

    public function show(SuiteContext $context, int $document): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');

        return response()->json([
            'document' => BooksPayload::document($row->load('items.taxRate', 'party', 'journal.lines', 'payments')),
        ]);
    }

    public function update(Request $request, SuiteContext $context, DocumentService $documents, int $document): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Document::class, $document, 'No such document in this workspace.');
        $validated = $request->validate($this->rules(false));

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
     */
    public function creditNote(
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
            'items.*.description' => ['required_with:items', 'string', 'max:255'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required_with:items', 'integer', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer'],
        ]);

        $items = $validated['items'] ?? null;

        if ($items === null && isset($validated['amount'])) {
            $items = [[
                'description' => 'Credit for '.$row->number,
                'quantity' => 1,
                'unit_price' => (int) $validated['amount'],
            ]];
        }

        $note = $documents->creditNote(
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
    private function rules(bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return [
            'kind' => [$presence, 'string', 'in:'.implode(',', Document::KINDS)],
            'party_id' => [$presence, 'integer'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'items' => [$create ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*.item_id' => ['nullable', 'integer'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:40'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'integer', 'min:0'],
            'items.*.tax_rate_id' => ['nullable', 'integer'],
            'items.*.expense_account_id' => ['nullable', 'integer'],
            'issue' => ['sometimes', 'boolean'],
        ];
    }

    private function statusFilter(string $status): ?string
    {
        return $status === 'all' ? null : $status;
    }
}
