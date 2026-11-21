<?php

namespace App\Modules\BusinessAccounts\Http\Controllers;

use App\Modules\BusinessAccounts\Http\Resources\BusinessBroadcastResource;
use App\Modules\BusinessAccounts\Models\BusinessBroadcast;
use App\Modules\BusinessAccounts\Services\BusinessAccountService;
use App\Modules\BusinessAccounts\Services\BusinessBroadcastService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessBroadcastController extends Controller
{
    public function index(Request $request, BusinessAccountService $accounts, BusinessBroadcastService $broadcasts): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(BusinessBroadcast::STATUSES)],
            'like' => ['nullable', 'string', 'max:100'],
        ]);

        $rows = $vendor->businessBroadcasts()
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['like']) && trim((string) $validated['like']) !== '', function ($query) use ($validated): void {
                $term = '%'.addcslashes(trim((string) $validated['like']), '%_\\').'%';
                $query->where(fn ($query) => $query
                    ->where('title', 'like', $term)
                    ->orWhere('body', 'like', $term));
            })
            ->latest('id')
            ->limit(max(1, (int) config('atutu.business_accounts.broadcast_history_limit', 20)))
            ->get();

        $entitlements = $accounts->entitlements($vendor);

        return response()->json([
            'data' => $rows
                ->map(fn (BusinessBroadcast $broadcast) => (new BusinessBroadcastResource($broadcast))->resolve($request))
                ->values()
                ->all(),
            'usage' => $accounts->usage($vendor, $entitlements),
            'segments' => $broadcasts->segments($vendor),
        ]);
    }

    public function store(
        Request $request,
        BusinessBroadcastService $broadcasts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:500'],
            'audience' => ['nullable', Rule::in(BusinessBroadcast::AUDIENCES)],
            'scheduled_for' => ['nullable', 'date'],
            'draft' => ['nullable', 'boolean'],
            'filters' => ['nullable', 'array'],
        ]);

        $vendor = $this->vendor($request, requireActive: true);
        $broadcast = $broadcasts->create($request->user(), $vendor, $validated);

        $audit->log('business.broadcast_'.($broadcast->isDraft() ? 'drafted' : 'sent'), $request->user(), $broadcast, [
            'vendor_id' => $vendor->id,
            'audience' => $broadcast->audience,
            'audience_count' => $broadcast->audience_count,
            'scheduled_for' => optional($broadcast->scheduled_for)->toIso8601String(),
            'sent' => $broadcast->sent_count,
        ]);

        return response()->json(
            (new BusinessBroadcastResource($broadcast))->resolve($request),
            201,
        );
    }

    public function update(
        Request $request,
        BusinessBroadcast $broadcast,
        BusinessBroadcastService $broadcasts,
        AuditLogger $audit,
    ): JsonResponse {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:500'],
            'audience' => ['nullable', Rule::in(BusinessBroadcast::AUDIENCES)],
            'scheduled_for' => ['nullable', 'date'],
            'filters' => ['nullable', 'array'],
            'send_now' => ['nullable', 'boolean'],
        ]);

        $vendor = $this->vendor($request);
        $broadcast = $broadcasts->update($vendor, $broadcast, $validated);

        $audit->log('business.broadcast_updated', $request->user(), $broadcast, [
            'vendor_id' => $vendor->id,
            'status' => $broadcast->status,
        ]);

        return response()->json(
            (new BusinessBroadcastResource($broadcast))->resolve($request),
        );
    }

    public function send(
        Request $request,
        BusinessBroadcast $broadcast,
        BusinessBroadcastService $broadcasts,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request, requireActive: true);
        $broadcast = $broadcasts->send($vendor, $broadcast);

        $audit->log('business.broadcast_sent', $request->user(), $broadcast, [
            'vendor_id' => $vendor->id,
            'audience' => $broadcast->audience,
            'audience_count' => $broadcast->audience_count,
            'sent' => $broadcast->sent_count,
        ]);

        return response()->json(
            (new BusinessBroadcastResource($broadcast))->resolve($request),
        );
    }

    public function cancel(
        Request $request,
        BusinessBroadcast $broadcast,
        BusinessBroadcastService $broadcasts,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $broadcast = $broadcasts->cancel($vendor, $broadcast);

        $audit->log('business.broadcast_cancelled', $request->user(), $broadcast, [
            'vendor_id' => $vendor->id,
        ]);

        return response()->json(
            (new BusinessBroadcastResource($broadcast))->resolve($request),
        );
    }

    private function vendor(Request $request, bool $requireActive = false): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if ($requireActive && ! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }
}
