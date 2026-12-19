<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MarketLocation;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketOfferMedia;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarketMerchantService
{
    public function __construct(
        private readonly MarketCatalogService $catalog,
        private readonly AuditLogger $audit,
    ) {}

    public function merchantFor(User $user): MarketMerchant
    {
        $merchant = MarketMerchant::query()
            ->where(function (Builder $query) use ($user): void {
                $query->where('owner_user_id', $user->id)
                    ->orWhereHas('staff', fn (Builder $staff) => $staff
                        ->where('user_id', $user->id)
                        ->where('is_active', true));
            })
            ->orderByDesc('id')
            ->first();

        if ($merchant === null) {
            throw new AuthorizationException('You do not manage a Mingalarpar merchant account.');
        }

        return $merchant;
    }

    public function ownedMerchantFor(User $user): ?MarketMerchant
    {
        return MarketMerchant::query()
            ->where('owner_user_id', $user->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The applicant-side answer to "where is my merchant application?" — it never
     * throws for a member who has not applied yet.
     *
     * @return array{applied: bool, status: ?string, approved: bool, can_apply: bool, review_note: ?string, merchant: ?MarketMerchant}
     */
    public function applicationStatus(User $user): array
    {
        $merchant = $this->ownedMerchantFor($user);

        return [
            'applied' => $merchant !== null,
            'status' => $merchant?->status,
            'approved' => $merchant?->isApproved() ?? false,
            'can_apply' => $merchant === null || $merchant->status === MarketMerchant::STATUS_REJECTED,
            'review_note' => $merchant?->review_note,
            'merchant' => $merchant,
        ];
    }

    /**
     * A member applies to run a market merchant account (or resubmits a rejected
     * one). The row lands in `pending`, which is exactly what the existing admin
     * approve/reject desk already lists and reviews.
     *
     * @param  array<string, mixed>  $data
     */
    public function apply(User $user, array $data): MarketMerchant
    {
        $existing = $this->ownedMerchantFor($user);

        if ($existing !== null && $existing->status !== MarketMerchant::STATUS_REJECTED) {
            $message = $existing->status === MarketMerchant::STATUS_PENDING
                ? 'Your merchant application is already under review.'
                : 'You already manage a Mingalarpar merchant account.';

            throw ValidationException::withMessages(['merchant' => [$message]]);
        }

        $attributes = [
            'name' => (string) $data['name'],
            'description' => $data['description'] ?? null,
            'logo_url' => $data['logo_url'] ?? null,
            'cover_url' => $data['cover_url'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'website' => $data['website'] ?? null,
        ];

        if ($existing !== null) {
            $existing->fill($attributes);
            $existing->status = MarketMerchant::STATUS_PENDING;
            $existing->verification_status = MarketMerchant::VERIFICATION_UNVERIFIED;
            $existing->review_note = null;
            $existing->suspended_at = null;
            $existing->save();

            $this->audit->log('mingalarpar.merchant_applied', $user, $existing, ['resubmitted' => true]);

            return $existing->refresh();
        }

        $merchant = MarketMerchant::query()->create([
            ...$attributes,
            'owner_user_id' => $user->id,
            'slug' => $this->catalog->merchantSlugFor((string) $data['name']),
            'status' => MarketMerchant::STATUS_PENDING,
            'verification_status' => MarketMerchant::VERIFICATION_UNVERIFIED,
            'is_featured' => false,
        ]);

        $this->audit->log('mingalarpar.merchant_applied', $user, $merchant);

        return $merchant->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateProfile(User $user, array $data): MarketMerchant
    {
        $merchant = $this->merchantFor($user);

        $merchant->fill([
            'name' => $data['name'] ?? $merchant->name,
            'description' => $data['description'] ?? $merchant->description,
            'logo_url' => $data['logo_url'] ?? $merchant->logo_url,
            'cover_url' => $data['cover_url'] ?? $merchant->cover_url,
            'phone' => $data['phone'] ?? $merchant->phone,
            'email' => $data['email'] ?? $merchant->email,
            'website' => $data['website'] ?? $merchant->website,
        ]);

        if ($merchant->status === MarketMerchant::STATUS_REJECTED) {
            $merchant->status = MarketMerchant::STATUS_PENDING;
            $merchant->review_note = null;
        }

        $merchant->save();

        $this->audit->log('mingalarpar.merchant_profile_updated', $user, $merchant);

        return $merchant->refresh();
    }

    public function offerFor(User $user, MarketOffer $offer): MarketOffer
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsOffer($merchant, $offer);

        return $offer->load(['category', 'media', 'locations', 'merchant']);
    }

    public function locationFor(User $user, MarketLocation $location): MarketLocation
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsLocation($merchant, $location);

        return $location->load('hours');
    }

    /**
     * @return Collection<int, MarketLocation>
     */
    public function locations(User $user): Collection
    {
        return $this->merchantFor($user)
            ->locations()
            ->with('hours')
            ->orderByDesc('is_primary')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createLocation(User $user, array $data): MarketLocation
    {
        $merchant = $this->merchantFor($user);
        $this->assertLocationLimit($merchant);

        return DB::transaction(function () use ($user, $merchant, $data): MarketLocation {
            if (($data['is_primary'] ?? false) === true) {
                $merchant->locations()->update(['is_primary' => false]);
            }

            $location = $merchant->locations()->create([
                'name' => $data['name'],
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'township' => $data['township'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'phone' => $data['phone'] ?? null,
                'is_primary' => (bool) ($data['is_primary'] ?? false),
                'status' => MarketLocation::STATUS_ACTIVE,
            ]);

            if (isset($data['hours']) && is_array($data['hours'])) {
                $this->syncHours($location, $data['hours']);
            }

            $this->audit->log('mingalarpar.merchant_location_created', $user, $location);

            return $location->load('hours');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateLocation(User $user, MarketLocation $location, array $data): MarketLocation
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsLocation($merchant, $location);

        return DB::transaction(function () use ($user, $merchant, $location, $data): MarketLocation {
            if (($data['is_primary'] ?? false) === true) {
                $merchant->locations()->whereKeyNot($location->id)->update(['is_primary' => false]);
            }

            $location->fill([
                'name' => $data['name'] ?? $location->name,
                'address' => $data['address'] ?? $location->address,
                'city' => $data['city'] ?? $location->city,
                'township' => $data['township'] ?? $location->township,
                'latitude' => $data['latitude'] ?? $location->latitude,
                'longitude' => $data['longitude'] ?? $location->longitude,
                'phone' => $data['phone'] ?? $location->phone,
                'is_primary' => $data['is_primary'] ?? $location->is_primary,
                'status' => $data['status'] ?? $location->status,
            ])->save();

            if (array_key_exists('hours', $data) && is_array($data['hours'])) {
                $this->syncHours($location, $data['hours']);
            }

            $this->audit->log('mingalarpar.merchant_location_updated', $user, $location);

            return $location->refresh()->load('hours');
        });
    }

    public function deleteLocation(User $user, MarketLocation $location): void
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsLocation($merchant, $location);

        DB::transaction(function () use ($user, $merchant, $location): void {
            $wasPrimary = $location->is_primary;

            $location->offerLinks()->delete();
            $location->delete();

            if ($wasPrimary) {
                $next = $merchant->locations()->active()->orderBy('name')->first();
                $next?->forceFill(['is_primary' => true])->save();
            }

            $this->audit->log('mingalarpar.merchant_location_deleted', $user, $location);
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function offers(User $user, array $filters): LengthAwarePaginator
    {
        $merchant = $this->merchantFor($user);

        return MarketOffer::query()
            ->where('merchant_id', $merchant->id)
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['q']), fn (Builder $query) => $query->search((string) $filters['q']))
            ->with(['category:id,slug,name', 'media', 'locations:id,name'])
            ->withCount(['redemptions', 'favorites'])
            ->latest('id')
            ->paginate(
                min(50, max(1, (int) ($filters['limit'] ?? 20))),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1)),
            );
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>|null  $media
     * @param  list<int>|null  $locationIds
     */
    public function createOffer(User $user, array $data, ?array $media = null, ?array $locationIds = null): MarketOffer
    {
        $merchant = $this->merchantFor($user);

        if ($merchant->status !== MarketMerchant::STATUS_APPROVED) {
            throw ValidationException::withMessages([
                'merchant' => ['Your merchant account must be approved before you can create offers.'],
            ]);
        }

        return DB::transaction(function () use ($user, $merchant, $data, $media, $locationIds): MarketOffer {
            $offer = MarketOffer::query()->create([
                'merchant_id' => $merchant->id,
                'category_id' => $data['category_id'] ?? null,
                'title' => $data['title'],
                'slug' => $this->catalog->slugFor($data['slug'] ?? $data['title']),
                'description' => $data['description'] ?? null,
                'terms' => $data['terms'] ?? null,
                'discount_type' => $data['discount_type'],
                'discount_value' => $data['discount_value'] ?? 0,
                'original_price' => $data['original_price'] ?? null,
                'discounted_price' => $data['discounted_price'] ?? null,
                'max_discount' => $data['max_discount'] ?? null,
                'min_spend' => $data['min_spend'] ?? 0,
                'redemption_method' => $data['redemption_method'] ?? MarketOffer::METHOD_CODE,
                'max_redemptions' => $data['max_redemptions'] ?? null,
                'per_member_limit' => $data['per_member_limit'] ?? 1,
                'requires_membership' => $data['requires_membership'] ?? true,
                'min_tier_rank' => $data['min_tier_rank'] ?? 0,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'status' => MarketOffer::STATUS_DRAFT,
                'is_featured' => false,
                'cover_url' => $data['cover_url'] ?? null,
                'created_by' => $user->id,
            ]);

            $this->syncOfferRelations($offer, $merchant, $media, $locationIds);

            $this->audit->log('mingalarpar.offer_created', $user, $offer);

            return $offer->load(['category', 'media', 'locations']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>|null  $media
     * @param  list<int>|null  $locationIds
     */
    public function updateOffer(
        User $user,
        MarketOffer $offer,
        array $data,
        ?array $media = null,
        ?array $locationIds = null,
    ): MarketOffer {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsOffer($merchant, $offer);

        if ($offer->status === MarketOffer::STATUS_ARCHIVED) {
            throw ValidationException::withMessages([
                'offer' => ['An archived offer cannot be edited.'],
            ]);
        }

        return DB::transaction(function () use ($user, $merchant, $offer, $data, $media, $locationIds): MarketOffer {
            $material = collect([
                'discount_type',
                'discount_value',
                'max_discount',
                'min_spend',
                'max_redemptions',
                'per_member_limit',
                'starts_at',
                'ends_at',
                'requires_membership',
                'min_tier_rank',
            ])->contains(fn (string $key) => array_key_exists($key, $data));

            $attributes = collect($data)->only([
                'category_id',
                'title',
                'description',
                'terms',
                'discount_type',
                'discount_value',
                'original_price',
                'discounted_price',
                'max_discount',
                'min_spend',
                'redemption_method',
                'max_redemptions',
                'per_member_limit',
                'requires_membership',
                'min_tier_rank',
                'starts_at',
                'ends_at',
                'cover_url',
            ])->all();

            if (isset($attributes['title']) && $attributes['title'] !== $offer->title) {
                $attributes['slug'] = $this->catalog->slugFor((string) $attributes['title'], $offer->id);
            }

            if (array_key_exists('slug', $data) && ! empty($data['slug'])) {
                $attributes['slug'] = $this->catalog->slugFor((string) $data['slug'], $offer->id);
            }

            $offer->fill($attributes);

            if ($material && in_array($offer->status, [MarketOffer::STATUS_PUBLISHED, MarketOffer::STATUS_SCHEDULED], true)) {
                $offer->status = MarketOffer::STATUS_PENDING;
                $offer->published_at = null;
                $offer->reviewed_at = null;
                $offer->reviewed_by = null;
                $offer->review_note = null;
            }

            $offer->save();

            $this->syncOfferRelations($offer, $merchant, $media, $locationIds);

            $this->audit->log('mingalarpar.offer_updated', $user, $offer);

            return $offer->refresh()->load(['category', 'media', 'locations']);
        });
    }

    public function deleteOffer(User $user, MarketOffer $offer): MarketOffer
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsOffer($merchant, $offer);

        if (in_array($offer->status, [MarketOffer::STATUS_PUBLISHED, MarketOffer::STATUS_SCHEDULED], true)) {
            $offer->forceFill(['status' => MarketOffer::STATUS_ARCHIVED])->save();
        } else {
            $offer->delete();
        }

        $this->audit->log('mingalarpar.offer_archived', $user, $offer);

        return $offer->refresh();
    }

    public function submitOffer(User $user, MarketOffer $offer): MarketOffer
    {
        $merchant = $this->merchantFor($user);
        $this->assertOwnsOffer($merchant, $offer);

        if (! in_array($offer->status, [MarketOffer::STATUS_DRAFT, MarketOffer::STATUS_PENDING], true)) {
            throw ValidationException::withMessages([
                'offer' => ['Only a draft offer can be submitted for review.'],
            ]);
        }

        $offer->forceFill([
            'status' => MarketOffer::STATUS_PENDING,
            'review_note' => null,
        ])->save();

        $this->audit->log('mingalarpar.offer_submitted', $user, $offer);

        return $offer->refresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function redemptions(User $user, array $filters): LengthAwarePaginator
    {
        $merchant = $this->merchantFor($user);

        return MarketRedemption::query()
            ->where('merchant_id', $merchant->id)
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['offer_id']), fn (Builder $query) => $query->where('offer_id', (int) $filters['offer_id']))
            ->when(! empty($filters['q']), fn (Builder $query) => $query->where(function (Builder $query) use ($filters): void {
                $query->where('reference', 'like', '%'.addcslashes((string) $filters['q'], '%_\\').'%')
                    ->orWhereHas('coupon', fn (Builder $coupon) => $coupon
                        ->where('code', 'like', '%'.addcslashes((string) $filters['q'], '%_\\').'%'));
            }))
            ->with(['offer:id,title,slug', 'coupon', 'user:id,name,phone', 'location:id,name'])
            ->latest('id')
            ->paginate(
                min(100, max(1, (int) ($filters['limit'] ?? 30))),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1)),
            );
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(User $user): array
    {
        $merchant = $this->merchantFor($user);
        $since = Carbon::now()->subDays(30);

        $completed = MarketRedemption::query()
            ->where('merchant_id', $merchant->id)
            ->where('status', MarketRedemption::STATUS_COMPLETED);

        $daily = MarketRedemption::query()
            ->selectRaw('DATE(completed_at) as day, COUNT(*) as redemptions, COALESCE(SUM(discount_amount), 0) as savings')
            ->where('merchant_id', $merchant->id)
            ->where('status', MarketRedemption::STATUS_COMPLETED)
            ->where('completed_at', '>=', $since)
            ->groupByRaw('DATE(completed_at)')
            ->orderBy('day')
            ->get()
            ->map(fn ($row) => [
                'day' => (string) $row->day,
                'redemptions' => (int) $row->redemptions,
                'savings' => (int) $row->savings,
            ])
            ->all();

        return [
            'merchant' => $merchant,
            'offers' => [
                'total' => MarketOffer::query()->where('merchant_id', $merchant->id)->count(),
                'published' => MarketOffer::query()->where('merchant_id', $merchant->id)->where('status', MarketOffer::STATUS_PUBLISHED)->count(),
                'pending' => MarketOffer::query()->where('merchant_id', $merchant->id)->where('status', MarketOffer::STATUS_PENDING)->count(),
            ],
            'redemptions' => [
                'total' => MarketRedemption::query()->where('merchant_id', $merchant->id)->count(),
                'completed' => (clone $completed)->count(),
                'active' => MarketRedemption::query()->where('merchant_id', $merchant->id)->where('status', MarketRedemption::STATUS_ACTIVE)->count(),
                'unique_members' => (clone $completed)->distinct()->count('user_id'),
            ],
            'savings' => [
                'total' => (int) (clone $completed)->sum('discount_amount'),
                'last_30_days' => (int) (clone $completed)->where('completed_at', '>=', $since)->sum('discount_amount'),
            ],
            'daily' => $daily,
            'top_offers' => MarketOffer::query()
                ->where('merchant_id', $merchant->id)
                ->orderByDesc('redemption_count')
                ->limit(5)
                ->get(['id', 'title', 'slug', 'redemption_count']),
        ];
    }

    /**
     * @param  array<string, mixed>  $hours
     */
    private function syncHours(MarketLocation $location, array $hours): void
    {
        $location->hours()->delete();

        foreach ($hours as $entry) {
            if (! is_array($entry) || ! isset($entry['day_of_week'])) {
                continue;
            }

            $day = (int) $entry['day_of_week'];

            if ($day < 0 || $day > 6) {
                continue;
            }

            $location->hours()->create([
                'day_of_week' => $day,
                'opens_at' => $entry['opens_at'] ?? null,
                'closes_at' => $entry['closes_at'] ?? null,
                'is_closed' => (bool) ($entry['is_closed'] ?? false),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>|null  $media
     * @param  list<int>|null  $locationIds
     */
    private function syncOfferRelations(
        MarketOffer $offer,
        MarketMerchant $merchant,
        ?array $media,
        ?array $locationIds,
    ): void {
        if ($media !== null) {
            $offer->media()->delete();

            foreach (array_slice($media, 0, max(1, (int) config('mingalarpar.market.max_offer_media', 8))) as $position => $item) {
                if (! is_array($item) || empty($item['url'])) {
                    continue;
                }

                MarketOfferMedia::query()->create([
                    'offer_id' => $offer->id,
                    'url' => (string) $item['url'],
                    'type' => (string) ($item['type'] ?? 'image'),
                    'alt' => isset($item['alt']) ? mb_substr((string) $item['alt'], 0, 160) : null,
                    'position' => $position,
                ]);
            }
        }

        if ($locationIds !== null) {
            $owned = $merchant->locations()
                ->whereIn('id', array_map('intval', $locationIds))
                ->pluck('id')
                ->all();

            if (count($owned) !== count(array_unique(array_map('intval', $locationIds)))) {
                throw ValidationException::withMessages([
                    'location_ids' => ['One or more branches do not belong to this merchant.'],
                ]);
            }

            $offer->locations()->sync($owned);
        }
    }

    private function assertOwnsLocation(MarketMerchant $merchant, MarketLocation $location): void
    {
        if ($location->merchant_id !== $merchant->id) {
            throw new AuthorizationException('This branch belongs to another merchant.');
        }
    }

    private function assertOwnsOffer(MarketMerchant $merchant, MarketOffer $offer): void
    {
        if ($offer->merchant_id !== $merchant->id) {
            throw new AuthorizationException('This offer belongs to another merchant.');
        }
    }

    private function assertLocationLimit(MarketMerchant $merchant): void
    {
        $limit = max(1, (int) config('mingalarpar.market.max_locations', 20));

        if ($merchant->locations()->count() >= $limit) {
            throw ValidationException::withMessages([
                'locations' => ['A merchant can have at most '.$limit.' branches.'],
            ]);
        }
    }
}
