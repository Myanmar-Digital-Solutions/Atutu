<?php

namespace App\Http\Controllers\Partner;

use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductOption;
use App\Modules\Shop\Models\ProductOptionGroup;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use App\Modules\Shop\Services\ProductOptionAdminService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MenuController extends Controller
{
    public function index(Request $request): View
    {
        $vendor = $this->vendor($request);

        $categories = ShopCategory::query()
            ->where('vendor_id', $vendor->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $products = Product::query()
            ->where('vendor_id', $vendor->id)
            ->with('category')
            ->withCount('optionGroups')
            ->orderBy('name')
            ->get();

        return view('partner.menu', [
            'restaurant' => $vendor,
            'categories' => $categories,
            'products' => $products,
            'uncategorized' => $products->whereNull('shop_category_id'),
            'masterItems' => MarketPriceItem::query()
                ->with('category:id,slug,name')
                ->orderBy('name')
                ->get(['id', 'category_id', 'name', 'name_myanmar']),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function storeCategory(Request $request, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
        ]);

        $category = ShopCategory::query()->create([
            'vendor_id' => $vendor->id,
            'name' => $validated['name'],
            'slug' => $this->uniqueCategorySlug($vendor, $validated['name']),
            'position' => (int) $vendor->menuCategories()->max('position') + 1,
            'is_active' => true,
        ]);

        $audit->log('partner.category_created', $request->user(), $category, ['name' => $category->name]);

        return back()->with('status', 'Menu section added.');
    }

    public function storeDish(Request $request, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        $validated = $this->validateDish($request, $vendor);

        $product = Product::query()->create([
            'vendor_id' => $vendor->id,
            'shop_category_id' => $validated['category_id'] ?? null,
            'item_id' => $validated['item_id'] ?? null,
            'name' => $validated['name'],
            'slug' => $this->uniqueProductSlug($validated['name']),
            'description' => $validated['description'] ?? null,
            'price' => (int) $validated['price'],
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
            'product_type' => Product::TYPE_PHYSICAL,
            'condition' => Product::CONDITION_NEW,
            'stock_quantity' => 0,
            'track_stock' => false,
            'preparation_minutes' => $validated['preparation_minutes'] ?? null,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $audit->log('partner.dish_created', $request->user(), $product, ['name' => $product->name]);

        return redirect()->route('partner.menu.options', $product)
            ->with('status', 'Dish added. Add option groups below if customers should pick a size or extras.');
    }

    public function updateDish(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $validated = $this->validateDish($request, $vendor);

        $product->fill([
            'shop_category_id' => $validated['category_id'] ?? null,
            'item_id' => $validated['item_id'] ?? null,
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => (int) $validated['price'],
            'preparation_minutes' => $validated['preparation_minutes'] ?? null,
            'is_featured' => (bool) ($validated['is_featured'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ])->save();

        $audit->log('partner.dish_updated', $request->user(), $product, ['name' => $product->name]);

        return back()->with('status', 'Dish updated.');
    }

    public function toggleDish(Request $request, Product $product, AuditLogger $audit): RedirectResponse
    {
        $this->assertOwner($this->vendor($request), $product);

        $product->forceFill(['is_active' => ! $product->is_active])->save();
        $audit->log('partner.dish_toggled', $request->user(), $product, ['is_active' => $product->is_active]);

        return back()->with('status', $product->is_active ? 'Dish is back on the menu.' : 'Dish hidden from customers.');
    }

    public function options(Request $request, Product $product): View
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $product->load(['optionGroups.options', 'category']);

        return view('partner.options', [
            'restaurant' => $vendor,
            'product' => $product,
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function storeGroup(Request $request, Product $product, ProductOptionAdminService $options, AuditLogger $audit): RedirectResponse
    {
        $this->assertOwner($this->vendor($request), $product);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_required' => ['nullable', 'boolean'],
        ]);

        $group = $options->createGroup($product, $validated);

        $audit->log('partner.option_group_created', $request->user(), $group, ['product_id' => $product->id]);

        return back()->with('status', 'Option group added.');
    }

    public function updateGroup(Request $request, Product $product, ProductOptionGroup $group, ProductOptionAdminService $options, AuditLogger $audit): RedirectResponse
    {
        $this->assertOwner($this->vendor($request), $product);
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

        $audit->log('partner.option_group_updated', $request->user(), $group, ['product_id' => $product->id]);

        return back()->with('status', 'Option group updated.');
    }

    public function destroyGroup(Request $request, Product $product, ProductOptionGroup $group, ProductOptionAdminService $options, AuditLogger $audit): RedirectResponse
    {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);

        $options->deleteGroup($group);
        $audit->log('partner.option_group_deleted', $request->user(), $product, ['group' => $group->name]);

        return back()->with('status', 'Option group removed.');
    }

    public function storeOption(Request $request, Product $product, ProductOptionGroup $group, ProductOptionAdminService $options, AuditLogger $audit): RedirectResponse
    {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);

        $validated = $this->validateOption($request);

        $option = $options->createOption($group, $validated);

        $audit->log('partner.option_created', $request->user(), $option, ['product_id' => $product->id]);

        return back()->with('status', 'Option added.');
    }

    public function updateOption(
        Request $request,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $validated = $this->validateOption($request);

        $options->updateOption($group, $option, $validated);

        $audit->log('partner.option_updated', $request->user(), $option, ['product_id' => $product->id]);

        return back()->with('status', 'Option updated.');
    }

    public function destroyOption(
        Request $request,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        ProductOptionAdminService $options,
        AuditLogger $audit,
    ): RedirectResponse {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $options->deleteOption($option);
        $audit->log('partner.option_deleted', $request->user(), $group, ['option' => $option->name]);

        return back()->with('status', 'Option removed.');
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->attributes->get('restaurant');

        if ($vendor instanceof Vendor) {
            return $vendor;
        }

        $vendor = $request->user()?->vendor()->first();

        abort_unless($vendor instanceof Vendor, 403);

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, Product $product): void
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
     * @return array<string, mixed>
     */
    private function validateDish(Request $request, Vendor $vendor): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price' => ['required', 'integer', 'min:0', 'max:100000000'],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('shop_categories', 'id')->where('vendor_id', $vendor->id),
            ],
            'item_id' => ['nullable', 'integer', 'exists:market_price_items,id'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateOption(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    private function uniqueProductSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'dish';
        $slug = $base;
        $suffix = 2;

        while (Product::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    private function uniqueCategorySlug(Vendor $vendor, string $name): string
    {
        $base = Str::slug($name) ?: 'section';
        $slug = $base;
        $suffix = 2;

        while (ShopCategory::query()->where('vendor_id', $vendor->id)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
