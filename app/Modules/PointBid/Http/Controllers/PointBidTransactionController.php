<?php

namespace App\Modules\PointBid\Http\Controllers;

use App\Modules\Payments\Http\Resources\PaymentSettlementResource;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\PointBid\Http\Resources\PointBidHiddenPriceEntryResource;
use App\Modules\PointBid\Http\Resources\PointBidPrivateTransactionResource;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\PrivateTransactionService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PointBidTransactionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'box' => ['nullable', Rule::in(['seller', 'buyer', 'all'])],
            'status' => ['nullable', Rule::in(PointBidPrivateTransaction::STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $viewer = $request->user();
        $box = $validated['box'] ?? 'all';

        $query = PointBidPrivateTransaction::query()
            ->with(['listing.images', 'seller', 'buyer', 'offer'])
            ->when($box === 'seller', fn (Builder $query) => $query->where('seller_id', $viewer->id))
            ->when($box === 'buyer', fn (Builder $query) => $query->where('buyer_id', $viewer->id))
            ->when($box === 'all', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('seller_id', $viewer->id)
                ->orWhere('buyer_id', $viewer->id)))
            ->when(
                isset($validated['status']),
                fn (Builder $query) => $query->where('status', $validated['status']),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 30),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PointBidPrivateTransaction $transaction) => (new PointBidPrivateTransactionResource($transaction))->resolve($request))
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

    public function show(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $this->authorizeViewer($request, $transaction);

        $transaction->load(['listing.images', 'seller', 'buyer', 'offer', 'ledgerEntries']);

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ]);
    }

    public function confirm(
        Request $request,
        PointBidPrivateTransaction $transaction,
        PrivateTransactionService $service,
    ): JsonResponse {
        $transaction = $service->confirm($request->user(), $transaction);

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ]);
    }

    public function cancel(
        Request $request,
        PointBidPrivateTransaction $transaction,
        PrivateTransactionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:40'],
        ]);

        if (! $transaction->isParticipant($request->user())) {
            abort(403);
        }

        if (! $transaction->isAwaitingConfirmation()) {
            throw ValidationException::withMessages([
                'transaction' => ['This private transaction is no longer awaiting confirmation.'],
            ]);
        }

        $reason = trim((string) ($validated['reason'] ?? ''));

        $transaction = $service->cancel(
            $request->user(),
            $transaction,
            $reason === '' ? 'cancelled' : $reason,
        );

        return response()->json([
            'data' => (new PointBidPrivateTransactionResource($transaction))->resolve($request),
        ]);
    }

    public function settlement(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $this->authorizeViewer($request, $transaction);

        $payment = Payment::query()
            ->where('subject_type', $transaction->getMorphClass())
            ->where('subject_id', $transaction->id)
            ->latest('id')
            ->first();

        $settlement = $payment === null
            ? null
            : PaymentSettlement::query()->with('payment')->where('payment_id', $payment->id)->first();

        return response()->json([
            'data' => [
                'transaction_id' => $transaction->id,
                'transaction_status' => $transaction->status,
                'settled' => $settlement?->status === PaymentSettlement::STATUS_SETTLED,
                'settlement' => $settlement === null
                    ? null
                    : (new PaymentSettlementResource($settlement))->resolve($request),
            ],
        ]);
    }

    public function ledger(Request $request, PointBidPrivateTransaction $transaction): JsonResponse
    {
        $this->authorizeViewer($request, $transaction);

        return response()->json([
            'data' => $transaction->ledgerEntries()
                ->get()
                ->map(fn ($entry) => (new PointBidHiddenPriceEntryResource($entry))->resolve($request))
                ->values()
                ->all(),
        ]);
    }

    private function authorizeViewer(Request $request, PointBidPrivateTransaction $transaction): void
    {
        $viewer = $request->user();

        abort_unless(
            $viewer !== null && ($viewer->isAdmin() || $transaction->isParticipant($viewer)),
            403,
        );
    }
}
