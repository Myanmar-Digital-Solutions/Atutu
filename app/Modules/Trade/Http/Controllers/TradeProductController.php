<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Trade\Http\Resources\TradeProductResource;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeOrganizationMember;
use App\Modules\Trade\Models\TradeProduct;
use App\Modules\Trade\Services\CatalogService;
use App\Modules\Trade\Services\TradeAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TradeProductController extends Controller
{
    public function __construct(
        private readonly TradeAccessService $access,
        private readonly CatalogService $catalog,
    ) {}

    public function index(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->access->member($request->user(), $organization);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(TradeProduct::STATUSES)],
            'channel' => ['nullable', Rule::in(TradeProduct::CHANNELS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $products = TradeProduct::query()
            ->where('organization_id', $organization->id)
            ->with(['tiers', 'categoryRef'])
            ->when(isset($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(isset($validated['channel']), fn ($query) => $query->whereIn('channel', [$validated['channel'], TradeProduct::CHANNEL_BOTH]))
            ->latest('id')
            ->paginate((int) ($validated['limit'] ?? config('atutu.trades.list_limit', 30)));

        return response()->json([
            'data' => TradeProductResource::collection($products->items())->resolve($request),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function store(Request $request, TradeOrganization $organization): JsonResponse
    {
        $this->requireSeller($request, $organization);

        $validated = $request->validate($this->rules());

        $this->assertShopProductLink($request, $organization, $validated);

        $product = $this->catalog->create($request->user(), $organization, $validated);
        $product->load(['tiers', 'categoryRef']);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ], 201);
    }

    public function show(Request $request, TradeProduct $product): JsonResponse
    {
        $organization = TradeOrganization::query()->findOrFail($product->organization_id);
        $this->access->member($request->user(), $organization);

        $product->load(['tiers', 'categoryRef', 'organization.supplierProfile']);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    public function update(Request $request, TradeProduct $product): JsonResponse
    {
        $organization = TradeOrganization::query()->findOrFail($product->organization_id);
        $this->requireSeller($request, $organization);

        $validated = $request->validate($this->rules(true));

        $this->assertShopProductLink($request, $organization, $validated);

        $product = $this->catalog->update($request->user(), $organization, $product, $validated);
        $product->load(['tiers', 'categoryRef']);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    public function publish(Request $request, TradeProduct $product): JsonResponse
    {
        $organization = TradeOrganization::query()->findOrFail($product->organization_id);
        $this->requireSeller($request, $organization);

        $product = $this->catalog->publish($request->user(), $organization, $product);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    public function pause(Request $request, TradeProduct $product): JsonResponse
    {
        $organization = TradeOrganization::query()->findOrFail($product->organization_id);
        $this->requireSeller($request, $organization);

        $product = $this->catalog->pause($request->user(), $organization, $product);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    public function archive(Request $request, TradeProduct $product): JsonResponse
    {
        $organization = TradeOrganization::query()->findOrFail($product->organization_id);
        $this->requireSeller($request, $organization);

        $product = $this->catalog->archive($request->user(), $organization, $product);

        return response()->json([
            'data' => (new TradeProductResource($product))->resolve($request),
        ]);
    }

    private function requireSeller(Request $request, TradeOrganization $organization): void
    {
        $this->access->requireRole($request->user(), $organization, [
            TradeOrganizationMember::ROLE_OWNER,
            TradeOrganizationMember::ROLE_ADMIN,
            TradeOrganizationMember::ROLE_SALES,
        ]);
    }

    /**
     * A linked Shop product must belong to the organization's vendor, or to a
     * vendor owned by the acting user. Never trust a bare product id.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertShopProductLink(Request $request, TradeOrganization $organization, array $attributes): void
    {
        if (empty($attributes['shop_product_id'])) {
            return;
        }

        $shopProduct = Product::query()->find($attributes['shop_product_id']);

        if ($shopProduct === null) {
            abort(404, 'Linked shop product not found.');
        }

        $ownedByOrganization = $organization->vendor_id !== null
            && (int) $shopProduct->vendor_id === (int) $organization->vendor_id;

        $ownedByUser = Vendor::query()
            ->whereKey($shopProduct->vendor_id)
            ->where('user_id', $request->user()->id)
            ->exists();

        abort_if(! $ownedByOrganization && ! $ownedByUser, 403, 'You cannot link that shop product.');
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';

        return [
            'shop_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'item_id' => ['nullable', 'integer', 'exists:market_price_items,id'],
            'trade_category_id' => ['nullable', 'integer', 'exists:trade_categories,id'],
            'title' => [$required, 'string', 'max:180'],
            'category' => ['nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:20000'],
            'unit' => ['nullable', 'string', 'max:30'],
            'moq' => ['nullable', 'integer', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'incoterms' => ['nullable', 'array'],
            'incoterms.*' => ['string', 'max:8'],
            'hs_code' => ['nullable', 'string', 'max:20'],
            'origin_country' => ['nullable', 'string', 'size:2'],
            'port_of_loading' => ['nullable', 'string', 'max:120'],
            'packaging' => ['nullable', 'string', 'max:255'],
            'attributes' => ['nullable', 'array'],
            'images' => ['nullable', 'array', 'max:10'],
            'images.*' => ['string', 'max:500'],
            'certifications' => ['nullable', 'array'],
            'certifications.*' => ['string', 'max:120'],
            'sample_available' => ['nullable', 'boolean'],
            'sample_price' => ['nullable', 'integer', 'min:0'],
            'channel' => ['nullable', Rule::in(TradeProduct::CHANNELS)],
            'tiers' => [$updating ? 'sometimes' : 'required', 'array', 'min:1', 'max:'.max(1, (int) config('atutu.trades.catalog.max_tiers', 10))],
            'tiers.*.min_qty' => ['required', 'integer', 'min:1'],
            'tiers.*.max_qty' => ['nullable', 'integer', 'min:1'],
            'tiers.*.unit_price' => ['required', 'integer', 'min:1'],
        ];
    }
}
