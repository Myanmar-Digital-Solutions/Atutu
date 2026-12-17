<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Models\Pawn;
use App\Modules\GoldPos\Models\PawnPayment;
use App\Modules\GoldPos\Services\PawnService;
use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The pawn book: somebody's gold in the shop's drawer, and the money owed against
 * it.
 *
 * Nothing here carries a running balance. Interest is recomputed from the loan and
 * the repayments each time it is asked for, so the figure a customer is quoted at
 * the counter is the figure the book arrives at — and a partial repayment shortens
 * what is owed, it never quietly extends the term.
 */
class GoldPawnController extends GoldPosController
{
    public function __construct(
        private readonly PawnService $pawns,
    ) {}

    public function index(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:'.implode(',', Pawn::STATUSES).',live'],
            'branch_id' => ['nullable', 'integer'],
            'party_id' => ['nullable', 'integer'],
            'due' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $rows = $this->pawns->list($workspace, $validated, $this->perPage($request, 100), (int) ($validated['page'] ?? 1));

        return response()->json($this->page(
            $rows,
            static fn (Pawn $pawn): array => GoldPayload::pawn($pawn, $units, $unit),
            ['totals' => $this->pawns->totals($workspace)],
        ));
    }

    /**
     * What a piece is worth and how much the shop will lend — asked before
     * anything is written down, because the customer agrees to this number.
     */
    public function offer(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $unit = $this->unit($request, $context);
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'fineness' => ['required', 'integer', 'min:'.GoldUnits::MIN_FINENESS, 'max:'.GoldUnits::MAX_FINENESS],
            'quantity' => ['required', 'numeric', 'min:0.00001', 'max:100000000'],
        ]);

        $weight = GoldUnits::toMicrograms($units, $unit, $validated['quantity']);

        if ($weight <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Weigh the gold being pledged.']]);
        }

        $offer = $this->pawns->offer($workspace, $validated['branch_id'] ?? null, (int) $validated['fineness'], $weight);

        return response()->json([
            'offer' => $offer + GoldPayload::weight($units, $unit, $weight),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $units = $this->units($context);

        $pawn = $this->pawns->issue($workspace, $this->fields($request, $units), $context->member());

        return response()->json(
            ['pawn' => GoldPayload::pawn($pawn->load(['branch', 'party', 'lot', 'creator.user', 'payments.actor.user']), $units)],
            201,
        );
    }

    public function show(Request $request, SuiteContext $context, int $pawn): JsonResponse
    {
        $workspace = $this->authorize($context);
        $units = $this->units($context);
        $row = $this->pawns->find($workspace, $pawn);

        return response()->json([
            'pawn' => GoldPayload::pawn($row->load('payments.actor.user'), $units, $this->unit($request, $context)),
            'statement' => $this->pawns->statement($workspace, $row, $this->day($request)),
        ]);
    }

    public function pay(Request $request, SuiteContext $context, int $pawn): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $row = $this->pawns->find($workspace, $pawn);
        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', PawnPayment::KINDS)],
            'amount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
            'occurred_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', Pawn::PAYMENT_METHODS)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $payment = $this->pawns->pay(
            $workspace,
            $row,
            (string) $validated['kind'],
            $validated,
            $context->member(),
        );

        return response()->json([
            'payment' => GoldPayload::payment($payment->load('actor.user')),
            'pawn' => GoldPayload::pawn($this->pawns->find($workspace, $pawn)->load('payments.actor.user'), $this->units($context)),
        ], 201);
    }

    public function extend(Request $request, SuiteContext $context, int $pawn): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $row = $this->pawns->find($workspace, $pawn);
        $validated = $request->validate([
            'term_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'renewal_fee' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_MONEY],
            'occurred_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', Pawn::PAYMENT_METHODS)],
        ]);

        return response()->json([
            'pawn' => GoldPayload::pawn(
                $this->pawns->extend($workspace, $row, $validated, $context->member())->load(['branch', 'party', 'payments.actor.user']),
                $this->units($context),
            ),
        ]);
    }

    public function redeem(Request $request, SuiteContext $context, int $pawn): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_WRITE);
        $row = $this->pawns->find($workspace, $pawn);
        $validated = $request->validate([
            'occurred_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', Pawn::PAYMENT_METHODS)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        return response()->json([
            'pawn' => GoldPayload::pawn(
                $this->pawns->redeem($workspace, $row, $validated, $context->member())->load(['branch', 'party', 'lot', 'payments.actor.user']),
                $this->units($context),
            ),
        ]);
    }

    /**
     * The borrower did not come back, so the metal becomes the shop's. Reversing
     * this means a new pawn, not a button: the gold has been melted into the
     * shelf by the time anyone asks.
     */
    public function forfeit(Request $request, SuiteContext $context, int $pawn): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_MANAGE);
        $row = $this->pawns->find($workspace, $pawn);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);

        return response()->json([
            'pawn' => GoldPayload::pawn(
                $this->pawns->forfeit($workspace, $row, $validated['reason'] ?? null, $context->member())
                    ->load(['branch', 'party', 'lot', 'payments.actor.user']),
                $this->units($context),
            ),
        ]);
    }

    /**
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return array<string, mixed>
     */
    private function fields(Request $request, array $units): array
    {
        return $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'party_id' => ['required', 'integer'],
            'description' => ['nullable', 'string', 'max:200'],
            'fineness' => ['nullable', 'integer', 'min:'.GoldUnits::MIN_FINENESS, 'max:'.GoldUnits::MAX_FINENESS],
            'unit' => ['nullable', 'string', 'in:'.implode(',', array_keys($units))],
            'quantity' => ['required', 'numeric', 'min:0.00001', 'max:100000000'],
            'principal' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_MONEY],
            'interest_bps' => ['nullable', 'integer', 'min:0', 'max:5000'],
            'term_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'start_on' => ['nullable', 'date'],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', Pawn::PAYMENT_METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
    }
}
