<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Http\Resources\CouponResource;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class VendorCouponController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', 'active', 'paused', 'expired', 'upcoming'], true)) {
            $status = 'all';
        }

        $coupons = Coupon::query()
            ->where('issuer', Coupon::ISSUER_VENDOR)
            ->where('vendor_id', $vendor->id)
            ->withCount('redemptions')
            ->withSum('redemptions', 'discount_amount')
            ->when($status === 'active', fn (Builder $query) => $query->active())
            ->when($status === 'paused', fn (Builder $query) => $query->where('is_active', false))
            ->when($status === 'expired', fn (Builder $query) => $query
                ->whereNotNull('ends_at')
                ->where('ends_at', '<', now()))
            ->when($status === 'upcoming', fn (Builder $query) => $query
                ->whereNotNull('starts_at')
                ->where('starts_at', '>', now()))
            ->orderByDesc('id')
            ->get();

        $all = Coupon::query()
            ->where('issuer', Coupon::ISSUER_VENDOR)
            ->where('vendor_id', $vendor->id);

        return response()->json([
            'data' => $coupons
                ->map(fn (Coupon $coupon) => (new CouponResource($coupon))->resolve($request))
                ->values()
                ->all(),
            'meta' => [
                'status' => $status,
                'counts' => [
                    'all' => (clone $all)->count(),
                    'active' => (clone $all)->active()->count(),
                    'paused' => (clone $all)->where('is_active', false)->count(),
                    'expired' => (clone $all)->whereNotNull('ends_at')->where('ends_at', '<', now())->count(),
                    'upcoming' => (clone $all)->whereNotNull('starts_at')->where('starts_at', '>', now())->count(),
                ],
                'redemptions' => (int) (clone $all)->sum('used_count'),
                'discount_given' => (int) $coupons->sum('redemptions_sum_discount_amount'),
            ],
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $coupon = Coupon::query()->create($this->validated($request) + [
            'issuer' => Coupon::ISSUER_VENDOR,
            'created_by' => $request->user()->id,
            'vendor_id' => $vendor->id,
            'applies_to' => Coupon::APPLIES_VENDOR,
            'used_count' => 0,
        ]);

        $audit->log('vendor.coupon_created', $request->user(), $coupon, [
            'code' => $coupon->code,
            'value' => $coupon->value,
        ]);

        return response()->json([
            'data' => (new CouponResource($coupon))->resolve($request),
        ], 201);
    }

    public function update(Request $request, Coupon $coupon, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->owned($vendor, $coupon);

        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);

        $coupon->fill($this->validated($request, $coupon) + [
            'issuer' => Coupon::ISSUER_VENDOR,
            'vendor_id' => $vendor->id,
            'applies_to' => Coupon::APPLIES_VENDOR,
        ])->save();

        $audit->log('vendor.coupon_updated', $request->user(), $coupon, [
            'code' => $coupon->code,
            'value' => $coupon->value,
        ]);

        return response()->json([
            'data' => (new CouponResource($coupon->refresh()->loadCount('redemptions')))->resolve($request),
        ]);
    }

    public function toggle(Request $request, Coupon $coupon, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->owned($vendor, $coupon);

        $coupon->forceFill(['is_active' => ! $coupon->is_active])->save();

        $audit->log('vendor.coupon_toggled', $request->user(), $coupon, [
            'code' => $coupon->code,
            'is_active' => $coupon->is_active,
        ]);

        return response()->json([
            'data' => (new CouponResource($coupon->loadCount('redemptions')))->resolve($request),
        ]);
    }

    public function destroy(Request $request, Coupon $coupon, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->owned($vendor, $coupon);

        if ($coupon->redemptions()->exists() || (int) $coupon->used_count > 0) {
            throw ValidationException::withMessages([
                'coupon' => ['This coupon has redemption history. Pause it instead of deleting.'],
            ]);
        }

        $audit->log('vendor.coupon_deleted', $request->user(), $coupon, ['code' => $coupon->code]);

        $coupon->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor;

        if ($vendor === null) {
            abort(403, 'Create a seller shop before managing coupons.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Only active sellers can manage coupons.');
        }

        return $vendor;
    }

    private function owned(Vendor $vendor, Coupon $coupon): void
    {
        abort_unless(
            $coupon->issuer === Coupon::ISSUER_VENDOR && (int) $coupon->vendor_id === $vendor->id,
            404,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Coupon $coupon = null): array
    {
        $isNew = $coupon === null;

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'type' => ['required', Rule::in(Coupon::TYPES)],
            'value' => ['required', 'integer', 'min:1', $request->input('type') === Coupon::TYPE_PERCENT ? 'max:100' : 'max:100000000'],
            'min_subtotal' => ['nullable', 'integer', 'min:0'],
            'max_discount' => ['nullable', 'integer', 'min:1'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_user_limit' => ['required', 'integer', 'min:1', 'max:100'],
            'members_only' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if ($coupon !== null
            && ($validated['usage_limit'] ?? null) !== null
            && (int) $validated['usage_limit'] < (int) $coupon->used_count) {
            throw ValidationException::withMessages([
                'usage_limit' => ['The usage limit cannot be lower than the '.number_format($coupon->used_count).' redemptions already made.'],
            ]);
        }

        $validated['min_subtotal'] = (int) ($validated['min_subtotal'] ?? 0);
        $validated['per_user_limit'] = (int) $validated['per_user_limit'];
        $validated['members_only'] = (bool) ($validated['members_only'] ?? false);
        $validated['is_active'] = $isNew
            ? (bool) ($validated['is_active'] ?? true)
            : (bool) ($validated['is_active'] ?? false);

        return $validated;
    }
}
