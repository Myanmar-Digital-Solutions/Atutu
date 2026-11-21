<?php

namespace App\Modules\Mingalarpar\Services;

use App\Modules\Mingalarpar\Models\MarketCategory;
use App\Modules\Mingalarpar\Models\MarketMerchant;
use App\Modules\Mingalarpar\Models\MarketOffer;
use App\Modules\Mingalarpar\Models\MarketRedemption;
use App\Modules\Mingalarpar\Models\MingalarparCard;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Users\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MarketAdminService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return Collection<int, MarketCategory>
     */
    public function categories(): Collection
    {
        return MarketCategory::query()
            ->withCount('offers')
            ->ordered()
            ->get();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createCategory(array $data): MarketCategory
    {
        return MarketCategory::query()->create([
            'parent_id' => $data['parent_id'] ?? null,
            'slug' => $data['slug'] ?? $this->uniqueCategorySlug((string) $data['name']),
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'icon' => $data['icon'] ?? null,
            'image_url' => $data['image_url'] ?? null,
            'position' => $data['position'] ?? 0,
            'is_featured' => (bool) ($data['is_featured'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateCategory(MarketCategory $category, array $data): MarketCategory
    {
        $attributes = [];

        foreach ([
            'parent_id',
            'name',
            'description',
            'icon',
            'image_url',
            'position',
            'is_featured',
            'is_active',
        ] as $key) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $data[$key];
            }
        }

        if (isset($attributes['name']) && (string) $attributes['name'] !== $category->name) {
            $attributes['slug'] = $this->uniqueCategorySlug((string) $attributes['name'], $category->id);
        }

        if (array_key_exists('slug', $data) && ! empty($data['slug'])) {
            $attributes['slug'] = $this->uniqueCategorySlug((string) $data['slug'], $category->id);
        }

        if (isset($attributes['parent_id']) && $attributes['parent_id'] !== null) {
            $parentId = (int) $attributes['parent_id'];
            $seen = [];

            while ($parentId > 0 && ! isset($seen[$parentId])) {
                if ($parentId === $category->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => ['A category cannot be moved under itself or one of its children.'],
                    ]);
                }

                $seen[$parentId] = true;
                $parentId = (int) MarketCategory::query()->whereKey($parentId)->value('parent_id');
            }
        }

        $category->fill($attributes)->save();

        return $category->refresh();
    }

    public function deleteCategory(MarketCategory $category): void
    {
        if ($category->offers()->exists() || $category->children()->exists()) {
            throw ValidationException::withMessages([
                'category' => ['Move or remove the offers and child categories before deleting this category.'],
            ]);
        }

        $category->delete();
    }

    public function moveCategory(MarketCategory $category, string $direction): bool
    {
        $siblings = MarketCategory::query()
            ->where(fn (Builder $query) => $category->parent_id === null
                ? $query->whereNull('parent_id')
                : $query->where('parent_id', $category->parent_id))
            ->ordered()
            ->get()
            ->values();

        $index = $siblings->search(fn (MarketCategory $sibling): bool => $sibling->id === $category->id);
        $target = $direction === 'up' ? $index - 1 : $index + 1;

        if ($index === false || $target < 0 || $target >= $siblings->count()) {
            return false;
        }

        $ordered = $siblings->all();
        $item = array_splice($ordered, $index, 1)[0];
        array_splice($ordered, $target, 0, [$item]);

        foreach ($ordered as $position => $sibling) {
            $sibling->forceFill(['position' => $position])->save();
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function merchants(array $filters): LengthAwarePaginator
    {
        return MarketMerchant::query()
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('phone', 'like', $like));
            })
            ->with('owner:id,name,phone')
            ->withCount(['locations', 'offers'])
            ->latest('id')
            ->paginate(
                min(100, max(1, (int) ($filters['limit'] ?? 30))),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1)),
            );
    }

    public function approveMerchant(User $admin, MarketMerchant $merchant): MarketMerchant
    {
        $merchant->forceFill([
            'status' => MarketMerchant::STATUS_APPROVED,
            'verification_status' => MarketMerchant::VERIFICATION_VERIFIED,
            'approved_at' => now(),
            'approved_by' => $admin->id,
            'suspended_at' => null,
            'review_note' => null,
        ])->save();

        $this->notifications->notify(
            $merchant->owner_user_id,
            'mingalarpar.merchant_approved',
            'Your Mingalarpar merchant account is approved',
            $merchant->name.' can now publish offers.',
            ['merchant_id' => $merchant->id, 'slug' => $merchant->slug],
        );

        $this->audit->log('mingalarpar.merchant_approved', $admin, $merchant);

        return $merchant->refresh();
    }

    public function rejectMerchant(User $admin, MarketMerchant $merchant, string $note): MarketMerchant
    {
        $merchant->forceFill([
            'status' => MarketMerchant::STATUS_REJECTED,
            'verification_status' => MarketMerchant::VERIFICATION_REJECTED,
            'review_note' => mb_substr($note, 0, 255),
        ])->save();

        $this->notifications->notify(
            $merchant->owner_user_id,
            'mingalarpar.merchant_rejected',
            'Your Mingalarpar merchant account was not approved',
            $note,
            ['merchant_id' => $merchant->id, 'slug' => $merchant->slug],
        );

        $this->audit->log('mingalarpar.merchant_rejected', $admin, $merchant, ['reason' => $note]);

        return $merchant->refresh();
    }

    public function suspendMerchant(User $admin, MarketMerchant $merchant, ?string $note = null): MarketMerchant
    {
        $merchant->forceFill([
            'status' => MarketMerchant::STATUS_SUSPENDED,
            'suspended_at' => now(),
            'review_note' => $note === null ? $merchant->review_note : mb_substr($note, 0, 255),
        ])->save();

        $this->notifications->notify(
            $merchant->owner_user_id,
            'mingalarpar.merchant_suspended',
            'Your Mingalarpar merchant account is suspended',
            $note,
            ['merchant_id' => $merchant->id, 'slug' => $merchant->slug],
        );

        $this->audit->log('mingalarpar.merchant_suspended', $admin, $merchant, ['reason' => $note]);

        return $merchant->refresh();
    }

    public function reactivateMerchant(User $admin, MarketMerchant $merchant): MarketMerchant
    {
        return $this->approveMerchant($admin, $merchant);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function offers(array $filters): LengthAwarePaginator
    {
        return MarketOffer::query()
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['merchant_id']), fn (Builder $query) => $query->where('merchant_id', (int) $filters['merchant_id']))
            ->when(! empty($filters['category_id']), fn (Builder $query) => $query->where('category_id', (int) $filters['category_id']))
            ->when(! empty($filters['q']), fn (Builder $query) => $query->search((string) $filters['q']))
            ->with(['merchant:id,name,slug,status', 'category:id,slug,name'])
            ->withCount(['redemptions', 'favorites'])
            ->latest('id')
            ->paginate(
                min(100, max(1, (int) ($filters['limit'] ?? 30))),
                ['*'],
                'page',
                max(1, (int) ($filters['page'] ?? 1)),
            );
    }

    public function reviewOffer(User $admin, MarketOffer $offer, string $action, ?string $note = null): MarketOffer
    {
        $offer->loadMissing('merchant');

        if ($action === 'approve') {
            $now = now();
            $status = MarketOffer::STATUS_PUBLISHED;

            if ($offer->ends_at !== null && $offer->ends_at->isPast()) {
                $status = MarketOffer::STATUS_EXPIRED;
            } elseif ($offer->starts_at !== null && $offer->starts_at->isFuture()) {
                $status = MarketOffer::STATUS_SCHEDULED;
            }

            $offer->forceFill([
                'status' => $status,
                'review_note' => null,
                'reviewed_at' => $now,
                'reviewed_by' => $admin->id,
                'published_at' => $status === MarketOffer::STATUS_EXPIRED ? null : $now,
            ])->save();

            $this->notifications->notify(
                $offer->merchant->owner_user_id,
                'mingalarpar.offer_published',
                'Your Mingalarpar offer is live',
                $offer->title.' is now '.$status.'.',
                ['offer_id' => $offer->id, 'merchant_id' => $offer->merchant_id, 'slug' => $offer->slug],
            );

            $this->audit->log('mingalarpar.offer_published', $admin, $offer, ['status' => $status]);

            return $offer->refresh()->load('merchant');
        }

        if ($action === 'reject') {
            $offer->forceFill([
                'status' => MarketOffer::STATUS_DRAFT,
                'review_note' => $note === null ? null : mb_substr($note, 0, 255),
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
                'published_at' => null,
            ])->save();

            $this->notifications->notify(
                $offer->merchant->owner_user_id,
                'mingalarpar.offer_rejected',
                'Your Mingalarpar offer needs changes',
                $offer->title.($note === null ? ' was returned to draft.' : ': '.$note),
                ['offer_id' => $offer->id, 'merchant_id' => $offer->merchant_id, 'slug' => $offer->slug],
            );

            $this->audit->log('mingalarpar.offer_rejected', $admin, $offer, ['reason' => $note]);

            return $offer->refresh()->load('merchant');
        }

        if ($action === 'suspend') {
            $offer->forceFill([
                'status' => MarketOffer::STATUS_SUSPENDED,
                'review_note' => $note === null ? null : mb_substr($note, 0, 255),
                'reviewed_at' => now(),
                'reviewed_by' => $admin->id,
            ])->save();

            $this->audit->log('mingalarpar.offer_suspended', $admin, $offer, ['reason' => $note]);

            return $offer->refresh()->load('merchant');
        }

        throw ValidationException::withMessages([
            'action' => ['The review action must be approve, reject or suspend.'],
        ]);
    }

    public function featureOffer(User $admin, MarketOffer $offer, bool $featured): MarketOffer
    {
        $offer->forceFill(['is_featured' => $featured])->save();

        $this->audit->log($featured ? 'mingalarpar.offer_featured' : 'mingalarpar.offer_unfeatured', $admin, $offer);

        return $offer->refresh();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function redemptions(array $filters): LengthAwarePaginator
    {
        return MarketRedemption::query()
            ->when(! empty($filters['status']), fn (Builder $query) => $query->where('status', $filters['status']))
            ->when(! empty($filters['merchant_id']), fn (Builder $query) => $query->where('merchant_id', (int) $filters['merchant_id']))
            ->when(! empty($filters['offer_id']), fn (Builder $query) => $query->where('offer_id', (int) $filters['offer_id']))
            ->when(! empty($filters['q']), function (Builder $query) use ($filters): void {
                $like = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
                $query->where(fn (Builder $query) => $query
                    ->where('reference', 'like', $like)
                    ->orWhereHas('coupon', fn (Builder $coupon) => $coupon->where('code', 'like', $like)));
            })
            ->when(! empty($filters['from']), fn (Builder $query) => $query->where('created_at', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn (Builder $query) => $query->where('created_at', '<=', $filters['to']))
            ->with(['offer:id,title,slug', 'merchant:id,name,slug', 'coupon', 'user:id,name,phone'])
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
    public function stats(): array
    {
        $monthStart = now()->startOfMonth();
        $completed = MarketRedemption::query()->where('status', MarketRedemption::STATUS_COMPLETED);

        return [
            'members' => [
                'total' => MingalarparCard::query()->distinct()->count('user_id'),
                'active' => MingalarparCard::query()->current()->distinct()->count('user_id'),
                'expired' => MingalarparCard::query()->where('status', MingalarparCard::STATUS_EXPIRED)->count(),
                'revenue_this_month' => (int) MingalarparCard::query()
                    ->where('created_at', '>=', $monthStart)
                    ->sum('price_paid'),
            ],
            'merchants' => [
                'total' => MarketMerchant::query()->count(),
                'approved' => MarketMerchant::query()->approved()->count(),
                'pending' => MarketMerchant::query()->where('status', MarketMerchant::STATUS_PENDING)->count(),
            ],
            'offers' => [
                'published' => MarketOffer::query()->where('status', MarketOffer::STATUS_PUBLISHED)->count(),
                'pending' => MarketOffer::query()->where('status', MarketOffer::STATUS_PENDING)->count(),
            ],
            'redemptions' => [
                'total' => MarketRedemption::query()->count(),
                'completed' => (clone $completed)->count(),
                'active' => MarketRedemption::query()->where('status', MarketRedemption::STATUS_ACTIVE)->count(),
                'pending' => MarketRedemption::query()->where('status', MarketRedemption::STATUS_PENDING)->count(),
            ],
            'savings' => [
                'total' => (int) (clone $completed)->sum('discount_amount'),
                'this_month' => (int) (clone $completed)->where('completed_at', '>=', $monthStart)->sum('discount_amount'),
            ],
            'recent_redemptions' => MarketRedemption::query()
                ->with(['offer:id,title,slug', 'merchant:id,name,slug', 'user:id,name'])
                ->latest('id')
                ->limit(10)
                ->get(),
        ];
    }

    private function uniqueCategorySlug(string $value, ?int $ignoreId = null): string
    {
        $base = Str::slug($value) ?: 'category';
        $slug = $base;
        $suffix = 2;

        while (MarketCategory::query()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
