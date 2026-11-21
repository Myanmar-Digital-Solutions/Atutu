<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\ShopCategory;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VendorMenuCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $vendor = $this->vendor($request);

        $categories = $vendor->menuCategories()
            ->withCount(['products' => fn ($query) => $query->where('vendor_id', $vendor->id)])
            ->get();

        return response()->json([
            'data' => $categories
                ->map(fn (ShopCategory $category) => $this->payload($category))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);

        $validated = $this->validated($request, $vendor);

        $category = ShopCategory::query()->create([
            ...$validated,
            'vendor_id' => $vendor->id,
            'slug' => $this->uniqueSlug($vendor, $validated['name']),
            'position' => $validated['position']
                ?? (int) $vendor->menuCategories()->max('position') + 1,
        ]);

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('vendor.menu_category_created', $request->user(), $category, [
            'name' => $category->name,
        ]);

        return response()->json($this->payload($category), 201);
    }

    public function update(
        Request $request,
        ShopCategory $menuCategory,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $menuCategory);

        $validated = $this->validated($request, $vendor, $menuCategory);

        if (isset($validated['name']) && $validated['name'] !== $menuCategory->name) {
            $validated['slug'] = $this->uniqueSlug($vendor, $validated['name'], $menuCategory->id);
        }

        $menuCategory->fill($validated)->save();

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('vendor.menu_category_updated', $request->user(), $menuCategory, [
            'name' => $menuCategory->name,
        ]);

        return response()->json($this->payload($menuCategory));
    }

    public function destroy(
        Request $request,
        ShopCategory $menuCategory,
        AuditLogger $audit,
    ): JsonResponse {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $menuCategory);

        $menuCategory->products()->where('vendor_id', $vendor->id)->update(['shop_category_id' => null]);
        $menuCategory->delete();

        Cache::forget(CatalogController::CATEGORIES_CACHE_KEY);

        $audit->log('vendor.menu_category_deleted', $request->user(), $menuCategory, [
            'name' => $menuCategory->name,
        ]);

        return response()->json(null, 204);
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if (! $vendor->isRestaurant()) {
            throw ValidationException::withMessages([
                'vendor_type' => ['Menu categories are available to restaurant sellers only.'],
            ]);
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, ShopCategory $category): void
    {
        if ($category->vendor_id !== $vendor->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(
        Request $request,
        Vendor $vendor,
        ?ShopCategory $category = null,
    ): array {
        return $request->validate([
            'name' => [$category === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(ShopCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => $category->description,
            'position' => $category->position,
            'is_active' => (bool) $category->is_active,
            'products_count' => (int) ($category->products_count ?? 0),
        ];
    }

    private function uniqueSlug(Vendor $vendor, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'menu';
        $slug = $base;
        $suffix = 2;

        while (ShopCategory::query()
            ->where('vendor_id', $vendor->id)
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
