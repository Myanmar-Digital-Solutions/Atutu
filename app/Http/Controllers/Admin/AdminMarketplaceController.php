<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Marketplace\Models\MarketplaceOffer;
use App\Modules\Marketplace\Support\MarketplaceImageStorage;
use App\Modules\PointBid\Models\PointBidAuction;
use App\Modules\PointBid\Models\PointBidPrediction;
use App\Modules\PointBid\Models\PointBidPrivateTransaction;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMarketplaceController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = [
            'listings' => MarketplaceListing::query()->count(),
            'active' => MarketplaceListing::query()->visible()->count(),
            'sold' => MarketplaceListing::query()->where('status', MarketplaceListing::STATUS_SOLD)->count(),
            'paused' => MarketplaceListing::query()->where('status', MarketplaceListing::STATUS_PAUSED)->count(),
            'featured' => MarketplaceListing::query()->where('is_featured', true)->count(),
            'offers' => MarketplaceOffer::query()->count(),
            'pending_offers' => MarketplaceOffer::query()
                ->where('status', MarketplaceOffer::STATUS_PENDING)
                ->count(),
            'sellers' => MarketplaceListing::query()->distinct()->count('user_id'),
            'favorites' => (int) MarketplaceListing::query()->sum('favorites_count'),
            'views' => (int) MarketplaceListing::query()->sum('views_count'),
        ];

        $series = $this->dailySeries($request, 'marketplace_listings', 'created_at', 'COUNT(*)', 14);

        $recentListings = MarketplaceListing::query()
            ->with('seller')
            ->latest('id')
            ->limit(6)
            ->get();

        $recentOffers = MarketplaceOffer::query()
            ->with(['listing', 'buyer'])
            ->latest('id')
            ->limit(6)
            ->get();

        $categoryRows = MarketplaceListing::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $categoryItems = collect(MarketplaceListing::CATEGORIES)
            ->map(fn (string $category) => [
                'label' => ucfirst(str_replace('_', ' ', $category)),
                'value' => (int) ($categoryRows[$category] ?? 0),
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->sortByDesc('value')
            ->values();

        return view('admin.marketplace.index', compact(
            'stats',
            'series',
            'recentListings',
            'recentOffers',
            'categoryItems',
        ));
    }

    public function listings(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $type = (string) $request->query('type', 'all');
        $category = (string) $request->query('category', 'all');
        $priceType = (string) $request->query('price_type', 'all');

        if (! in_array($state, ['all', 'active', 'reserved', 'sold', 'paused', 'expired', 'featured'], true)) {
            $state = 'all';
        }

        if (! in_array($type, MarketplaceListing::LISTING_TYPES, true)) {
            $type = 'all';
        }

        if (! in_array($category, MarketplaceListing::CATEGORIES, true)) {
            $category = 'all';
        }

        if (! in_array($priceType, MarketplaceListing::PRICE_TYPES, true)) {
            $priceType = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'views' => 'views_count',
            'favorites' => 'favorites_count',
            'offers' => 'offers_count',
            'price' => 'price',
            'ending' => 'expires_at',
        ], 'newest');

        $listings = $this->filteredListings($request, $search, $state, $type, $category, $priceType)
            ->when($sort === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($sort === 'views', fn (Builder $query) => $query->orderByDesc('views_count'))
            ->when($sort === 'favorites', fn (Builder $query) => $query->orderByDesc('favorites_count'))
            ->when($sort === 'offers', fn (Builder $query) => $query->orderByDesc('offers_count'))
            ->when($sort === 'price', fn (Builder $query) => $query->orderByRaw('price IS NULL')->orderByDesc('price'))
            ->when($sort === 'ending', fn (Builder $query) => $query->orderByRaw('expires_at IS NULL')->orderBy('expires_at'))
            ->when($sort === 'newest', fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => MarketplaceListing::query()->count(),
            'active' => MarketplaceListing::query()->visible()->count(),
            'sold' => MarketplaceListing::query()->where('status', MarketplaceListing::STATUS_SOLD)->count(),
            'featured' => MarketplaceListing::query()->where('is_featured', true)->count(),
            'offers' => MarketplaceOffer::query()->count(),
        ];

        return view('admin.marketplace.listings', compact(
            'listings',
            'search',
            'state',
            'type',
            'category',
            'priceType',
            'sort',
            'stats',
        ));
    }

    public function show(MarketplaceListing $listing, MarketplaceImageStorage $images): View
    {
        $listing->load([
            'seller',
            'images',
            'offers' => fn ($query) => $query->with('buyer')->latest('id'),
        ]);

        $imageUrls = $listing->images
            ->map(fn ($image) => $images->url($image->path))
            ->filter()
            ->values();

        $auction = null;
        $privateDeal = null;
        $predictionCount = 0;

        if ($listing->isPrivate()) {
            $auction = PointBidAuction::query()
                ->where('marketplace_listing_id', $listing->id)
                ->with(['winner', 'currentBid.user', 'transaction'])
                ->latest('id')
                ->first();

            $privateDeal = PointBidPrivateTransaction::query()
                ->where('marketplace_listing_id', $listing->id)
                ->latest('id')
                ->first();

            $predictionCount = PointBidPrediction::query()
                ->where('marketplace_listing_id', $listing->id)
                ->count();
        }

        return view('admin.marketplace.show', compact(
            'listing',
            'imageUrls',
            'auction',
            'privateDeal',
            'predictionCount',
        ));
    }

    public function offers(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, MarketplaceOffer::STATUSES, true)) {
            $status = 'all';
        }

        $offers = MarketplaceOffer::query()
            ->with(['listing.seller', 'buyer'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('message', 'like', "%{$search}%")
                        ->orWhereHas('listing', fn (Builder $listing) => $listing
                            ->where('title', 'like', "%{$search}%"))
                        ->orWhereHas('buyer', fn (Builder $buyer) => $buyer->matchingSearch($search));
                });
            });

        $offers = $this->applyDateRange($offers, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $statusCounts = MarketplaceOffer::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = ['total' => (int) $statusCounts->sum()];

        foreach (MarketplaceOffer::STATUSES as $option) {
            $stats[$option] = (int) ($statusCounts[$option] ?? 0);
        }

        $stats['value'] = (int) MarketplaceOffer::query()
            ->where('status', MarketplaceOffer::STATUS_ACCEPTED)
            ->sum('amount');

        return view('admin.marketplace.offers', compact('offers', 'search', 'status', 'stats'));
    }

    public function sellers(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $sellers = MarketplaceListing::query()
            ->selectRaw(
                'user_id, COUNT(*) as listings_count,'
                .' SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as sold_count,'
                .' SUM(CASE WHEN is_featured = ? THEN 1 ELSE 0 END) as featured_count,'
                .' COALESCE(SUM(views_count), 0) as views_total,'
                .' COALESCE(SUM(favorites_count), 0) as favorites_total,'
                .' MAX(created_at) as last_posted_at',
                [MarketplaceListing::STATUS_SOLD, 1],
            )
            ->whereNotNull('user_id')
            ->when($search !== '', fn (Builder $query) => $query
                ->whereHas('seller', fn (Builder $seller) => $seller->matchingSearch($search)))
            ->with('seller')
            ->groupBy('user_id')
            ->orderByDesc('listings_count')
            ->orderByDesc('user_id')
            ->paginate(100)
            ->withQueryString();

        $offerTotals = MarketplaceOffer::query()
            ->join('marketplace_listings', 'marketplace_listings.id', '=', 'marketplace_offers.marketplace_listing_id')
            ->selectRaw('marketplace_listings.user_id, COUNT(*) as total')
            ->groupBy('marketplace_listings.user_id')
            ->pluck('total', 'user_id');

        $sellers->getCollection()->each(fn (MarketplaceListing $seller) => $seller->setAttribute(
            'offers_total',
            (int) ($offerTotals[$seller->user_id] ?? 0),
        ));

        $stats = [
            'sellers' => MarketplaceListing::query()->whereNotNull('user_id')->distinct()->count('user_id'),
            'listings' => MarketplaceListing::query()->count(),
            'active' => MarketplaceListing::query()->visible()->count(),
            'sold' => MarketplaceListing::query()->where('status', MarketplaceListing::STATUS_SOLD)->count(),
        ];

        return view('admin.marketplace.sellers', compact('sellers', 'search', 'stats'));
    }

    public function updateStatus(Request $request, MarketplaceListing $listing, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(MarketplaceListing::STATUSES)],
        ]);

        $listing->forceFill([
            'status' => $validated['status'],
            'sold_at' => $validated['status'] === MarketplaceListing::STATUS_SOLD
                ? ($listing->sold_at ?? now())
                : null,
        ])->save();

        $audit->log('admin.marketplace_listing_updated', $request->user(), $listing, [
            'status' => $listing->status,
        ]);

        return back()->with('status', 'Marketplace listing #'.$listing->id.' is now '.$listing->status.'.');
    }

    public function toggleFeatured(Request $request, MarketplaceListing $listing, AuditLogger $audit): RedirectResponse
    {
        $listing->forceFill(['is_featured' => ! $listing->is_featured])->save();

        $audit->log('admin.marketplace_listing_updated', $request->user(), $listing, [
            'is_featured' => $listing->is_featured,
        ]);

        return back()->with('status', 'Marketplace listing #'.$listing->id.' '.($listing->is_featured ? 'featured' : 'unfeatured').'.');
    }

    public function destroy(
        Request $request,
        MarketplaceListing $listing,
        MarketplaceImageStorage $images,
        AuditLogger $audit,
    ): RedirectResponse {
        $id = $listing->id;

        foreach ($listing->images as $image) {
            $images->delete($image->path);
        }

        $listing->delete();

        $audit->log('admin.marketplace_listing_deleted', $request->user(), null, ['marketplace_listing_id' => $id]);

        return redirect()
            ->route('admin.marketplace.listings')
            ->with('status', 'Marketplace listing #'.$id.' deleted.');
    }

    public function updateOfferStatus(Request $request, MarketplaceOffer $offer, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(MarketplaceOffer::STATUSES)],
        ]);

        $offer->forceFill(['status' => $validated['status']])->save();

        $audit->log('admin.marketplace_offer_updated', $request->user(), $offer, [
            'status' => $offer->status,
        ]);

        return back()->with('status', 'Offer #'.$offer->id.' is now '.$offer->status.'.');
    }

    public function exportListings(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $type = (string) $request->query('type', 'all');
        $category = (string) $request->query('category', 'all');
        $priceType = (string) $request->query('price_type', 'all');

        $rows = $this->filteredListings(
            $request,
            $search,
            in_array($state, ['all', 'active', 'reserved', 'sold', 'paused', 'expired', 'featured'], true) ? $state : 'all',
            in_array($type, MarketplaceListing::LISTING_TYPES, true) ? $type : 'all',
            in_array($category, MarketplaceListing::CATEGORIES, true) ? $category : 'all',
            in_array($priceType, MarketplaceListing::PRICE_TYPES, true) ? $priceType : 'all',
        )
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (MarketplaceListing $listing) => [
                $listing->id,
                $listing->title,
                $listing->slug,
                $listing->listing_type,
                $listing->category,
                $listing->condition,
                $listing->seller?->displayName(),
                $listing->seller?->phone,
                $listing->price_type,
                $listing->price,
                $listing->currency,
                $listing->location,
                $listing->status,
                $listing->is_featured ? 'featured' : '',
                (int) $listing->views_count,
                (int) $listing->favorites_count,
                (int) $listing->offers_count,
                optional($listing->expires_at)->toDateTimeString(),
                optional($listing->sold_at)->toDateTimeString(),
                optional($listing->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.marketplace_listings_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
            'type' => $type,
            'category' => $category,
            'price_type' => $priceType,
        ]);

        return $this->csvDownload(
            'atutu-marketplace-listings-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Title', 'Slug', 'Type', 'Category', 'Condition', 'Seller', 'Phone', 'Price type', 'Price', 'Currency', 'Location', 'Status', 'Featured', 'Views', 'Favorites', 'Offers', 'Expires', 'Sold', 'Created'],
            $rows,
        );
    }

    public function exportOffers(Request $request, AuditLogger $audit): StreamedResponse
    {
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, MarketplaceOffer::STATUSES, true)) {
            $status = 'all';
        }

        $search = trim((string) $request->query('q'));

        $rows = $this->applyDateRange(
            MarketplaceOffer::query()
                ->with(['listing', 'buyer'])
                ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('message', 'like', "%{$search}%")
                            ->orWhereHas('listing', fn (Builder $listing) => $listing
                                ->where('title', 'like', "%{$search}%"))
                            ->orWhereHas('buyer', fn (Builder $buyer) => $buyer->matchingSearch($search));
                    });
                }),
            $request,
            'created_at',
        )
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (MarketplaceOffer $offer) => [
                $offer->id,
                $offer->listing?->title,
                $offer->buyer?->displayName(),
                $offer->buyer?->phone,
                $offer->amount,
                $offer->currency,
                $offer->status,
                $offer->message,
                optional($offer->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.marketplace_offers_exported', $request->user(), null, [
            'search' => $search,
            'status' => $status,
        ]);

        return $this->csvDownload(
            'atutu-marketplace-offers-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Listing', 'Buyer', 'Phone', 'Amount', 'Currency', 'Status', 'Message', 'Created'],
            $rows,
        );
    }

    private function filteredListings(
        Request $request,
        string $search,
        string $state,
        string $type,
        string $category,
        string $priceType,
    ): Builder {
        $query = MarketplaceListing::query()
            ->with('seller')
            ->when($state === 'active', fn (Builder $query) => $query
                ->where('status', MarketplaceListing::STATUS_ACTIVE)
                ->where(fn (Builder $query) => $query
                    ->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now())))
            ->when($state === 'reserved', fn (Builder $query) => $query->where('status', MarketplaceListing::STATUS_RESERVED))
            ->when($state === 'sold', fn (Builder $query) => $query->where('status', MarketplaceListing::STATUS_SOLD))
            ->when($state === 'paused', fn (Builder $query) => $query->where('status', MarketplaceListing::STATUS_PAUSED))
            ->when($state === 'expired', fn (Builder $query) => $query
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', now()))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%")
                        ->orWhere('location', 'like', "%{$search}%")
                        ->orWhere('brand', 'like', "%{$search}%")
                        ->orWhereHas('seller', fn (Builder $seller) => $seller->matchingSearch($search));
                });
            })
            ->when($type !== 'all', fn (Builder $query) => $query->where('listing_type', $type))
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($priceType !== 'all', fn (Builder $query) => $query->where('price_type', $priceType));

        return $this->applyDateRange($query, $request, 'created_at');
    }
}
