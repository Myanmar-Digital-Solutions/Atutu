<?php

namespace App\Modules\Trade\Services;

use App\Modules\Trade\Models\TradeCategory;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeRfq;
use App\Modules\Trade\Models\TradeTender;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Discovery entry point. The database driver ranks by title match, then
 * featured/verified signals and recency; the response shape is stable if a
 * dedicated search index is plugged in later.
 */
class TradeSearchService
{
    public const TYPES = ['products', 'suppliers', 'rfqs', 'tenders'];

    public function __construct(private readonly CatalogService $catalog) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function search(User $user, array $filters): array
    {
        $term = trim((string) ($filters['q'] ?? ''));
        $limit = max(1, min((int) ($filters['limit'] ?? config('atutu.trades.search.limit', 20)), 50));
        $types = $this->types($filters['types'] ?? null);

        return [
            'products' => in_array('products', $types, true)
                ? $this->catalog->browse(['q' => $term, 'limit' => $limit])->getCollection()
                : collect(),
            'suppliers' => in_array('suppliers', $types, true)
                ? $this->suppliers($term, $limit)
                : collect(),
            'rfqs' => in_array('rfqs', $types, true)
                ? $this->rfqs($term, $limit)
                : collect(),
            'tenders' => in_array('tenders', $types, true)
                ? $this->tenders($term, $limit)
                : collect(),
            'meta' => [
                'term' => $term,
                'limit' => $limit,
                'types' => $types,
            ],
        ];
    }

    /**
     * @return list<array{type: string, id: int, label: string}>
     */
    public function suggestions(string $term, ?int $limit = null): array
    {
        $term = trim($term);
        $limit = max(1, min($limit ?? (int) config('atutu.trades.search.suggestions', 8), 20));

        if ($term === '') {
            return [];
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
        $prefix = mb_strtolower($term).'%';
        $suggestions = [];

        $this->push($suggestions, 'product', TradeProduct::query()
            ->active()
            ->where('title', 'like', $like)
            ->orderByRaw('CASE WHEN LOWER(title) LIKE ? THEN 0 ELSE 1 END', [$prefix])
            ->orderByDesc('views_count')
            ->limit($limit)
            ->get(['id', 'title'])
            ->map(fn (TradeProduct $product) => [$product->id, $product->title])
            ->all());

        $this->push($suggestions, 'category', TradeCategory::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->where('name_en', 'like', $like)
                ->orWhere('name_my', 'like', $like)
                ->orWhere('slug', 'like', $like))
            ->orderBy('position')
            ->limit($limit)
            ->get(['id', 'name_en'])
            ->map(fn (TradeCategory $category) => [$category->id, $category->name_en])
            ->all());

        $this->push($suggestions, 'supplier', TradeOrganization::query()
            ->active()
            ->verified()
            ->where(fn (Builder $query) => $query
                ->where('name', 'like', $like)
                ->orWhere('legal_name', 'like', $like))
            ->orderByRaw('CASE WHEN LOWER(name) LIKE ? THEN 0 ELSE 1 END', [$prefix])
            ->orderByDesc('rating_avg')
            ->limit($limit)
            ->get(['id', 'name'])
            ->map(fn (TradeOrganization $organization) => [$organization->id, $organization->name])
            ->all());

        $this->push($suggestions, 'tender', TradeTender::query()
            ->whereIn('status', [
                TradeTender::STATUS_PUBLISHED,
                TradeTender::STATUS_CLOSED,
                TradeTender::STATUS_EVALUATING,
            ])
            ->where(fn (Builder $query) => $query
                ->where('title', 'like', $like)
                ->orWhere('number', 'like', $like))
            ->latest('id')
            ->limit($limit)
            ->get(['id', 'title'])
            ->map(fn (TradeTender $tender) => [$tender->id, $tender->title])
            ->all());

        $seen = [];

        return array_values(array_filter($suggestions, function (array $suggestion) use (&$seen): bool {
            $key = mb_strtolower($suggestion['label']);

            if (isset($seen[$key])) {
                return false;
            }

            $seen[$key] = true;

            return true;
        }));
    }

    /**
     * @param  list<array{0: int, 1: string}>  $rows
     * @param  list<array{type: string, id: int, label: string}>  $suggestions
     */
    private function push(array &$suggestions, string $type, array $rows): void
    {
        $limit = (int) config('atutu.trades.search.suggestions', 8);

        foreach ($rows as [$id, $label]) {
            if (count($suggestions) >= $limit * 2) {
                return;
            }

            $suggestions[] = ['type' => $type, 'id' => (int) $id, 'label' => (string) $label];
        }
    }

    /**
     * @return Collection<int, TradeOrganization>
     */
    private function suppliers(string $term, int $limit)
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
        $prefix = mb_strtolower($term).'%';

        return TradeOrganization::query()
            ->active()
            ->verified()
            ->with('supplierProfile')
            ->withCount(['products' => fn (Builder $query) => $query->where('status', TradeProduct::STATUS_ACTIVE)])
            ->where(fn (Builder $query) => $query
                ->where('name', 'like', $like)
                ->orWhere('legal_name', 'like', $like)
                ->orWhere('description', 'like', $like))
            ->orderByRaw('CASE WHEN LOWER(name) LIKE ? THEN 0 ELSE 1 END', [$prefix])
            ->orderByDesc('tier')
            ->orderByDesc('rating_avg')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, TradeRfq>
     */
    private function rfqs(string $term, int $limit)
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

        return TradeRfq::query()
            ->visible()
            ->with(['buyerOrg', 'categoryRef', 'items'])
            ->withCount('quotes')
            ->where(fn (Builder $query) => $query
                ->where('title', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('category', 'like', $like))
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @return Collection<int, TradeTender>
     */
    private function tenders(string $term, int $limit)
    {
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';

        return TradeTender::query()
            ->whereIn('status', [
                TradeTender::STATUS_PUBLISHED,
                TradeTender::STATUS_CLOSED,
                TradeTender::STATUS_EVALUATING,
                TradeTender::STATUS_AWARDED,
                TradeTender::STATUS_FAILED,
            ])
            ->with(['agency', 'lots'])
            ->withCount('bids')
            ->where(fn (Builder $query) => $query
                ->where('title', 'like', $like)
                ->orWhere('number', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('category', 'like', $like))
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * @return list<string>
     */
    private function types(mixed $types): array
    {
        if (is_array($types)) {
            $requested = $types;
        } elseif (is_string($types) && trim($types) !== '') {
            $requested = explode(',', $types);
        } else {
            return self::TYPES;
        }

        $requested = array_map(fn ($type) => trim((string) $type), $requested);

        return array_values(array_intersect(self::TYPES, $requested));
    }
}
