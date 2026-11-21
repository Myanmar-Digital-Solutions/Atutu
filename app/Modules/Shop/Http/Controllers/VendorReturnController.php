<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\ShopReturnResource;
use App\Modules\Shop\Models\ShopReturnRequest;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ShopReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VendorReturnController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(ShopReturnRequest::STATUSES)],
            'before_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $limit = (int) ($validated['limit'] ?? 20);

        $returns = ShopReturnRequest::query()
            ->where('vendor_id', $vendor->id)
            ->with(['order', 'vendor', 'items.orderItem', 'events'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['before_id']), fn ($query) => $query->where('id', '<', $validated['before_id']))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $returns->count() > $limit;

        return response()->json([
            'data' => ShopReturnResource::collection($returns->take($limit))->resolve($request),
            'has_more' => $hasMore,
        ]);
    }

    public function show(Request $request, ShopReturnRequest $return): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertVendorReturn($vendor, $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function approve(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertVendorReturn($vendor, $return);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->approve($return, $request->user(), $validated['note'] ?? null);
        $audit->log('shop.return.approved', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function reject(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertVendorReturn($vendor, $return);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:500'],
        ]);

        $return = $returns->reject($return, $request->user(), $validated['note']);
        $audit->log('shop.return.rejected', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    public function receive(
        Request $request,
        ShopReturnRequest $return,
        ShopReturnService $returns,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertVendorReturn($vendor, $return);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $return = $returns->receive($return, $request->user(), $validated['note'] ?? null);
        $audit->log('shop.return.received', $request->user(), $return);

        $return->load(['order', 'vendor', 'items.orderItem', 'events']);

        return response()->json((new ShopReturnResource($return))->resolve($request));
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if ($vendor->isPending()) {
            abort(403, 'Your seller application is still under review.');
        }

        if ($vendor->isRejected()) {
            abort(403, 'Your seller application was rejected. Update it and resubmit.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }

    private function assertVendorReturn(Vendor $vendor, ShopReturnRequest $return): void
    {
        if ((int) $return->vendor_id !== (int) $vendor->id) {
            abort(404);
        }
    }
}
