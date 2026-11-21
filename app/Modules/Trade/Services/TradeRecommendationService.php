<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeFavorite;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Derives a lightweight interest profile from the viewer's saved products and
 * their organizations' open RFQs, then fills four discovery rails. No client
 * supplied identifiers are trusted; all exclusions come from the viewer scope.
 */
class TradeRecommendationService
{
    public function __construct(private readonly TradeAccessService $access) {}

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $limit = max(1, min((int) config('atutu.trades.recommendations.limit', 8), 30));
        $window = max(1, (int) config('atutu.trades.recommendations.category_window', 5));

        $organizations = $this->access->organizations($user);
        $organizationIds = $organizations->pluck('id')->map(fn ($id) => (int) $id)->all();
        $categories = $this->preferredCategories($user, $organizations, $window);

        return [
            'products' => $this->products($organizationIds, $categories, $limit),
            'suppliers' => $this->suppliers($organizationIds, $categories, $limit),
            'rfqs' => $this->rfqs($organizationIds, $categories, $limit),
            'tenders' => $this->tenders($categories, $limit),
            'meta' => [
                'preferred_categories' => $categories,
                'limit' => $limit,
            ],
        ];
    }

    /**
     * @param  Collection<int, TradeOrganization>  $organizations
     * @return list<string>
     */
    private function preferredCategories(User $user, Collection $organizations, int $window): array
    {
        $favoriteCategories = TradeFavorite::query()
            ->with('favoritable')
            ->where('user_id', $user->id)
            ->where('favoritable_type', (new TradeProduct)->getMorphClass())
            ->latest('id')
            ->limit((int) config('atutu.trades.favorites.limit', 200))
            ->get()
            ->map(fn (TradeFavorite $favorite) => $favorite->favoritable instanceof TradeProduct
                ? (string) $favorite->favoritable->category
                : null)
            ->filter();

        $rfqCategories = collect();

        if ($organizations->isNotEmpty()) {
            $rfqCategories = TradeRfq::query()
                ->whereIn('buyer_org_id', $organizations->pluck('id')->all())
                ->latest('id')
                ->limit($window * 4)
                ->pluck('category');
        }

        return $favoriteCategories
            ->merge($rfqCategories)
            ->map(fn ($category) => trim((string) $category))
            ->filter(fn (string $category) => $category !== '' && $category !== 'other')
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take($window)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $organizationIds
     * @param  list<string>  $categories
     * @return \Illuminate\Database\Eloquent\Collection<int, TradeProduct>
     */
    private function products(array $organizationIds, array $categories, int $limit)
    {
        return TradeProduct::query()
            ->active()
            ->when($organizationIds !== [], fn (Builder $query) => $query->whereNotIn('organization_id', $organizationIds))
            ->when($categories !== [], fn (Builder $query) => $query->whereIn('category', $categories))
            ->with(['organization', 'categoryRef', 'tiers'])
            ->orderByDesc('is_featured')
            ->orderByDesc('views_count')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<int>  $organizationIds
     * @param  list<string>  $categories
     * @return \Illuminate\Database\Eloquent\Collection<int, TradeOrganization>
     */
    private function suppliers(array $organizationIds, array $categories, int $limit)
    {
        return TradeOrganization::query()
            ->active()
            ->verified()
            ->when($organizationIds !== [], fn (Builder $query) => $query->whereNotIn('id', $organizationIds))
            ->when($categories !== [], fn (Builder $query) => $query->whereHas('products', fn (Builder $inner) => $inner
                ->where('status', TradeProduct::STATUS_ACTIVE)
                ->whereIn('category', $categories)))
            ->with('supplierProfile')
            ->withCount(['products' => fn (Builder $query) => $query->where('status', TradeProduct::STATUS_ACTIVE)])
            ->orderByDesc('tier')
            ->orderByDesc('rating_avg')
            ->orderByDesc('orders_count')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<int>  $organizationIds
     * @param  list<string>  $categories
     * @return \Illuminate\Database\Eloquent\Collection<int, TradeRfq>
     */
    private function rfqs(array $organizationIds, array $categories, int $limit)
    {
        return TradeRfq::query()
            ->visible()
            ->when($organizationIds !== [], fn (Builder $query) => $query->whereNotIn('buyer_org_id', $organizationIds))
            ->when($categories !== [], fn (Builder $query) => $query->whereIn('category', $categories))
            ->with(['buyerOrg', 'categoryRef', 'items'])
            ->withCount('quotes')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  list<string>  $categories
     * @return \Illuminate\Database\Eloquent\Collection<int, TradeTender>
     */
    private function tenders(array $categories, int $limit)
    {
        return TradeTender::query()
            ->whereIn('status', [
                TradeTender::STATUS_PUBLISHED,
                TradeTender::STATUS_CLOSED,
                TradeTender::STATUS_EVALUATING,
            ])
            ->when($categories !== [], fn (Builder $query) => $query->whereIn('category', $categories))
            ->with(['agency', 'lots'])
            ->withCount('bids')
            ->orderBy('submission_deadline_at')
            ->latest('published_at')
            ->limit($limit)
            ->get();
    }
}
