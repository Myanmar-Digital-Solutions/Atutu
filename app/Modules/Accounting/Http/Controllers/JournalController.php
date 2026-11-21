<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Services\JournalService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The journals: what the books recorded and why.
 *
 * Anything the merchant types here is a manual posting; everything else arrives
 * from a document, a payment or the wallet feed and says so in `source`.
 */
class JournalController extends AccountingController
{
    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'source' => ['nullable', 'string', 'in:'.implode(',', Journal::SOURCES).',all'],
            'account_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        [$from, $to] = $this->period($request);

        $query = Journal::query()
            ->with('lines.account')
            ->where('workspace_id', $workspace->id)
            ->whereDate('posted_on', '>=', $from->toDateString())
            ->whereDate('posted_on', '<=', $to->toDateString())
            ->when(($validated['source'] ?? 'all') !== 'all', fn ($q) => $q->where('source', $validated['source']))
            ->when($validated['q'] ?? null, function ($query) use ($validated) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $validated['q']).'%';

                $query->where(static fn ($q) => $q->where('reference', 'like', $like)->orWhere('memo', 'like', $like));
            });

        if (isset($validated['account_id'])) {
            $query->whereHas('lines', fn ($q) => $q->where('account_id', (int) $validated['account_id']));
        }

        $rows = $query->latest('posted_on')->latest('id')->paginate($this->perPage($request));

        return response()->json($this->page(
            $rows,
            static fn (Journal $journal): array => BooksPayload::journal($journal),
            ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ));
    }

    public function store(Request $request, SuiteContext $context, JournalService $journals): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'posted_on' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:60'],
            'memo' => ['nullable', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:2', 'max:100'],
            'lines.*.account_id' => ['required', 'integer'],
            'lines.*.debit' => ['nullable', 'integer', 'min:0'],
            'lines.*.credit' => ['nullable', 'integer', 'min:0'],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
        ]);

        $journal = $journals->post($workspace, $validated, array_map(
            static fn (array $line): array => [
                'account' => (int) $line['account_id'],
                'debit' => (int) ($line['debit'] ?? 0),
                'credit' => (int) ($line['credit'] ?? 0),
                'memo' => $line['memo'] ?? null,
            ],
            array_values((array) $validated['lines']),
        ));

        return response()->json(['journal' => BooksPayload::journal($journal)], 201);
    }

    public function show(SuiteContext $context, int $journal): JsonResponse
    {
        $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Journal::class, $journal, 'No such journal in this workspace.');

        return response()->json(['journal' => BooksPayload::journal($row->load('lines.account', 'reversedBy'))]);
    }

    /**
     * Reverse a posting. The original stays, because it happened.
     */
    public function void(SuiteContext $context, JournalService $journals, int $journal): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Journal::class, $journal, 'No such journal in this workspace.');

        if (in_array($row->source, [Journal::SOURCE_INVOICE, Journal::SOURCE_BILL, Journal::SOURCE_PAYMENT, Journal::SOURCE_CREDIT_NOTE], true)) {
            return response()->json(['message' => 'Void the '.$row->source.' that created this journal instead of the journal itself.'], 422);
        }

        $reversal = $journals->void($workspace, $row, $context->member()->user_id);

        return response()->json([
            'journal' => BooksPayload::journal($row->fresh()->load('lines.account')),
            'reversal' => BooksPayload::journal($reversal),
        ]);
    }
}
