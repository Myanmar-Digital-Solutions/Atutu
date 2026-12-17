<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\GoldTicket;
use App\Modules\GoldPos\Models\GoldTicketLine;
use App\Modules\GoldPos\Models\Lot;
use App\Modules\GoldPos\Services\TicketService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Services\SavedViewService;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The counter's own book: what was bought, sold, exchanged, melted, moved and
 * corrected, one dated ticket at a time.
 *
 * A ticket is never edited. The weight, the price and the money it settled are
 * the evidence a shop stands behind a year later, so a mistake is reversed with a
 * reason and posted again — which is exactly what a paper counter book does, and
 * the only way the two can be reconciled.
 */
class GoldTicketController extends GoldPosController
{
    public function __construct(
        private readonly TicketService $tickets,
    ) {}

    public function index(Request $request, SuiteContext $context, SavedViewService $views): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $validated = $request->validate([
            'kind' => ['nullable', 'string', 'in:'.implode(',', GoldTicket::KINDS).',all'],
            'status' => ['nullable', 'string', 'in:'.implode(',', GoldTicket::STATUSES)],
            'branch_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:80'],
            'view' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $like = $this->like($validated['q'] ?? null);
        $view = $views->requested($workspace, $context->member(), SuiteSubjects::GOLD_TICKET, $validated['view'] ?? null);

        $query = GoldTicket::query()
            ->with(['branch:id,name,code', 'targetBranch:id,name,code', 'party:id,name', 'creator.user:id,name', 'lines.lot:id,number,label,status'])
            ->where('workspace_id', $workspace->id)
            ->when(($validated['kind'] ?? null) && $validated['kind'] !== 'all', fn ($q) => $q->where('kind', $validated['kind']))
            ->when(($validated['status'] ?? null), fn ($q) => $q->where('status', $validated['status']))
            ->when(($validated['branch_id'] ?? null), fn ($q) => $q->where('branch_id', (int) $validated['branch_id']))
            ->when(($validated['party_id'] ?? null), fn ($q) => $q->where('party_id', (int) $validated['party_id']))
            ->when(($validated['from'] ?? null), fn ($q) => $q->whereDate('occurred_on', '>=', (string) $validated['from']))
            ->when(($validated['to'] ?? null), fn ($q) => $q->whereDate('occurred_on', '<=', (string) $validated['to']))
            ->when($like !== null, fn ($q) => $q->where(
                static fn ($inner) => $inner->where('number', 'like', $like)->orWhere('note', 'like', $like),
            ));

        // A saved list may only narrow what this seat could already read, and its
        // own sort has to lead the ordering — the counter's date-first habit is
        // appended after it, so a tied list still reads newest first.
        $views->filter($query, $view);

        $rows = $views->sort(clone $query, $view)
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->paginate($this->perPage($request), ['*'], 'page', (int) ($validated['page'] ?? 1));

        return response()->json($this->page(
            $rows,
            static fn (GoldTicket $ticket): array => GoldPayload::ticket($ticket, $units, $unit),
        ));
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $units = $this->units($context);
        $ticket = $this->tickets->post(
            $workspace,
            $this->kind($request),
            $this->fields($request, $units),
            $context->member(),
        );

        return response()->json(
            ['ticket' => GoldPayload::ticket(
                $ticket->load(['branch', 'targetBranch', 'party', 'creator.user', 'lines.lot']),
                $units,
                (string) ($request->input('unit') ?? GoldUnits::DEFAULT_UNIT),
            )],
            201,
        );
    }

    public function show(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $this->authorize($context);
        $units = $this->units($context);
        $row = $this->find($context, GoldTicket::class, $ticket, 'No such ticket in this workspace.');

        return response()->json([
            'ticket' => GoldPayload::ticket(
                $row->load(['branch', 'targetBranch', 'party', 'creator.user', 'lines.lot', 'movements.lot']),
                $units,
                $this->unit($request, $context),
            ),
        ]);
    }

    public function void(Request $request, SuiteContext $context, int $ticket): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $units = $this->units($context);
        $row = $this->find($context, GoldTicket::class, $ticket, 'No such ticket in this workspace.');
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);

        return response()->json([
            'ticket' => GoldPayload::ticket(
                $this->tickets->void($workspace, $row, (string) $validated['reason'], $context->member())
                    ->load(['branch', 'party', 'lines.lot']),
                $units,
                GoldUnits::DEFAULT_UNIT,
            ),
        ]);
    }

    private function kind(Request $request): string
    {
        $validated = $request->validate(['kind' => ['required', 'string', 'in:'.implode(',', GoldTicket::KINDS)]]);

        return (string) $validated['kind'];
    }

    /**
     * The ticket as the counter typed it. Only the shape is checked here — what a
     * line weighs, whose lot it is and whether the drawer closes is the service's
     * decision, because that is where the ledger's own rules live.
     *
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    private function fields(Request $request, array $units): array
    {
        return $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'target_branch_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'occurred_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', GoldTicket::PAYMENT_METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:60'],
            'jeweler' => ['nullable', 'string', 'max:120'],
            'discount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
            'note' => ['nullable', 'string', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:'.config('atutu.suite.gold.lines_max', 60)],
            'lines.*.direction' => ['nullable', 'string', 'in:'.implode(',', GoldTicketLine::DIRECTIONS)],
            'lines.*.lot_id' => ['nullable', 'integer'],
            'lines.*.label' => ['nullable', 'string', 'max:120'],
            'lines.*.kind' => ['nullable', 'string', 'in:'.implode(',', Lot::KINDS)],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.unit' => ['nullable', 'string', 'in:'.implode(',', array_keys($units))],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:100000000'],
            'lines.*.fineness' => ['nullable', 'integer', 'min:'.GoldUnits::MIN_FINENESS, 'max:'.GoldUnits::MAX_FINENESS],
            'lines.*.pieces' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'lines.*.rate_per_kyattha' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
            'lines.*.rate_fineness' => ['nullable', 'integer', 'min:'.GoldUnits::MIN_FINENESS, 'max:'.GoldUnits::MAX_FINENESS],
            'lines.*.making_charge' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
        ]);
    }
}
