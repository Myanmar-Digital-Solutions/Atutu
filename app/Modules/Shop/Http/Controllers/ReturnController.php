<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ShopReturnResource;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Services\ShopReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(ShopReturnRequest::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $query = ShopReturnRequest::query()
            ->where('user_id', $request->user()->id)
            ->with(['order', 'vendor', 'items.orderItem', 'events'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->orderByDesc('id');

        if (isset($validated['before_id'])) {
            $query->where('id', '<', $validated['before_id']);
        }

        $returns = $query->limit($limit + 1)->get();
        $hasMore = $returns->count() > $limit;

        return response()->json([
            'data' => ShopReturnResource::collection($returns->take($limit))->resolve($request),
            'has_more' => $hasMore,
        ]);
    }

    public function indexForOrder(Request $request, Order $order): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            abort(404);
        }

        $returns = ShopReturnRequest::query()
            ->where('user_id', $request->user()->id)
            ->where('order_id', $order->id)
            ->with(['order', 'vendor', 'items.orderItem', 'events'])
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => ShopReturnResource::collection($returns)->resolve($request),
        ]);
    }

    public function store(Request $request, Order $order, ShopReturnService $returns, AuditLogger $audit): JsonResponse
    {
        if ($order->user_id !== $request->user()->id) {
            abort(404);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'reason' => ['required', Rule::in(ShopReturnRequest::REASONS)],
            'description' => ['nullable', 'string', 'max:1000'],
            'evidence' => ['nullable', 'array', 'max:5'],
            'evidence.*' => ['string', 'max:500'],
        ]);

        $created = $returns->request($order, $request->user(), $validated);

        $created->each(fn (ShopReturnRequest $return) => $audit->log(
            'shop.return.requested',
            $request->user(),
            $return,
            ['order_id' => $order->id, 'refund_amount' => $return->refund_amount],
        ));

        $created->each(fn (ShopReturnRequest $return) => $return->load(['order', 'vendor', 'items.orderItem', 'events']));

        return response()->json([
            'data' => ShopReturnResource::collection($created)->resolve($request),
        ], 201);
    }

    public function show(Request $request, ShopReturnRequest $return): JsonResponse
    {
        $this->assertOwner($request, $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function cancel(Request $request, ShopReturnRequest $return, ShopReturnService $returns, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $return);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->cancel($return, $request->user(), $validated['note'] ?? null);
        $audit->log('shop.return.cancelled', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function ship(Request $request, ShopReturnRequest $return, ShopReturnService $returns, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($request, $return);

        $validated = $request->validate([
            'tracking_number' => ['required', 'string', 'max:120'],
        ]);

        $return = $returns->ship($return, $request->user(), $validated['tracking_number']);
        $audit->log('shop.return.shipped', $request->user(), $return, [
            'tracking_number' => $validated['tracking_number'],
        ]);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    private function assertOwner(Request $request, ShopReturnRequest $return): void
    {
        if ($return->user_id !== $request->user()->id) {
            abort(404);
        }
    }
}
