<?php

namespace App\Modules\Taxi\Http\Controllers;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Taxi\Models\TaxiPromotion;
use App\Modules\Taxi\Models\TaxiPromotionRedemption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TaxiAdminPromotionController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['all', 'active', 'hidden', 'expired'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $search = trim((string) ($validated['q'] ?? ''));
        $state = $validated['state'] ?? 'all';

        $promotions = TaxiPromotion::query()
            ->withCount('redemption')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%');
                });
            })
            ->when($state === 'active', fn ($query) => $query->where('is_active', true))
            ->when($state === 'hidden', fn ($query) => $query->where('is_active', false))
            ->when($state === 'expired', fn ($query) => $query->whereNotNull('ends_at')
                ->where('ends_at', '<', now()))
            ->latest('id')
            ->paginate($limit)
            ->withQueryString();

        return response()->json([
            'data' => $promotions->getCollection()
                ->map(fn (TaxiPromotion $promotion) => $this->payload($promotion))
                ->values()
                ->all(),
            'stats' => [
                'promotions' => TaxiPromotion::query()->count(),
                'active' => TaxiPromotion::query()->where('is_active', true)->count(),
                'redeemed' => (int) TaxiPromotionRedemption::query()
                    ->where('status', TaxiPromotionRedemption::STATUS_APPLIED)
                    ->count(),
                'discount_given' => (int) TaxiPromotionRedemption::query()
                    ->where('status', TaxiPromotionRedemption::STATUS_APPLIED)
                    ->sum('discount_amount'),
            ],
            'meta' => [
                'page' => $promotions->currentPage(),
                'limit' => $promotions->perPage(),
                'total' => $promotions->total(),
                'last_page' => $promotions->lastPage(),
            ],
            'currency' => (string) config('atutu.taxi.currency', 'MMK'),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate($this->rules());
        $promotion = TaxiPromotion::query()->create([
            ...$this->attributes($validated, $request),
        ]);

        $audit->log('admin.taxi_promotion_created', $request->user(), $promotion, [
            'code' => $promotion->code,
            'type' => $promotion->type,
            'value' => $promotion->value,
            'channel' => 'api',
        ]);

        return response()->json([
            'promotion' => $this->payload($promotion->fresh()),
        ], 201);
    }

    public function update(
        Request $request,
        TaxiPromotion $promotion,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate($this->rules());
        $before = $promotion->only(['code', 'type', 'value', 'is_active']);

        $promotion->forceFill([
            ...$this->attributes($validated, $request, $promotion),
        ])->save();

        $audit->log('admin.taxi_promotion_updated', $request->user(), $promotion, [
            'before' => $before,
            'after' => $promotion->only(['code', 'type', 'value', 'is_active']),
            'channel' => 'api',
        ]);

        return response()->json([
            'promotion' => $this->payload($promotion->fresh()->loadCount('redemption')),
        ]);
    }

    public function toggle(
        Request $request,
        TaxiPromotion $promotion,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

        $promotion->forceFill(['is_active' => ! $promotion->is_active])->save();

        $audit->log('admin.taxi_promotion_toggled', $request->user(), $promotion, [
            'is_active' => $promotion->is_active,
            'channel' => 'api',
        ]);

        return response()->json([
            'promotion' => $this->payload($promotion->fresh()->loadCount('redemption')),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'type' => ['required', Rule::in([TaxiPromotion::TYPE_PERCENT, TaxiPromotion::TYPE_FIXED])],
            'value' => ['required', 'integer', 'min:1'],
            'max_discount' => ['nullable', 'integer', 'min:0'],
            'min_fare' => ['nullable', 'integer', 'min:0'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:taxi_vehicle_types,id'],
            'first_ride_only' => ['nullable', 'boolean'],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_user_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(
        array $validated,
        Request $request,
        ?TaxiPromotion $promotion = null,
    ): array {
        $code = strtoupper(trim((string) $validated['code']));
        $type = (string) $validated['type'];
        $value = (int) $validated['value'];

        if ($type === TaxiPromotion::TYPE_PERCENT && $value > 10000) {
            throw ValidationException::withMessages([
                'value' => ['A percentage discount cannot exceed 100% (10000 basis points).'],
            ]);
        }

        $duplicate = TaxiPromotion::query()
            ->where('code', $code)
            ->when($promotion !== null, fn ($query) => $query->whereKeyNot($promotion->id))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'code' => ['This promo code is already in use.'],
            ]);
        }

        return [
            'code' => $code,
            'name' => trim((string) $validated['name']),
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'type' => $type,
            'value' => $value,
            'max_discount' => isset($validated['max_discount']) ? (int) $validated['max_discount'] : null,
            'min_fare' => (int) ($validated['min_fare'] ?? 0),
            'vehicle_type_id' => isset($validated['vehicle_type_id'])
                ? (int) $validated['vehicle_type_id']
                : null,
            'first_ride_only' => $request->has('first_ride_only')
                ? $request->boolean('first_ride_only')
                : (bool) ($promotion?->first_ride_only ?? false),
            'usage_limit' => isset($validated['usage_limit']) ? (int) $validated['usage_limit'] : null,
            'per_user_limit' => (int) ($validated['per_user_limit'] ?? $promotion?->per_user_limit ?? 1),
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'is_active' => $request->has('is_active')
                ? $request->boolean('is_active')
                : (bool) ($promotion?->is_active ?? true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(TaxiPromotion $promotion): array
    {
        return [
            'id' => $promotion->id,
            'code' => $promotion->code,
            'name' => $promotion->name,
            'description' => $promotion->description,
            'type' => $promotion->type,
            'value' => (int) $promotion->value,
            'max_discount' => $promotion->max_discount === null ? null : (int) $promotion->max_discount,
            'min_fare' => (int) $promotion->min_fare,
            'vehicle_type_id' => $promotion->vehicle_type_id,
            'first_ride_only' => (bool) $promotion->first_ride_only,
            'usage_limit' => $promotion->usage_limit === null ? null : (int) $promotion->usage_limit,
            'per_user_limit' => (int) $promotion->per_user_limit,
            'used_count' => (int) $promotion->used_count,
            'redemptions_count' => (int) ($promotion->redemption_count ?? 0),
            'remaining_uses' => $promotion->usage_limit === null
                ? null
                : max(0, (int) $promotion->usage_limit - (int) $promotion->used_count),
            'starts_at' => optional($promotion->starts_at)->toIso8601String(),
            'ends_at' => optional($promotion->ends_at)->toIso8601String(),
            'is_active' => (bool) $promotion->is_active,
            'created_at' => optional($promotion->created_at)->toIso8601String(),
        ];
    }
}
