<?php

namespace App\Modules\Shop\Http\Controllers;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductOption;
use App\Modules\Shop\Models\ProductOptionGroup;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class VendorProductOptionController extends Controller
{
    public function index(Request $request, Product $product): JsonResponse
    {
        $this->assertOwner($this->vendor($request), $product);

        $product->load('optionGroups.options');

        return response()->json([
            'data' => $product->optionGroups
                ->map(fn (ProductOptionGroup $group): array => $this->groupPayload($group))
                ->values()
                ->all(),
        ]);
    }

    public function storeGroup(Request $request, Product $product, AuditLogger $audit): JsonResponse
    {
        $vendor = $this->vendor($request);
        $this->assertOwner($vendor, $product);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_required' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $group = $product->optionGroups()->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'min_select' => (int) ($validated['min_select'] ?? 0),
            'max_select' => max(1, (int) ($validated['max_select'] ?? 1)),
            'is_required' => (bool) ($validated['is_required'] ?? false),
            'position' => (int) ($validated['position'] ?? $product->optionGroups()->count()),
        ]);

        $audit->log('vendor.option_group_created', $request->user(), $group, [
            'product_id' => $product->id,
            'name' => $group->name,
        ]);

        return response()->json(['data' => $this->groupPayload($group->load('options'))], 201);
    }

    public function updateGroup(Request $request, Product $product, ProductOptionGroup $group, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'min_select' => ['nullable', 'integer', 'min:0', 'max:20'],
            'max_select' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_required' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $group->fill($validated)->save();
        $audit->log('vendor.option_group_updated', $request->user(), $group, [
            'product_id' => $product->id,
        ]);

        return response()->json(['data' => $this->groupPayload($group->load('options'))]);
    }

    public function destroyGroup(Request $request, Product $product, ProductOptionGroup $group, AuditLogger $audit): Response
    {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);

        $group->delete();
        $audit->log('vendor.option_group_deleted', $request->user(), $product, [
            'group' => $group->name,
        ]);

        return response()->noContent();
    }

    public function storeOption(Request $request, Product $product, ProductOptionGroup $group, AuditLogger $audit): JsonResponse
    {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'price_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        $option = DB::transaction(function () use ($group, $validated) {
            if ((bool) ($validated['is_default'] ?? false)) {
                $group->options()->update(['is_default' => false]);
            }

            return $group->options()->create([
                'name' => $validated['name'],
                'price_delta' => (int) ($validated['price_delta'] ?? 0),
                'is_default' => (bool) ($validated['is_default'] ?? false),
                'is_active' => (bool) ($validated['is_active'] ?? true),
                'position' => (int) ($validated['position'] ?? $group->options()->count()),
            ]);
        });

        $audit->log('vendor.option_created', $request->user(), $option, [
            'product_id' => $product->id,
            'group_id' => $group->id,
        ]);

        return response()->json(['data' => $this->optionPayload($option)], 201);
    }

    public function updateOption(
        Request $request,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        AuditLogger $audit,
    ): JsonResponse {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'price_delta' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'is_default' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ]);

        DB::transaction(function () use ($group, $option, $validated): void {
            if ((bool) ($validated['is_default'] ?? false)) {
                $group->options()->whereKeyNot($option->id)->update(['is_default' => false]);
            }

            $option->fill($validated)->save();
        });

        $audit->log('vendor.option_updated', $request->user(), $option, [
            'product_id' => $product->id,
            'group_id' => $group->id,
        ]);

        return response()->json(['data' => $this->optionPayload($option->refresh())]);
    }

    public function destroyOption(
        Request $request,
        Product $product,
        ProductOptionGroup $group,
        ProductOption $option,
        AuditLogger $audit,
    ): Response {
        $this->assertOwner($this->vendor($request), $product);
        $this->assertGroup($product, $group);
        $this->assertOption($group, $option);

        $option->delete();
        $audit->log('vendor.option_deleted', $request->user(), $group, [
            'product_id' => $product->id,
            'option' => $option->name,
        ]);

        return response()->noContent();
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->user()->vendor()->first();

        if ($vendor === null) {
            abort(403, 'Become a seller first.');
        }

        if (! $vendor->isActive()) {
            abort(403, 'Your shop is suspended. Contact support.');
        }

        return $vendor;
    }

    private function assertOwner(Vendor $vendor, Product $product): void
    {
        if ($product->vendor_id !== $vendor->id) {
            abort(404);
        }
    }

    private function assertGroup(Product $product, ProductOptionGroup $group): void
    {
        if ((int) $group->product_id !== (int) $product->id) {
            abort(404);
        }
    }

    private function assertOption(ProductOptionGroup $group, ProductOption $option): void
    {
        if ((int) $option->product_option_group_id !== (int) $group->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function groupPayload(ProductOptionGroup $group): array
    {
        return [
            'id' => $group->id,
            'product_id' => $group->product_id,
            'name' => $group->name,
            'description' => $group->description,
            'min_select' => $group->minimumSelections(),
            'max_select' => $group->maximumSelections(),
            'is_required' => (bool) $group->is_required,
            'position' => (int) $group->position,
            'options' => $group->options
                ->sortBy([['position', 'asc'], ['id', 'asc']])
                ->map(fn (ProductOption $option): array => $this->optionPayload($option))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function optionPayload(ProductOption $option): array
    {
        return [
            'id' => $option->id,
            'group_id' => $option->product_option_group_id,
            'name' => $option->name,
            'price_delta' => (int) $option->price_delta,
            'is_default' => (bool) $option->is_default,
            'is_active' => (bool) $option->is_active,
            'position' => (int) $option->position,
        ];
    }
}
