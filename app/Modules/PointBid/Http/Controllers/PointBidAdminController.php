<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\PointBid\Http\Resources\PointBidAuctionResource;
use App\Modules\PointBid\Http\Resources\PointBidAuditEventResource;
use App\Modules\PointBid\Http\Resources\PointBidDisputeResource;
use App\Modules\PointBid\Http\Resources\PointBidPredictionResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateOfferResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateTransactionResource;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidAuctionBid;
use App\Modules\PointBid\Models\PointBidAuditEvent;
use App\Modules\PointBid\Models\PointBidDispute;
use App\Modules\PointBid\Models\PointBidGamificationEvent;
use App\Modules\PointBid\Models\PointBidGamificationStat;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\DisputeService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

/**
 * Admin-only view over the encrypted private-mode ledger. Every payload here
 * may include hidden prices, so the routes sit behind the admin.api middleware.
 */
class PointBidAdminController extends Controller
{
    public function __construct(private readonly DisputeService $disputes) {}

    public function summary(): JsonResponse
    {
        $offers = PointBidPrivateOffer::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $transactions = PointBidPrivateTransaction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $predictions = PointBidPrediction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $auctions = PointBidAuction::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $volume = 0;
        $commission = 0;

        PointBidPrivateTransaction::query()
            ->where('status', PointBidPrivateTransaction::STATUS_CONFIRMED)
            ->cursor()
            ->each(function (PointBidPrivateTransaction $transaction) use (&$volume, &$commission): void {
                $volume += (int) $transaction->final_price;
                $commission += (int) $transaction->commission_amount;
            });

        return response()->json([
            'data' => [
                'offers' => [
                    'total' => (int) $offers->sum(),
                    'by_status' => $offers->map(fn ($total) => (int) $total)->all(),
                ],
                'transactions' => [
                    'total' => (int) $transactions->sum(),
                    'by_status' => $transactions->map(fn ($total) => (int) $total)->all(),
                    'confirmed_volume' => $volume,
                    'commission_total' => $commission,
                ],
                'predictions' => [
                    'total' => (int) $predictions->sum(),
                    'by_status' => $predictions->map(fn ($total) => (int) $total)->all(),
                    'pool_points' => (int) PointBidPrediction::query()->sum('pool_points'),
                    'fee_points' => (int) PointBidPrediction::query()->sum('fee_points'),
                ],
                'auctions' => [
                    'total' => (int) $auctions->sum(),
                    'by_status' => $auctions->map(fn ($total) => (int) $total)->all(),
                    'bids' => PointBidAuctionBid::query()->count(),
                ],
                'gamification_events' => PointBidGamificationEvent::query()->count(),
                'audit_events' => PointBidAuditEvent::query()->count(),
            ],
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidPrivateTransaction::STATUSES)],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'seller_id' => ['nullable', 'integer', 'min:1'],
            'buyer_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidPrivateTransaction::query()
            ->with(['listing', 'seller', 'buyer', 'offer'])
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['seller_id']),
                fn (Builder $query) => $query->where('seller_id', (int) $validated['seller_id']),
            )
            ->when(
                isset($validated['buyer_id']),
                fn (Builder $query) => $query->where('buyer_id', (int) $validated['buyer_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return $this->paginated($request, $paginator, PointBidPrivateTransactionResource::class);
    }

    public function transaction(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $transaction->load(['listing', 'seller', 'buyer', 'offer', 'ledgerEntries']);

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ]);
    }

    public function predictions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidPrediction::STATUSES)],
            'type' => ['nullable', Rule::in(PointBidPrediction::TYPES)],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidPrediction::query()
            ->with(['options', 'listing'])
            ->withCount('stakes')
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['type']),
                fn (Builder $query) => $query->where('type', $validated['type']),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return $this->paginated($request, $paginator, PointBidPredictionResource::class);
    }

    public function prediction(Request $request, PointBidPrediction $prediction): JsonResponse
    {
        $prediction->load(['options', 'listing'])->loadCount('stakes');

        $resource = (new PointBidPredictionResource($prediction))->resolve($request);

        // The settlement price is only ever materialised on this admin route.
        $resource['settlement_price'] = $prediction->hidden_price;

        return response()->json(['data' => $resource]);
    }

    public function auctions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidAuction::STATUSES)],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'seller_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidAuction::query()
            ->with(['listing', 'seller', 'winner', 'currentBid.user'])
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['seller_id']),
                fn (Builder $query) => $query->where('seller_id', (int) $validated['seller_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return response()->json([
            'data' => collect($paginator->items())
                ->map(function (PointBidAuction $auction) use ($request): array {
                    $row = (new PointBidAuctionResource($auction))->resolve($request);
                    $row['reserve_price'] = $auction->reserve_price;
                    $row['winning_bid_id'] = $auction->winning_bid_id;

                    return $row;
                })
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function auction(Request $request, PointBidAuction $auction): JsonResponse
    {
        $auction->load(['listing', 'seller', 'winner', 'currentBid.user', 'transaction', 'bids.user']);

        $row = (new PointBidAuctionResource($auction))->resolve($request);
        $row['reserve_price'] = $auction->reserve_price;
        $row['winning_bid_id'] = $auction->winning_bid_id;
        $row['final_price'] = $auction->transaction?->final_price;

        return response()->json(['data' => $row]);
    }

    public function gamification(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $rows = PointBidGamificationStat::query()
            ->with('user')
            ->orderByDesc('score')
            ->orderByDesc('wins')
            ->orderBy('id')
            ->limit((int) ($validated['limit'] ?? 50))
            ->get()
            ->values()
            ->map(fn (PointBidGamificationStat $stat, int $index) => [
                'rank' => $index + 1,
                'user' => $stat->user === null ? null : [
                    'id' => $stat->user->id,
                    'name' => $stat->user->displayName(),
                    'username' => $stat->user->username,
                ],
                'score' => (int) $stat->score,
                'wins' => (int) $stat->wins,
                'losses' => (int) $stat->losses,
                'prediction_wins' => (int) $stat->prediction_wins,
                'prediction_losses' => (int) $stat->prediction_losses,
                'auction_wins' => (int) $stat->auction_wins,
                'auction_losses' => (int) $stat->auction_losses,
                'current_streak' => (int) $stat->current_streak,
                'best_streak' => (int) $stat->best_streak,
                'last_played_at' => optional($stat->last_played_at)->toIso8601String(),
            ])
            ->all();

        return response()->json(['data' => $rows]);
    }

    public function offers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidPrivateOffer::STATUSES)],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidPrivateOffer::query()
            ->with(['listing', 'buyer'])
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return $this->paginated($request, $paginator, PointBidPrivateOfferResource::class);
    }

    public function audit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['nullable', 'string', 'max:80'],
            'subject_type' => ['nullable', 'string', 'max:80'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'actor_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = PointBidAuditEvent::query()
            ->with('actor')
            ->when(
                isset($validated['action']),
                fn (Builder $query) => $query->where('action', $validated['action']),
            )
            ->when(
                isset($validated['subject_type']),
                fn (Builder $query) => $query->where('subject_type', $validated['subject_type']),
            )
            ->when(
                isset($validated['subject_id']),
                fn (Builder $query) => $query->where('subject_id', (int) $validated['subject_id']),
            )
            ->when(
                isset($validated['actor_id']),
                fn (Builder $query) => $query->where('actor_id', (int) $validated['actor_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return $this->paginated($request, $paginator, PointBidAuditEventResource::class);
    }

    public function disputes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(PointBidDispute::STATUSES)],
            'reason' => ['nullable', Rule::in(PointBidDispute::REASONS)],
            'resolution' => ['nullable', Rule::in(PointBidDispute::RESOLUTIONS)],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'listing_id' => ['nullable', 'integer', 'min:1'],
            'transaction_id' => ['nullable', 'integer', 'min:1'],
            'open_only' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PointBidDispute::query()
            ->with(['opener', 'respondent', 'resolver'])
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->when(
                ($validated['open_only'] ?? false) === true || ($validated['open_only'] ?? null) === '1' || ($validated['open_only'] ?? null) === 'true',
                fn (Builder $query) => $query->whereIn('status', PointBidDispute::OPEN_STATUSES),
            )
            ->when(
                isset($validated['reason']),
                fn (Builder $query) => $query->where('reason', $validated['reason']),
            )
            ->when(
                isset($validated['resolution']),
                fn (Builder $query) => $query->where('resolution', $validated['resolution']),
            )
            ->when(
                isset($validated['user_id']),
                fn (Builder $query) => $query->where(
                    fn (Builder $scope) => $scope
                        ->where('opener_id', (int) $validated['user_id'])
                        ->orWhere('respondent_id', (int) $validated['user_id']),
                ),
            )
            ->when(
                isset($validated['listing_id']),
                fn (Builder $query) => $query->where('marketplace_listing_id', (int) $validated['listing_id']),
            )
            ->when(
                isset($validated['transaction_id']),
                fn (Builder $query) => $query->where('pointbid_private_transaction_id', (int) $validated['transaction_id']),
            )
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? 100), ['*'], 'page', max(1, (int) ($validated['page'] ?? 1)));

        return response()->json([
            'data' => collect($query->items())
                ->map(fn (PointBidDispute $dispute) => (new PointBidDisputeResource($dispute))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $query->currentPage(),
                'last_page' => $query->lastPage(),
                'total' => $query->total(),
                'has_more' => $query->hasMorePages(),
                'open' => PointBidDispute::query()->where('status', PointBidDispute::STATUS_OPEN)->count(),
                'under_review' => PointBidDispute::query()->where('status', PointBidDispute::STATUS_UNDER_REVIEW)->count(),
            ],
        ]);
    }

    public function dispute(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $dispute->load(['opener', 'respondent', 'resolver', 'transaction', 'listing', 'messages.author']);

        return response()->json([
            'data' => (new PointBidDisputeResource($dispute))->resolve($request),
        ]);
    }

    public function claimDispute(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $dispute = $this->disputes->claim($request->user(), $dispute);
        $dispute->load(['opener', 'respondent', 'messages.author']);

        return response()->json([
            'data' => (new PointBidDisputeResource($dispute))->resolve($request),
        ]);
    }

    public function resolveDispute(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'resolution' => ['required', Rule::in([
                PointBidDispute::RESOLUTION_REFUND_BUYER,
                PointBidDispute::RESOLUTION_RELEASE_SELLER,
                PointBidDispute::RESOLUTION_SPLIT,
            ])],
            'refund_amount' => ['nullable', 'required_if:resolution,'.PointBidDispute::RESOLUTION_SPLIT, 'integer', 'min:1', 'max:1000000000000'],
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $dispute = $this->disputes->resolve($request->user(), $dispute, $validated);
        $dispute->load(['opener', 'respondent', 'resolver', 'messages.author']);

        return response()->json([
            'data' => (new PointBidDisputeResource($dispute))->resolve($request),
        ]);
    }

    public function dismissDispute(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:5000'],
        ]);

        $dispute = $this->disputes->dismiss($request->user(), $dispute, $validated['note'] ?? null);
        $dispute->load(['opener', 'respondent', 'resolver', 'messages.author']);

        return response()->json([
            'data' => (new PointBidDisputeResource($dispute))->resolve($request),
        ]);
    }

    public function disputeNote(Request $request, PointBidDispute $dispute): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:'.max(2, (int) config('atutu.pointbid.dispute_message_limit', 5000))],
        ]);

        $message = $this->disputes->message($request->user(), $dispute, (string) $validated['body'], true);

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

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @param  class-string<JsonResource>  $resourceClass
     */
    private function paginated(Request $request, $paginator, string $resourceClass): JsonResponse
    {
        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn ($model) => (new $resourceClass($model))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }
}
