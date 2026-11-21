<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\PointBid\Http\Resources\PointBidDisputeResource;
use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\DisputeService;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Disputes between the two parties of a settled PointBid sale. Moderators act
 * through the admin console; members can only open and discuss their own.
 */
class PointBidDisputeController extends Controller
{
    public function __construct(private readonly DisputeService $disputes) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidDispute::STATUSES)],
            'mine' => ['nullable', Rule::in(['opened', 'against_me'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();

        $query = PointBidDispute::query()
            ->with(['opener', 'respondent'])
            ->where(fn (Builder $scope) => $scope
                ->where('opener_id', $viewer->id)
                ->orWhere('respondent_id', $viewer->id))
            ->when(
                isset($validated['status']),
                fn (Builder $builder) => $builder->where('status', $validated['status']),
            )
            ->when(
                ($validated['mine'] ?? null) === 'opened',
                fn (Builder $builder) => $builder->where('opener_id', $viewer->id),
            )
            ->when(
                ($validated['mine'] ?? null) === 'against_me',
                fn (Builder $builder) => $builder->where('respondent_id', $viewer->id),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => PointBidDisputeResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
                'open' => PointBidDispute::query()
                    ->where(fn (Builder $scope) => $scope
                        ->where('opener_id', $viewer->id)
                        ->orWhere('respondent_id', $viewer->id))
                    ->whereIn('status', PointBidDispute::OPEN_STATUSES)
                    ->count(),
            ],
        ]);
    }

    public function forTransaction(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $viewer = $request->user();

        if (! $transaction->isParticipant($viewer) && ! $viewer->isAdmin()) {
            abort(403);
        }

        $dispute = PointBidDispute::query()
            ->with(['opener', 'respondent'])
            ->where('pointbid_private_transaction_id', $transaction->id)
            ->first();

        return response()->json([
            'data' => $dispute === null ? null : (new PointBidDisputeResource($this->withMessages($dispute, $viewer)))->resolve($request),
            'meta' => [
                'can_open' => $dispute === null
                    && $transaction->isConfirmed()
                    && $transaction->isParticipant($viewer)
                    && $this->disputes->windowOpens($transaction),
                'dispute_deadline' => optional($this->disputes->deadlineFor($transaction))->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::in(PointBidDispute::REASONS)],
            'description' => ['required', 'string', 'min:20', 'max:'.max(20, (int) config('atutu.pointbid.dispute_message_limit', 5000))],
            'amount_claimed' => ['nullable', 'integer', 'min:1', 'max:1000000000000'],
        ]);

        $dispute = $this->disputes->open($request->user(), $transaction, $validated);

        return response()->json([
            'data' => (new PointBidDisputeResource($dispute))->resolve($request),
        ], 201);
    }

    public function show(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $viewer = $request->user();

        if (! $dispute->isParty($viewer) && ! $viewer->isAdmin()) {
            abort(403);
        }

        return response()->json([
            'data' => (new PointBidDisputeResource($this->withMessages($dispute, $viewer)))->resolve($request),
        ]);
    }

    public function message(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:'.max(2, (int) config('atutu.pointbid.dispute_message_limit', 5000))],
            'internal' => ['nullable', 'boolean'],
        ]);

        $message = $this->disputes->message(
            $request->user(),
            $dispute,
            (string) $validated['body'],
            (bool) ($validated['internal'] ?? false),
        );

        return response()->json([
            'data' => [
                'id' => $message->id,
                'pointbid_dispute_id' => (int) $message->pointbid_dispute_id,
                'body' => $message->body,
                'internal' => (bool) $message->internal,
                'created_at' => optional($message->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    private function withMessages(PointBidDispute $dispute, User $viewer): PointBidDispute
    {
        $dispute->setRelation('messages', $dispute->visibleMessages($viewer));

        return $dispute;
    }
}
