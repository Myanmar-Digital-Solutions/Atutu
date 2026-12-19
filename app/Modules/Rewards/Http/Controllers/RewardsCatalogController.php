<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Http\Controllers;

use App\Modules\Rewards\Models\RewardMerchant;
use App\Modules\Rewards\Models\RewardOutlet;
use App\Modules\Rewards\Models\RewardPointBatch;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The merchant and outlet catalogue: who pays points, where, and at what rate.
 *
 * A member sees the brand family the way the programme describes it, and the
 * outlets of one brand when they want to know which store is nearest.
 */
class RewardsCatalogController extends Controller
{
    public function merchants(Request $request): JsonResponse
    {
        $merchants = RewardMerchant::query()
            ->withCount(['outlets' => fn (Builder $query) => $query->where('is_active', true)])
            ->when(
                ! $request->boolean('all'),
                fn (Builder $query) => $query->where('is_active', true),
            )
            ->orderBy('position')
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $merchants
                ->map(fn (RewardMerchant $merchant) => $this->merchantPayload($merchant))
                ->values()
                ->all(),
            'meta' => [
                'total' => $merchants->count(),
                'currency' => (string) config('atutu.rewards.currency', 'MMK'),
            ],
        ]);
    }

    public function merchant(Request $request, RewardMerchant $merchant): JsonResponse
    {
        $outlets = $this->outletQuery($request, $merchant->id)
            ->limit($this->limit($request))
            ->get();

        return response()->json([
            'data' => $this->merchantPayload($merchant) + [
                'outlets' => $outlets
                    ->map(fn (RewardOutlet $outlet) => $this->outletPayload($outlet))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function outlets(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'merchant' => ['nullable', 'string', 'max:60'],
            'city' => ['nullable', 'string', 'max:80'],
            'q' => ['nullable', 'string', 'max:80'],
        ]);

        $query = RewardOutlet::query()
            ->with('merchant:id,slug,name,name_my,kind')
            ->where('is_active', true);

        if (isset($validated['merchant'])) {
            $query->whereHas('merchant', fn (Builder $inner) => $inner->where('slug', $validated['merchant']));
        }

        if (isset($validated['city'])) {
            $query->where('city', 'like', '%'.trim($validated['city']).'%');
        }

        if (isset($validated['q'])) {
            $term = trim($validated['q']);

            $query->where(fn (Builder $inner) => $inner
                ->where('name', 'like', '%'.$term.'%')
                ->orWhere('name_my', 'like', '%'.$term.'%')
                ->orWhere('city', 'like', '%'.$term.'%')
                ->orWhere('address', 'like', '%'.$term.'%'));
        }

        $outlets = $query
            ->orderBy('position')
            ->orderBy('name')
            ->limit($this->limit($request))
            ->get();

        return response()->json([
            'data' => $outlets
                ->map(fn (RewardOutlet $outlet) => $this->outletPayload($outlet))
                ->values()
                ->all(),
            'meta' => [
                'total' => (int) (clone $query)->count(),
                'cities' => $this->cities(),
                'merchants' => $this->merchantOptions(),
            ],
        ]);
    }

    /**
     * Where a member's outstanding points were earned, so the merchant list can
     * say "you earned N points here" instead of showing a bare logo grid.
     */
    public function earnedByMerchant(Request $request): JsonResponse
    {
        $rows = RewardPointBatch::query()
            ->where('user_id', $request->user()->id)
            ->where('status', RewardPointBatch::STATUS_OPEN)
            ->where('points', '>', 0)
            ->selectRaw('merchant_id, SUM(points) as points, MAX(expires_at) as next_expiry')
            ->groupBy('merchant_id')
            ->orderByDesc('points')
            ->get();

        $merchants = RewardMerchant::query()
            ->whereIn('id', $rows->pluck('merchant_id')->filter()->values()->all())
            ->get()
            ->keyBy('id');

        return response()->json([
            'data' => $rows
                ->map(function (RewardPointBatch $row) use ($merchants): array {
                    $merchant = $row->merchant_id !== null ? $merchants->get((int) $row->merchant_id) : null;

                    return [
                        'merchant' => $merchant !== null ? [
                            'id' => (int) $merchant->id,
                            'slug' => $merchant->slug,
                            'name' => $merchant->name,
                            'name_my' => $merchant->name_my,
                            'kind' => $merchant->kind,
                            'logo_path' => $merchant->logo_path,
                        ] : null,
                        'points' => (int) $row->points,
                        'next_expiry_at' => $row->next_expiry !== null
                            ? Carbon::parse($row->next_expiry)->toIso8601String()
                            : null,
                    ];
                })
                ->values()
                ->all(),
        ]);
    }

    /**
     * @param  Builder<RewardOutlet>  $query
     * @return Builder<RewardOutlet>
     */
    private function outletQuery(Request $request, ?int $merchantId = null): Builder
    {
        return RewardOutlet::query()
            ->with('merchant:id,slug,name,name_my,kind')
            ->where('is_active', true)
            ->when($merchantId !== null, fn (Builder $query) => $query->where('merchant_id', $merchantId))
            ->orderBy('position')
            ->orderBy('name');
    }

    private function limit(Request $request): int
    {
        return min(200, max(1, (int) $request->query('limit', config('atutu.rewards.outlet_page_size', 50))));
    }

    /**
     * @return array<string, mixed>
     */
    private function merchantPayload(RewardMerchant $merchant): array
    {
        $earnAmount = $merchant->earnAmount();
        $points = $merchant->pointsPerAmount();

        return [
            'id' => (int) $merchant->id,
            'slug' => $merchant->slug,
            'name' => $merchant->name,
            'name_my' => $merchant->name_my,
            'kind' => $merchant->kind,
            'summary' => $merchant->summary,
            'summary_my' => $merchant->summary_my,
            'logo_path' => $merchant->logo_path,
            'earn_amount' => $earnAmount,
            'points_per_amount' => $points,
            'rate_label' => $points > 0
                ? number_format($points).' pt / '.number_format($earnAmount)
                : 'No points',
            'discount_percent' => $merchant->discount_percent,
            'redeem_enabled' => (bool) $merchant->redeem_enabled,
            'is_active' => (bool) $merchant->is_active,
            'outlets_count' => $merchant->relationLoaded('outlets')
                ? $merchant->outlets->count()
                : (int) ($merchant->outlets_count ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function outletPayload(RewardOutlet $outlet): array
    {
        return [
            'id' => (int) $outlet->id,
            'name' => $outlet->name,
            'name_my' => $outlet->name_my,
            'city' => $outlet->city,
            'address' => $outlet->address,
            'phone' => $outlet->phone,
            'merchant' => $outlet->merchant !== null ? [
                'id' => (int) $outlet->merchant->id,
                'slug' => $outlet->merchant->slug,
                'name' => $outlet->merchant->name,
                'name_my' => $outlet->merchant->name_my,
                'kind' => $outlet->merchant->kind,
                'logo_path' => $outlet->merchant->logo_path,
            ] : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function cities(): array
    {
        return RewardOutlet::query()
            ->where('is_active', true)
            ->whereNotNull('city')
            ->distinct()
            ->orderBy('city')
            ->pluck('city')
            ->map(fn (?string $city) => (string) $city)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function merchantOptions(): array
    {
        return RewardMerchant::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'name_my', 'kind', 'logo_path'])
            ->map(fn (RewardMerchant $merchant) => [
                'slug' => $merchant->slug,
                'name' => $merchant->name,
                'name_my' => $merchant->name_my,
                'kind' => $merchant->kind,
                'logo_path' => $merchant->logo_path,
            ])
            ->values()
            ->all();
    }
}