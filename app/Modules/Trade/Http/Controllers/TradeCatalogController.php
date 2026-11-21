<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Http\Resources\TradeCategoryResource;
use App\Modules\Trade\Http\Resources\TradeProductResource;
use App\Modules\Trade\Http\Resources\TradeSupplierResource;
use App\Modules\Trade\Models\TradeCategory;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Models\TradeSupplierProfile;
use App\Modules\Trade\Services\CatalogService;
use App\Modules\Trade\Support\TradeMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeCatalogController extends Controller
{
    public function __construct(private readonly CatalogService $catalog) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'channel' => ['nullable', Rule::in(TradeProduct::CHANNELS)],
            'category' => ['nullable', 'string', 'max:40'],
            'organization_id' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'sort' => ['nullable', Rule::in(['newest', 'price_low', 'price_high'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $products = $this->catalog->browse($validated);

        return $this->paginated($request, $products);
    }

    public function show(Request $request, TradeProduct $product): JsonResponse
    {
        $isOwner = $request->user() !== null
            && $product->organization_id !== null
            && $product->organization()->whereHas('members', function ($query) use ($request): void {
                $query->where('user_id', $request->user()->id)->where('status', 'active');
            })->exists();

        abort_if(! $product->isPublished() && ! $isOwner, 404);

        if (! $isOwner) {
            TradeProduct::query()->whereKey($product->id)->increment('views_count');
            $product->views_count = (int) $product->views_count + 1;
        }

        $product->load(['organization.supplierProfile', 'categoryRef', 'tiers'])->loadCount('tiers');

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    public function compare(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required'],
        ]);

        $ids = is_array($validated['ids'])
            ? $validated['ids']
            : explode(',', (string) $validated['ids']);

        $ids = array_values(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0));

        return response()->json([
            'data' => $this->catalog->compare($ids)
                ->map(fn (TradeProduct $product) => (new TradeProductResource($product))->resolve($request))
                ->all(),
        ]);
    }

    public function suppliers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'business_type' => ['nullable', Rule::in(TradeSupplierProfile::TYPES)],
            'verified' => ['nullable', 'boolean'],
            'certification' => ['nullable', 'string', 'max:120'],
            'incoterm' => ['nullable', Rule::in(TradeSupplierProfile::INCOTERMS)],
            'min_rating' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'has_products' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['relevance', 'rating', 'orders', 'newest', 'products'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $limit = (int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30));

        $query = TradeOrganization::query()
            ->active()
            ->with('supplierProfile')
            ->withCount(['products' => fn ($builder) => $builder->where('status', TradeProduct::STATUS_ACTIVE)])
            ->when($validated['verified'] ?? true, fn ($builder) => $builder->verified())
            ->when(! empty($validated['country_code']), fn ($builder) => $builder->where('country_code', strtoupper($validated['country_code'])))
            ->when(! empty($validated['business_type']), fn ($builder) => $builder->whereHas(
                'supplierProfile',
                fn ($inner) => $inner->where('business_type', $validated['business_type']),
            ))
            ->when(! empty($validated['certification']), function ($builder) use ($validated): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $validated['certification'])).'%';
                $builder->whereHas('supplierProfile', fn ($inner) => $inner->where('certifications', 'like', $term));
            })
            ->when(! empty($validated['incoterm']), fn ($builder) => $builder->whereHas(
                'supplierProfile',
                fn ($inner) => $inner->where('incoterms', 'like', '%"'.$validated['incoterm'].'"%'),
            ))
            ->when(isset($validated['min_rating']), fn ($builder) => $builder->where('rating_avg', '>=', (float) $validated['min_rating']))
            ->when($validated['has_products'] ?? false, fn ($builder) => $builder->whereHas(
                'products',
                fn ($inner) => $inner->where('status', TradeProduct::STATUS_ACTIVE),
            ))
            ->when(! empty($validated['q']), function ($builder) use ($validated): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $validated['q'])).'%';
                $builder->where(fn ($inner) => $inner
                    ->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhere('city', 'like', $term));
            });

        match ($validated['sort'] ?? 'relevance') {
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('rating_count'),
            'orders' => $query->orderByDesc('orders_count'),
            'newest' => $query->orderByDesc('created_at'),
            'products' => $query->orderByDesc('products_count'),
            default => $query->orderByDesc('tier')->orderByDesc('rating_avg')->orderByDesc('orders_count'),
        };

        $suppliers = $query->orderByDesc('id')->paginate($limit);

        return $this->paginated($request, $suppliers, TradeSupplierResource::class);
    }

    public function supplierShow(Request $request, TradeOrganization $organization): JsonResponse
    {
        abort_if($organization->status !== TradeOrganization::STATUS_ACTIVE, 404);

        $organization->load('supplierProfile')->loadCount(['products' => fn ($query) => $query->where('status', TradeProduct::STATUS_ACTIVE)]);

        $products = TradeProduct::query()
            ->active()
            ->where('organization_id', $organization->id)
            ->with(['tiers', 'categoryRef'])
            ->orderByDesc('is_featured')
            ->orderByDesc('created_at')
            ->limit(12)
            ->get();

        return response()->json([
            'data' => [
                'supplier' => (new TradeSupplierResource($organization))->resolve($request),
                'products' => TradeProductResource::collection($products)->resolve($request),
            ],
        ]);
    }

    public function meta(Request $request): JsonResponse
    {
        $categories = TradeCategory::query()
            ->active()
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('position')
            ->get();

        return response()->json([
            'data' => [
                'currency' => TradeMoney::currency(),
                'currency_exponent' => TradeMoney::exponent(),
                'channels' => TradeProduct::CHANNELS,
                'categories' => TradeCategoryResource::collection($categories)->resolve($request),
                'supplier_types' => TradeSupplierProfile::TYPES,
                'supplier_incoterms' => TradeSupplierProfile::INCOTERMS,
                'supplier_sorts' => ['relevance', 'rating', 'orders', 'newest', 'products'],
                'lead_types' => [
                    'buy', 'sell', 'import', 'export', 'partnership', 'distribution', 'manufacturing', 'service',
                ],
                'rfq_statuses' => [
                    'draft', 'open', 'quoting', 'under_review', 'negotiating', 'awarded', 'rejected', 'closed', 'expired', 'cancelled',
                ],
                'quote_statuses' => [
                    'draft', 'sent', 'revised', 'accepted', 'rejected', 'withdrawn', 'expired',
                ],
                'negotiation_statuses' => ['open', 'counter_offered', 'accepted', 'declined', 'closed'],
                'limits' => [
                    'rfq_max_items' => (int) config('atutu.trades.rfq.max_items', 20),
                    'rfq_max_invites' => (int) config('atutu.trades.rfq.max_invites', 20),
                    'max_tiers' => (int) config('atutu.trades.catalog.max_tiers', 10),
                    'favorites_limit' => (int) config('atutu.trades.favorites.limit', 200),
                ],
            ],
        ]);
    }

    private function paginated(Request $request, $paginator, string $resource = TradeProductResource::class): JsonResponse
    {
        return response()->json([
            'data' => $resource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
