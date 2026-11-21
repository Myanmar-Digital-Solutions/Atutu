<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Services\PartyService;
use App\Modules\Accounting\Services\PaymentService;
use App\Modules\Accounting\Support\BooksPayload;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer and vendor directory.
 */
class PartyController extends AccountingController
{
    public function index(Request $request, SuiteContext $context, PartyService $parties, SavedViewService $views): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:customer,vendor,both,all'],
            'status' => ['nullable', 'string', 'in:active,archived,all'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', 'integer'],
        ]);

        $view = $views->requested($workspace, $context->member(), SuiteSubjects::PARTY, $validated['view'] ?? null);

        $kind = $validated['kind'] ?? 'all';
        $status = $validated['status'] ?? Party::STATUS_ACTIVE;

        $query = Party::query()
            ->where('workspace_id', $workspace->id)
            ->when($kind === 'customer', fn ($q) => $q->customers())
            ->when($kind === 'vendor', fn ($q) => $q->vendors())
            ->when($kind !== 'all' && $kind !== 'customer' && $kind !== 'vendor', fn ($q) => $q->where('kind', $kind))
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(($validated['q'] ?? null) !== null, function ($query) use ($validated) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $validated['q']).'%';

                $query->where(static fn ($q) => $q
                    ->where('name', 'like', $like)
                    ->orWhere('company', 'like', $like)
                    ->orWhere('identifier', 'like', $like));
            });

        $rows = $views->apply($query, $view)->orderBy('name')->paginate($this->perPage($request));

        $balances = $parties->openBalances($workspace);

        return response()->json($this->page(
            $rows,
            static fn (Party $party): array => BooksPayload::party($party) + [
                'receivable' => $balances[(int) $party->id]['in'] ?? 0,
                'payable' => $balances[(int) $party->id]['out'] ?? 0,
            ],
        ));
    }

    public function store(Request $request, SuiteContext $context, PartyService $parties): JsonResponse
    {
        $workspace = $this->authorize($context);
        $party = $parties->save($workspace, $this->rules($request, true), null, $context->member());

        return response()->json(['party' => BooksPayload::party($party)], 201);
    }

    public function show(
        SuiteContext $context,
        PaymentService $payments,
        PartyService $parties,
        int $party,
    ): JsonResponse {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);
        $row = $this->find($context, Party::class, $party, 'No such contact in this workspace.');
        $balances = $parties->openBalances($workspace);

        $documents = Document::query()
            ->where('workspace_id', $workspace->id)
            ->where('party_id', $row->id)
            ->latest('id')
            ->limit(20)
            ->get();

        return response()->json([
            'party' => BooksPayload::party($row) + [
                'receivable' => $balances[(int) $row->id]['in'] ?? 0,
                'payable' => $balances[(int) $row->id]['out'] ?? 0,
                'credit_held' => $payments->advanceBalance($workspace, $row),
            ],
            'documents' => $documents
                ->map(static fn (Document $document): array => [
                    'id' => (int) $document->id,
                    'kind' => $document->kind,
                    'number' => $document->number,
                    'status' => $document->status,
                    'grand_total' => (int) $document->grand_total,
                    'balance' => (int) $document->balance,
                    'due_date' => $document->due_date?->toDateString(),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function update(Request $request, SuiteContext $context, PartyService $parties, int $party): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Party::class, $party, 'No such contact in this workspace.');

        return response()->json([
            'party' => BooksPayload::party($parties->save($workspace, $this->rules($request, false), $row, $context->member())),
        ]);
    }

    public function archive(SuiteContext $context, PartyService $parties, int $party): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Party::class, $party, 'No such contact in this workspace.');

        return response()->json(['party' => BooksPayload::party($parties->archive($workspace, $row))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(Request $request, bool $create = true): array
    {
        $presence = $create ? 'required' : 'sometimes';

        return $request->validate([
            'kind' => [$presence, 'string', 'in:'.implode(',', Party::KINDS)],
            'identifier' => ['nullable', 'string', 'max:60'],
            'name' => [$presence, 'string', 'min:2', 'max:160'],
            'company' => ['nullable', 'string', 'max:160'],
            'tax_registration_number' => ['nullable', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:300'],
            'city' => ['nullable', 'string', 'max:80'],
            'user_id' => ['nullable', 'integer'],
            'tax_rate_id' => ['nullable', 'integer'],
            'terms_days' => ['nullable', 'integer', 'between:0,365'],
            'opening_balance' => ['nullable', 'integer', 'between:-1000000000000,1000000000000'],
            'status' => ['nullable', 'string', 'in:active,archived'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
