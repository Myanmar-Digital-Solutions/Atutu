<?php

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Http\Resources\PaymentSettlementResource;
use App\Modules\Payments\Models\PaymentSettlement;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SettlementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'module' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::in([
                PaymentSettlement::STATUS_SETTLED,
                PaymentSettlement::STATUS_PENDING,
                PaymentSettlement::STATUS_FAILED,
                PaymentSettlement::STATUS_REFUNDED,
            ])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $query = PaymentSettlement::query()
            ->with('payment')
            ->visibleTo((int) $request->user()->id)
            ->when(
                isset($validated['module']),
                fn ($query) => $query->where('module', $validated['module']),
            )
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status']),
            )
            ->latest('id');

        $paginator = $query->paginate(
            (int) ($validated['limit'] ?? 25),
            ['*'],
            'page',
            max(1, (int) ($validated['page'] ?? 1)),
        );

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (PaymentSettlement $settlement) => (new PaymentSettlementResource($settlement))->resolve($request))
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

    public function show(Request $request, PaymentSettlement $settlement): JsonResponse
    {
        $settlement->load('payment');

        abort_unless(
            $settlement->payment !== null
                && (int) $settlement->payment->user_id === (int) $request->user()->id,
            403,
        );

        return response()->json([
            'data' => (new PaymentSettlementResource($settlement))->resolve($request),
        ]);
    }
}
