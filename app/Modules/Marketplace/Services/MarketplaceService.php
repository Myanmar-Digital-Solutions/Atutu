<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Models\MarketplaceFavorite;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Support\MarketplaceImageStorage;
use App\Modules\Memberships\Models\LoyaltyTransaction;
use App\Modules\Memberships\Services\LoyaltyService;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateOffer;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\PointBid\Services\AuctionService;
use App\Modules\PointBid\Services\PredictionService;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\WalletTransaction;
use App\Modules\Wallet\Services\WalletService;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MarketplaceService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly MarketplaceImageStorage $images,
        private readonly WalletService $wallet,
        private readonly PredictionService $predictions,
        private readonly AuctionService $auctions,
        private readonly LoyaltyService $loyalty,
    ) {}

    public function currency(): string
    {
        return (string) config('atutu.marketplace.currency', 'MMK');
    }

    public function defaultExpiryDays(): int
    {
        return max(1, (int) config('atutu.marketplace.default_expiry_days', 30));
    }

    public function maxExpiryDays(): int
    {
        return max($this->defaultExpiryDays(), (int) config('atutu.marketplace.max_expiry_days', 90));
    }

    public function maxImages(): int
    {
        return max(1, (int) config('atutu.marketplace.max_images', 8));
    }

    public function imageMaxKb(): int
    {
        return max(256, (int) config('atutu.marketplace.image_max_kb', 5120));
    }

    public function maxActiveListings(): int
    {
        return max(1, (int) config('atutu.marketplace.max_active_listings', 50));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $seller, array $attributes): MarketplaceListing
    {
        $active = MarketplaceListing::query()
            ->where('user_id', $seller->id)
            ->whereIn('status', [MarketplaceListing::STATUS_ACTIVE, MarketplaceListing::STATUS_RESERVED])
            ->count();

        if ($active >= $this->maxActiveListings()) {
            throw ValidationException::withMessages([
                'listing' => ['You have reached the maximum number of active listings. Mark one as sold or pause it first.'],
            ]);
        }

        $days = $this->clampExpiryDays($attributes['expires_in_days'] ?? null);
        $priceType = $attributes['price_type'] ?? MarketplaceListing::PRICE_NEGOTIABLE;
        $saleMode = $attributes['sale_mode'] ?? MarketplaceListing::MODE_PUBLIC;

        if (! in_array($saleMode, MarketplaceListing::SALE_MODES, true)) {
            throw ValidationException::withMessages([
                'sale_mode' => ['Choose public or private listing mode.'],
            ]);
        }

        $listing = DB::transaction(function () use ($seller, $attributes, $days, $priceType, $saleMode): MarketplaceListing {
            $listing = MarketplaceListing::query()->create([
                'user_id' => $seller->id,
                'title' => trim($attributes['title']),
                'slug' => $this->uniqueSlug($attributes['title']),
                'description' => isset($attributes['description']) ? trim((string) $attributes['description']) : null,
                'listing_type' => $attributes['listing_type'] ?? MarketplaceListing::TYPE_SELL,
                'sale_mode' => $saleMode,
                'category' => $attributes['category'] ?? MarketplaceListing::CATEGORY_OTHER,
                'condition' => ($attributes['listing_type'] ?? MarketplaceListing::TYPE_SELL) === MarketplaceListing::TYPE_WANTED
                    ? null
                    : ($attributes['condition'] ?? null),
                'price_type' => $priceType,
                'price' => $this->priceFor($priceType, $attributes['price'] ?? null),
                'currency' => strtoupper((string) ($attributes['currency'] ?? $this->currency())),
                'brand' => $this->cleanString($attributes['brand'] ?? null),
                'model' => $this->cleanString($attributes['model'] ?? null),
                'quantity' => max(1, (int) ($attributes['quantity'] ?? 1)),
                'location' => $this->cleanString($attributes['location'] ?? null),
                'latitude' => $attributes['latitude'] ?? null,
                'longitude' => $attributes['longitude'] ?? null,
                'contact_phone' => $this->cleanString($attributes['contact_phone'] ?? null),
                'contact_email' => $this->cleanString($attributes['contact_email'] ?? null),
                'delivery_options' => $this->deliveryOptions($attributes['delivery_options'] ?? null),
                'status' => MarketplaceListing::STATUS_ACTIVE,
                'is_featured' => false,
                'views_count' => 0,
                'favorites_count' => 0,
                'offers_count' => 0,
                'expires_at' => now()->addDays($days),
            ]);

            $this->chargePrivateListingFee($seller, $listing);

            return $listing;
        });

        return $listing->refresh()->load(['seller', 'images']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(MarketplaceListing $listing, array $attributes): MarketplaceListing
    {
        if (array_key_exists('sale_mode', $attributes)) {
            $this->assertSaleModeChangeAllowed($listing, (string) $attributes['sale_mode']);
        }

        $priceType = $attributes['price_type'] ?? $listing->price_type;

        if (array_key_exists('price_type', $attributes) || array_key_exists('price', $attributes)) {
            $attributes['price'] = $this->priceFor(
                $priceType,
                array_key_exists('price', $attributes) ? $attributes['price'] : $listing->price,
            );
        }

        if (array_key_exists('listing_type', $attributes)
            && $attributes['listing_type'] === MarketplaceListing::TYPE_WANTED) {
            $attributes['condition'] = null;
        }

        if (array_key_exists('expires_in_days', $attributes)) {
            $attributes['expires_at'] = now()->addDays(
                $this->clampExpiryDays($attributes['expires_in_days']),
            );
        }

        if (array_key_exists('currency', $attributes)) {
            $attributes['currency'] = strtoupper((string) $attributes['currency']);
        }

        if (array_key_exists('delivery_options', $attributes)) {
            $attributes['delivery_options'] = $this->deliveryOptions($attributes['delivery_options']);
        }

        if (array_key_exists('quantity', $attributes)) {
            $attributes['quantity'] = max(1, (int) $attributes['quantity']);
        }

        if (array_key_exists('title', $attributes)) {
            $attributes['title'] = trim((string) $attributes['title']);
        }

        unset($attributes['expires_in_days']);

        $listing->fill($attributes)->save();

        return $listing->refresh()->load(['seller', 'images']);
    }

    public function updateStatus(MarketplaceListing $listing, string $status): MarketplaceListing
    {
        if (! in_array($status, MarketplaceListing::SELLER_STATUSES, true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid listing status.'],
            ]);
        }

        $previousStatus = $listing->status;

        if ($status === MarketplaceListing::STATUS_ACTIVE) {
            if ($listing->expires_at === null || $listing->isExpired()) {
                $listing->forceFill([
                    'expires_at' => now()->addDays($this->defaultExpiryDays()),
                ]);
            }
            $listing->forceFill(['status' => $status, 'sold_at' => null])->save();

            if ($previousStatus === MarketplaceListing::STATUS_SOLD) {
                $this->reverseSaleReward($listing);
            }
        } elseif ($status === MarketplaceListing::STATUS_SOLD) {
            $listing->forceFill(['status' => $status, 'sold_at' => now()])->save();
            $this->declinePendingOffers($listing, exceptOfferId: null);
            $this->awardSaleReward($listing);
        } else {
            $listing->forceFill(['status' => $status])->save();
        }

        if ($listing->isPrivate()) {
            if (in_array($status, [
                MarketplaceListing::STATUS_SOLD,
                MarketplaceListing::STATUS_PAUSED,
                MarketplaceListing::STATUS_EXPIRED,
            ], true)) {
                $this->predictions->voidForListing($listing, 'listing_'.$status);
                $this->auctions->voidOpenForListing($listing, PointBidAuction::CLOSE_LISTING_STATUS);

                PointBidPrivateOffer::query()
                    ->where('marketplace_listing_id', $listing->id)
                    ->where('status', PointBidPrivateOffer::STATUS_PENDING)
                    ->update(['status' => PointBidPrivateOffer::STATUS_DECLINED]);
            }
        }

        return $listing->refresh()->load(['seller', 'images']);
    }

    /**
     * Points follow the buyer's accepted offer once the seller marks the
     * listing sold. Private (sealed-bid) listings settle through PointBid.
     */
    private function awardSaleReward(MarketplaceListing $listing): void
    {
        if ($listing->isPrivate()) {
            return;
        }

        $offer = MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', MarketplaceOffer::STATUS_ACCEPTED)
            ->latest('id')
            ->first();

        if ($offer === null || $offer->buyer === null) {
            return;
        }

        $this->loyalty->awardSpend(
            $offer->buyer,
            (int) $offer->amount,
            LoyaltyTransaction::SOURCE_MARKETPLACE_SALE,
            (int) $offer->id,
            'Marketplace: '.$listing->title,
        );
    }

    private function reverseSaleReward(MarketplaceListing $listing): void
    {
        $offer = MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', MarketplaceOffer::STATUS_ACCEPTED)
            ->latest('id')
            ->first();

        if ($offer === null || $offer->buyer === null) {
            return;
        }

        $this->loyalty->reverseSpend(
            $offer->buyer,
            LoyaltyTransaction::SOURCE_MARKETPLACE_SALE,
            (int) $offer->id,
            'Marketplace sale reversed: '.$listing->title,
        );
    }

    public function delete(MarketplaceListing $listing): void
    {
        if ($listing->isPrivate() && $this->hasPrivateHistory($listing)) {
            throw ValidationException::withMessages([
                'listing' => ['Private listings with offers, transactions or predictions must be paused, not deleted, to preserve the hidden-price audit trail.'],
            ]);
        }

        $listing->loadMissing('images');

        foreach ($listing->images as $image) {
            $this->images->delete($image->path);
        }

        $listing->delete();
    }

    public function favorite(User $user, MarketplaceListing $listing, bool $favorite): MarketplaceListing
    {
        if ($favorite) {
            $created = MarketplaceFavorite::query()->firstOrCreate([
                'marketplace_listing_id' => $listing->id,
                'user_id' => $user->id,
            ]);

            if ($created->wasRecentlyCreated) {
                MarketplaceListing::query()->whereKey($listing->id)->increment('favorites_count');
            }
        } else {
            $deleted = MarketplaceFavorite::query()
                ->where('marketplace_listing_id', $listing->id)
                ->where('user_id', $user->id)
                ->delete();

            if ($deleted > 0) {
                MarketplaceListing::query()
                    ->whereKey($listing->id)
                    ->where('favorites_count', '>', 0)
                    ->decrement('favorites_count');
            }
        }

        $listing->refresh();

        return $listing;
    }

    public function isFavorite(User $user, MarketplaceListing $listing): bool
    {
        return MarketplaceFavorite::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function makeOffer(User $buyer, MarketplaceListing $listing, array $attributes): MarketplaceOffer
    {
        if ($listing->isPrivate()) {
            throw ValidationException::withMessages([
                'listing' => ['Private-mode offers are sealed. Submit them through the PointBid sealed-offer endpoint.'],
            ]);
        }

        if ($listing->isOwnedBy($buyer)) {
            throw ValidationException::withMessages([
                'listing' => ['You cannot make an offer on your own listing.'],
            ]);
        }

        if (! $listing->isOpen()) {
            throw ValidationException::withMessages([
                'listing' => ['This listing is no longer accepting offers.'],
            ]);
        }

        $pending = MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('user_id', $buyer->id)
            ->where('status', MarketplaceOffer::STATUS_PENDING)
            ->exists();

        if ($pending) {
            throw ValidationException::withMessages([
                'offer' => ['You already have a pending offer on this listing.'],
            ]);
        }

        $offer = DB::transaction(function () use ($buyer, $listing, $attributes): MarketplaceOffer {
            $offer = MarketplaceOffer::query()->create([
                'marketplace_listing_id' => $listing->id,
                'user_id' => $buyer->id,
                'amount' => (int) $attributes['amount'],
                'currency' => strtoupper((string) ($attributes['currency'] ?? $listing->currency)),
                'message' => isset($attributes['message']) ? trim((string) $attributes['message']) : null,
                'status' => MarketplaceOffer::STATUS_PENDING,
            ]);

            MarketplaceListing::query()->whereKey($listing->id)->increment('offers_count');

            return $offer;
        });

        $this->notifications->notify(
            $listing->user_id,
            'marketplace.offer_received',
            'New offer on your listing',
            $buyer->displayName().' offered '.Money::format($offer->amount, $offer->currency).' for '.$listing->title.'.',
            [
                'marketplace_listing_id' => $listing->id,
                'marketplace_offer_id' => $offer->id,
            ],
        );

        return $offer->load(['listing', 'buyer']);
    }

    public function respondToOffer(User $actor, MarketplaceOffer $offer, string $status): MarketplaceOffer
    {
        if (! in_array($status, [MarketplaceOffer::STATUS_ACCEPTED, MarketplaceOffer::STATUS_DECLINED, MarketplaceOffer::STATUS_WITHDRAWN], true)) {
            throw ValidationException::withMessages([
                'status' => ['Choose a valid offer status.'],
            ]);
        }

        $offer->loadMissing('listing');
        $listing = $offer->listing;

        if ($listing->isPrivate()) {
            throw ValidationException::withMessages([
                'offer' => ['Sealed offers are handled through the PointBid dual-confirmation flow.'],
            ]);
        }

        if (! $offer->isPending()) {
            throw ValidationException::withMessages([
                'offer' => ['This offer has already been handled.'],
            ]);
        }

        if ($status === MarketplaceOffer::STATUS_WITHDRAWN) {
            if ($offer->user_id !== $actor->id) {
                abort(403);
            }
        } elseif ($listing->user_id !== $actor->id) {
            abort(403);
        }

        DB::transaction(function () use ($offer, $listing, $status): void {
            $offer->forceFill(['status' => $status])->save();

            if ($status === MarketplaceOffer::STATUS_ACCEPTED) {
                $listing->forceFill(['status' => MarketplaceListing::STATUS_RESERVED])->save();
                $this->declinePendingOffers($listing, exceptOfferId: $offer->id);
            }
        });

        if ($status === MarketplaceOffer::STATUS_ACCEPTED) {
            $this->notifications->notify(
                $offer->user_id,
                'marketplace.offer_accepted',
                'Your offer was accepted',
                'Your offer of '.Money::format($offer->amount, $offer->currency).' for '.$listing->title.' was accepted.',
                [
                    'marketplace_listing_id' => $listing->id,
                    'marketplace_offer_id' => $offer->id,
                ],
            );
        } elseif ($status === MarketplaceOffer::STATUS_DECLINED) {
            $this->notifications->notify(
                $offer->user_id,
                'marketplace.offer_declined',
                'Your offer was declined',
                'Your offer for '.$listing->title.' was declined.',
                [
                    'marketplace_listing_id' => $listing->id,
                    'marketplace_offer_id' => $offer->id,
                ],
            );
        } else {
            $this->notifications->notify(
                $listing->user_id,
                'marketplace.offer_withdrawn',
                'Offer withdrawn',
                'A buyer withdrew their offer on '.$listing->title.'.',
                [
                    'marketplace_listing_id' => $listing->id,
                    'marketplace_offer_id' => $offer->id,
                ],
            );
        }

        return $offer->refresh()->load(['listing', 'buyer']);
    }

    /**
     * @return list<MarketplaceListing>
     */
    public function similar(MarketplaceListing $listing, ?User $viewer, int $limit = 6): array
    {
        $query = MarketplaceListing::query()
            ->visible()
            ->whereKeyNot($listing->id)
            ->where('category', $listing->category)
            ->with(['seller', 'images'])
            ->orderByDesc('is_featured')
            ->latest('id')
            ->limit($limit);

        if ($viewer !== null) {
            $query->withExists([
                'favorites as is_saved' => fn ($query) => $query->where('user_id', $viewer->id),
            ]);
        }

        return $query->get()->all();
    }

    public function myOffer(User $viewer, MarketplaceListing $listing): ?MarketplaceOffer
    {
        return MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('user_id', $viewer->id)
            ->whereIn('status', [MarketplaceOffer::STATUS_PENDING, MarketplaceOffer::STATUS_ACCEPTED])
            ->latest('id')
            ->first();
    }

    public function touchViews(MarketplaceListing $listing, ?User $viewer): void
    {
        if ($viewer !== null && $listing->isOwnedBy($viewer)) {
            return;
        }

        MarketplaceListing::query()->whereKey($listing->id)->increment('views_count');
        $listing->views_count = (int) $listing->views_count + 1;
    }

    private function declinePendingOffers(MarketplaceListing $listing, ?int $exceptOfferId): void
    {
        $offers = MarketplaceOffer::query()
            ->where('marketplace_listing_id', $listing->id)
            ->where('status', MarketplaceOffer::STATUS_PENDING)
            ->when($exceptOfferId !== null, fn ($query) => $query->whereKeyNot($exceptOfferId))
            ->get();

        foreach ($offers as $pending) {
            $pending->forceFill(['status' => MarketplaceOffer::STATUS_DECLINED])->save();

            $this->notifications->notify(
                $pending->user_id,
                'marketplace.offer_declined',
                'Your offer was declined',
                'Another offer was accepted for '.$listing->title.'.',
                [
                    'marketplace_listing_id' => $listing->id,
                    'marketplace_offer_id' => $pending->id,
                ],
            );
        }
    }

    private function chargePrivateListingFee(User $seller, MarketplaceListing $listing): void
    {
        if (! $listing->isPrivate()) {
            return;
        }

        $fee = max(0, (int) config('atutu.pointbid.private_listing_fee', 0));

        if ($fee === 0) {
            return;
        }

        $this->wallet->debit(
            $seller,
            $fee,
            WalletTransaction::REASON_POINTBID_LISTING,
            $listing,
            'Private-mode listing fee',
            ['sale_mode' => MarketplaceListing::MODE_PRIVATE],
        );
    }

    private function assertSaleModeChangeAllowed(MarketplaceListing $listing, string $saleMode): void
    {
        if (! in_array($saleMode, MarketplaceListing::SALE_MODES, true)) {
            throw ValidationException::withMessages([
                'sale_mode' => ['Choose public or private listing mode.'],
            ]);
        }

        if ($saleMode === $listing->sale_mode) {
            return;
        }

        $hasActivity = $listing->status !== MarketplaceListing::STATUS_ACTIVE
            || (int) $listing->offers_count > 0
            || $this->hasPrivateHistory($listing);

        if ($hasActivity) {
            throw ValidationException::withMessages([
                'sale_mode' => ['The sale mode cannot change after offers, predictions or a transaction exist.'],
            ]);
        }
    }

    private function hasPrivateHistory(MarketplaceListing $listing): bool
    {
        return PointBidPrivateOffer::query()->where('marketplace_listing_id', $listing->id)->exists()
            || PointBidPrivateTransaction::query()->where('marketplace_listing_id', $listing->id)->exists()
            || PointBidPrediction::query()->where('marketplace_listing_id', $listing->id)->exists()
            || PointBidAuction::query()->where('marketplace_listing_id', $listing->id)->exists();
    }

    private function priceFor(string $priceType, mixed $price): ?int
    {
        if (in_array($priceType, [MarketplaceListing::PRICE_FREE, MarketplaceListing::PRICE_CONTACT], true)) {
            return null;
        }

        return $price === null || $price === '' ? null : max(0, (int) $price);
    }

    private function clampExpiryDays(mixed $days): int
    {
        $days = $days === null || $days === '' ? $this->defaultExpiryDays() : (int) $days;

        return min(max(1, $days), $this->maxExpiryDays());
    }

    /**
     * @return list<string>|null
     */
    private function deliveryOptions(mixed $options): ?array
    {
        if (! is_array($options)) {
            return null;
        }

        $filtered = array_values(array_unique(array_filter(
            $options,
            fn ($option) => is_string($option) && in_array($option, MarketplaceListing::DELIVERY_OPTIONS, true),
        )));

        return $filtered === [] ? null : $filtered;
    }

    private function cleanString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title);
        $base = $base === '' ? 'listing' : Str::limit($base, 180, '');

        $slug = $base;
        $suffix = 2;

        while (MarketplaceListing::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
