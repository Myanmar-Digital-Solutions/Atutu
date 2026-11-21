<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Services\PaymentService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Money that actually moved.
 *
 * A payment is recorded against a contact and, when the merchant says so, applied
 * to the documents it settles. What is not applied stays as credit held for them,
 * which is why a refund can only ever be as large as that credit.
 */
class PaymentController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, SavedViewService $views): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', Payment::KINDS).',all'],
            'method' => ['nullable', 'string', 'in:'.implode(',', Payment::METHODS)],
            'party_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'in:recorded,void,all'],
            'view' => ['nullable', 'integer'],
        ]);

        $view = $views->requested($workspace, $context->member(), SuiteSubjects::PAYMENT, $validated['view'] ?? null);

        [$from, $to] = $this->period($request);

        $query = Payment::query()
            ->with(['party', 'account', 'allocations.document'])
            ->where('workspace_id', $workspace->id)
            ->whereDate('paid_on', '>=', $from->toDateString())
            ->whereDate('paid_on', '<=', $to->toDateString())
            ->when(($validated['kind'] ?? 'all') !== 'all', fn ($q) => $q->where('kind', $validated['kind']))
            ->when($validated['method'] ?? null, fn ($q) => $q->where('method', $validated['method']))
            ->when($validated['party_id'] ?? null, fn ($q, $id) => $q->where('party_id', (int) $id))
            ->when(($validated['status'] ?? 'recorded') !== 'all', fn ($q) => $q->where('status', $validated['status'] ?? 'recorded'));

        // The header figures are summed over the same view the rows come from;
        // only the rows carry the view's sort.
        $views->filter($query, $view);

        $rows = $views->sort(clone $query, $view)->latest('paid_on')->latest('id')->paginate($this->perPage($request));
        $totals = $query
            ->selectRaw('kind, coalesce(sum(amount), 0) as total')
            ->groupBy('kind')
            ->pluck('total', 'kind');

        return response()->json($this->page(
            $rows,
            fn (Payment $payment): array => BooksPayload::payment($payment, $workspace),
            [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'by_kind' => $totals->all(),
            ],
        ));
    }

    public function store(Request $request, SuiteContext $context, PaymentService $payments): JsonResponse
    {
        $workspace = $this->authorize($context);
        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', Payment::KINDS)],
            'party_id' => ['required', 'integer'],
            'amount' => ['required', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date'],
            'method' => ['required', 'string', 'in:'.implode(',', Payment::METHODS)],
            'bank_account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array', 'min:1', 'max:50'],
            'allocations.*.document_id' => ['required', 'integer'],
            'allocations.*.amount' => ['nullable', 'integer', 'min:1'],
        ]);

        $payment = $payments->record(
            $workspace,
            $context->member(),
            $validated,
            array_values((array) ($validated['allocations'] ?? [])),
        );

        return response()->json(['payment' => BooksPayload::payment($payment, $workspace)], 201);
    }

    public function show(SuiteContext $context, int $payment): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Payment::class, $payment, 'No such payment in this workspace.');

        return response()->json(['payment' => BooksPayload::payment($row->load('party', 'account', 'allocations.document'), $workspace)]);
    }

    public function void(SuiteContext $context, PaymentService $payments, int $payment): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Payment::class, $payment, 'No such payment in this workspace.');
        $voided = $payments->void($workspace, $row, $context->member()->user_id);

        return response()->json(['payment' => BooksPayload::payment($voided->load('party', 'account', 'allocations.document'), $workspace)]);
    }
}
