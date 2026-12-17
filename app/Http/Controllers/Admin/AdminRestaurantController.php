<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MiniApps\Models\Business;
use App\Modules\MiniApps\Models\BusinessReview;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Phone;
use App\Modules\Shop\Models\Coupon;
use App\Modules\Shop\Models\Order;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductOption;
use App\Modules\Shop\Models\ProductOptionGroup;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Models\VendorShipment;
use App\Modules\Shop\Services\ProductOptionAdminService;
use App\Modules\Shop\Services\RestaurantService;
use App\Modules\Users\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminRestaurantController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, RestaurantService $restaurants): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');

        $query = $restaurants->query();

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('slug', 'like', $like));
        }

        match ($state) {
            'accepting' => $query->where('accepts_orders', true),
            'paused' => $query->where('accepts_orders', false),
            'suspended' => $query->where('status', Vendor::STATUS_SUSPENDED),
            default => null,
        };

        $rows = $query->orderByDesc('id')->paginate(100)->withQueryString();

        $stats = [
            'restaurants' => $restaurants->query()->count(),
            'accepting' => $restaurants->query()->where('accepts_orders', true)->count(),
            'paused' => $restaurants->query()->where('accepts_orders', false)->count(),
            'open_kitchen_orders' => VendorShipment::query()
                ->whereIn('status', [
                    VendorShipment::STATUS_PENDING,
                    VendorShipment::STATUS_ACCEPTED,
                    VendorShipment::STATUS_PREPARING,
                    VendorShipment::STATUS_READY,
                ])
                ->count(),
            'orders_today' => Order::query()
                ->whereDate('created_at', now()->toDateString())
                ->whereHas('items.vendor', fn ($query) => $query->restaurant())
                ->count(),
        ];

        $currency = (string) config('atutu.shop.currency', 'MMK');

        return view('admin.restaurants.index', compact('rows', 'stats', 'search', 'state', 'currency'));
    }

    public function show(Vendor $vendor): View
    {
        abort_unless($vendor->isRestaurant(), 404);

        $vendor->load([
            'businesses' => fn ($query) => $query->where('category', Business::CATEGORY_RESTAURANT),
            'menuCategories' => fn ($query) => $query->withCount('products'),
        ]);

        $products = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with('category')
            ->withCount('optionGroups')
            ->orderBy('name')
            ->get();

        $shipments = VendorShipment::query()
            ->with(['order.items' => fn ($query) => $query->where('vendor_id', $vendor->id), 'order.user'])
            ->where('vendor_id', $vendor->id)
            ->latest('id')
            ->limit(20)
            ->get();

        $coupons = Coupon::query()
            ->where(fn ($query) => $query
                ->where('applies_to', Coupon::APPLIES_ALL)
                ->orWhere('vendor_id', $vendor->id))
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $businessIds = $vendor->businesses->pluck('id')->all();

        $reviews = $businessIds === []
            ? collect()
            : BusinessReview::query()
                ->with(['user:id,name,phone', 'business:id,name'])
                ->whereIn('business_id', $businessIds)
                ->latest('id')
                ->limit(20)
                ->get();

        $currency = (string) config('atutu.shop.currency', 'MMK');

        return view('admin.restaurants.show', compact(
            'vendor',
            'products',
            'shipments',
            'coupons',
            'reviews',
            'currency',
        ));
    }

    public function create(): View
    {
        return view('admin.restaurants.create', [
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'owner_phone' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'cuisines' => ['nullable', 'string', 'max:255'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'delivery_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        $phone = Phone::normalize($validated['owner_phone']);
        $owner = User::query()->byPhone($phone)->first();

        if ($owner === null) {
            throw ValidationException::withMessages([
                'owner_phone' => 'No Atutu account uses this phone number.',
            ]);
        }

        if ($owner->vendor()->exists()) {
            throw ValidationException::withMessages([
                'owner_phone' => 'This account already owns a seller storefront.',
            ]);
        }

        $vendor = Vendor::query()->create([
            'user_id' => $owner->id,
            'name' => $validated['name'],
            'slug' => $this->uniqueSlug($validated['name']),
            'description' => $validated['description'] ?? null,
            'phone' => $validated['phone'] ?? $phone,
            'city' => $validated['city'] ?? null,
            'address' => $validated['address'] ?? null,
            'status' => Vendor::STATUS_ACTIVE,
            'vendor_type' => Vendor::TYPE_RESTAURANT,
            'accepts_orders' => true,
            'preparation_minutes' => $validated['preparation_minutes'] ?? 20,
            'delivery_minutes' => $validated['delivery_minutes'] ?? null,
            'shipping_fee' => $validated['shipping_fee'] ?? 0,
            'free_shipping_threshold' => $validated['free_shipping_threshold'] ?? null,
            'pickup_enabled' => true,
            'delivery_enabled' => true,
            'cuisines' => $this->cuisineList($validated['cuisines'] ?? null),
        ]);

        $audit->log('admin.restaurant_created', $request->user(), $vendor, [
            'name' => $vendor->name,
            'owner_id' => $owner->id,
        ]);

        return redirect()->route('admin.restaurants.show', $vendor)
            ->with('status', 'Restaurant created. Add menu items from the partner portal or the seller API.');
    }

    public function edit(Vendor $vendor): View
    {
        abort_unless($vendor->isRestaurant(), 404);

        return view('admin.restaurants.edit', [
            'vendor' => $vendor,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function update(Vendor $vendor, Request $request, AuditLogger $audit): RedirectResponse
    {
        abort_unless($vendor->isRestaurant(), 404);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'phone' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:255'],
            'cuisines' => ['nullable', 'string', 'max:255'],
        ]);

        $vendor->fill([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'city' => $validated['city'] ?? null,
            'address' => $validated['address'] ?? null,
            'cuisines' => $this->cuisineList($validated['cuisines'] ?? null),
        ])->save();

        $audit->log('admin.restaurant_profile_updated', $request->user(), $vendor, [
            'name' => $vendor->name,
        ]);

        return redirect()->route('admin.restaurants.show', $vendor)
            ->with('status', 'Restaurant profile saved.');
    }

    public function options(Vendor $vendor, Product $product): View
    {
        $this->assertProduct($vendor, $product);

        $product->load(['optionGroups.options', 'category']);

        return view('admin.restaurants.options', [
            'vendor' => $vendor,
            'product' => $product,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function storeGroup(
        Vendor $vendor,
        Product $product,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_required' => ['nullable', 'boolean'],
        ]);

        $group = $options->createGroup($product, $validated);
        $audit->log('admin.option_group_created', $request->user(), $group, ['product_id' => $product->id]);

        return back()->with('status', 'Option group added.');
    }

    public function updateGroup(
        Vendor $vendor,
        Product $product,
        ProductOptionGroup $group,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);
        $this->assertGroup($product, $group);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_required' => ['nullable', 'boolean'],
        ]);

        $options->updateGroup($group, [
            'name' => $validated['name'],
            'min_select' => (int) ($validated['min_select'] ?? $group->min_select),
            'max_select' => (int) ($validated['max_select'] ?? $group->max_select),
            'is_required' => (bool) ($validated['is_required'] ?? false),
        ]);

        $audit->log('admin.option_group_updated', $request->user(), $group, ['product_id' => $product->id]);

        return back()->with('status', 'Option group updated.');
    }

    public function destroyGroup(
        Vendor $vendor,
        Product $product,
        ProductOptionGroup $group,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);
        $this->assertGroup($product, $group);

        $options->deleteGroup($group);
        $audit->log('admin.option_group_deleted', $request->user(), $product, ['group' => $group->name]);

        return back()->with('status', 'Option group removed.');
    }

    public function storeOption(
        Vendor $vendor,
        Product $product,
        ProductOptionGroup $group,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);
        $this->assertGroup($product, $group);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $option = $options->createOption($group, $validated);
        $audit->log('admin.option_created', $request->user(), $option, ['product_id' => $product->id]);

        return back()->with('status', 'Option added.');
    }

    public function updateOption(
        Vendor $vendor,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $options->updateOption($group, $option, $validated);
        $audit->log('admin.option_updated', $request->user(), $option, ['product_id' => $product->id]);

        return back()->with('status', 'Option updated.');
    }

    public function destroyOption(
        Vendor $vendor,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        Request $request,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertProduct($vendor, $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $options->deleteOption($option);
        $audit->log('admin.option_deleted', $request->user(), $group, ['option' => $option->name]);

        return back()->with('status', 'Option removed.');
    }

    public function destroyReview(
        Vendor $vendor,
        BusinessReview $review,
        Request $request,
        AuditLogger $audit,
    ): RedirectResponse {
        $businessIds = $vendor->businesses()->pluck('businesses.id')->all();

        abort_unless(in_array((int) $review->business_id, array_map('intval', $businessIds), true), 404);

        $review->delete();
        $audit->log('admin.restaurant_review_removed', $request->user(), $vendor, [
            'review_id' => $review->id,
            'rating' => $review->rating,
        ]);

        return back()->with('status', 'Review removed.');
    }

    private function assertProduct(Vendor $vendor, Product $product): void
    {
        abort_unless((int) $product->vendor_id === (int) $vendor->id, 404);
    }

    private function assertGroup(Product $product, ProductOptionGroup $group): void
    {
        abort_unless((int) $group->product_id === (int) $product->id, 404);
    }

    private function assertOption(ProductOptionGroup $group, ProductOption $option): void
    {
        abort_unless((int) $option->product_option_group_id === (int) $group->id, 404);
    }

    /**
     * @return list<string>
     */
    private function cuisineList(?string $cuisines): array
    {
        return collect(explode(',', (string) $cuisines))
            ->map(fn (string $cuisine): string => trim($cuisine))
            ->filter()
            ->unique()
            ->take(10)
            ->values()
            ->all();
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'restaurant';
        $slug = $base;
        $suffix = 2;

        while (Vendor::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    public function updateSettings(Vendor $vendor, Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'vendor_type' => ['nullable', Rule::in(Vendor::TYPES)],
            'accepts_orders' => ['nullable', 'boolean'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'min_order_amount' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'pickup_enabled' => ['nullable', 'boolean'],
            'delivery_enabled' => ['nullable', 'boolean'],
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'delivery_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'is_featured' => ['nullable', 'boolean'],
            'cuisines' => ['nullable'],
        ]);

        foreach ([
            'vendor_type',
            'accepts_orders',
            'preparation_minutes',
            'min_order_amount',
            'pickup_enabled',
            'delivery_enabled',
            'shipping_fee',
            'free_shipping_threshold',
            'delivery_minutes',
            'is_featured',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $vendor->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('cuisines', $validated)) {
            $vendor->cuisines = collect(
                is_array($validated['cuisines'])
                    ? $validated['cuisines']
                    : explode(',', (string) $validated['cuisines']),
            )
                ->map(fn ($cuisine): string => trim((string) $cuisine))
                ->filter()
                ->unique()
                ->take(10)
                ->values()
                ->all();
        }

        $vendor->accepts_orders = (bool) ($validated['accepts_orders'] ?? $vendor->accepts_orders);
        $vendor->pickup_enabled = (bool) ($validated['pickup_enabled'] ?? $vendor->pickup_enabled);
        $vendor->delivery_enabled = (bool) ($validated['delivery_enabled'] ?? $vendor->delivery_enabled);
        $vendor->save();

        $audit->log('admin.restaurant_updated', $request->user(), $vendor, [
            'accepts_orders' => $vendor->accepts_orders,
            'vendor_type' => $vendor->vendor_type,
        ]);

        return back()->with('status', 'Restaurant settings saved.');
    }

    public function toggleAccepting(Vendor $vendor, Request $request, AuditLogger $audit): RedirectResponse
    {
        $vendor->forceFill(['accepts_orders' => ! $vendor->accepts_orders])->save();

        $audit->log('admin.restaurant_accepting_toggled', $request->user(), $vendor, [
            'accepts_orders' => $vendor->accepts_orders,
        ]);

        return back()->with('status', $vendor->accepts_orders
            ? 'Restaurant is accepting orders again.'
            : 'Restaurant paused new orders.');
    }

    public function toggleType(Vendor $vendor, Request $request, AuditLogger $audit): RedirectResponse
    {
        $next = $vendor->isRestaurant() ? Vendor::TYPE_SHOP : Vendor::TYPE_RESTAURANT;
        $vendor->forceFill(['vendor_type' => $next])->save();

        $audit->log('admin.restaurant_type_updated', $request->user(), $vendor, [
            'vendor_type' => $next,
        ]);

        return back()->with('status', 'Seller switched to '.$next.' mode.');
    }
}
