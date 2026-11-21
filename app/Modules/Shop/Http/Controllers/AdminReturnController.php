<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ShopReturnResource;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Services\ShopReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(ShopReturnRequest::STATUSES)],
            'vendor_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:60'],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 30);

        $returns = ShopReturnRequest::query()
            ->with(['order', 'vendor', 'items.orderItem', 'events'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['vendor_id']), fn ($query) => $query->where('vendor_id', $validated['vendor_id']))
            ->when(isset($validated['q']), function ($query) use ($validated): void {
                $term = '%'.addcslashes(trim($validated['q']), '%_\\').'%';
                $query->where(fn ($query) => $query->where('number', 'like', $term));
            })
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', $validated['before_id']))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $returns->count() > $limit;

        $summary = ShopReturnRequest::query()
            ->selectRaw('status, COUNT(*) AS total, COALESCE(SUM(refund_amount), 0) AS refund_total')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->status => [
                'count' => (int) $row->total,
                'refund_total' => (int) $row->refund_total,
            ]])
            ->all();

        return response()->json([
            'data' => ShopReturnResource::collection($returns->take($limit))->resolve($request),
            'has_more' => $hasMore,
            'summary' => $summary,
        ]);
    }

    public function show(Request $request, ShopReturnRequest $return): JsonResponse
    {
        $this->authorizeAdmin($request);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function approve(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->approve($return, $request->user(), $validated['note'] ?? null);
        $audit->log('shop.return.approved_by_admin', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function receive(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->receive($return, $request->user(), $validated['note'] ?? null);
        $audit->log('shop.return.received_by_admin', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function refund(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'amount' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->refund(
            $return,
            $request->user(),
            isset($validated['amount']) ? (int) $validated['amount'] : null,
            $validated['note'] ?? null,
        );

        $audit->log('shop.return.refunded', $request->user(), $return, [
            'amount' => $return->refund_amount,
        ]);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function reject(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
        ]);

        $return = $returns->reject($return, $request->user(), $validated['note']);
        $audit->log('shop.return.rejected_by_admin', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}
