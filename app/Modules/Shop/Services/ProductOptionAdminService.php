<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductOption;
use App\Modules\Shop\Models\ProductOptionGroup;
use Illuminate\Support\Facades\DB;

/**
 * Option group CRUD shared by the vendor API and the web portals so both
 * surfaces keep the same default/exclusivity rules.
 */
class ProductOptionAdminService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function createGroup(Product $product, array $data): ProductOptionGroup
    {
        return $product->optionGroups()->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'min_select' => (int) ($data['min_select'] ?? 0),
            'max_select' => max(1, (int) ($data['max_select'] ?? 1)),
            'is_required' => (bool) ($data['is_required'] ?? false),
            'position' => (int) ($data['position'] ?? $product->optionGroups()->count()),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateGroup(ProductOptionGroup $group, array $data): ProductOptionGroup
    {
        $group->fill($data)->save();

        return $group;
    }

    public function deleteGroup(ProductOptionGroup $group): void
    {
        $group->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createOption(ProductOptionGroup $group, array $data): ProductOption
    {
        return DB::transaction(function () use ($group, $data): ProductOption {
            if ((bool) ($data['is_default'] ?? false)) {
                $group->options()->update(['is_default' => false]);
            }

            return $group->options()->create([
                'name' => $data['name'],
                'price_delta' => (int) ($data['price_delta'] ?? 0),
                'is_default' => (bool) ($data['is_default'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'position' => (int) ($data['position'] ?? $group->options()->count()),
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateOption(ProductOptionGroup $group, ProductOption $option, array $data): ProductOption
    {
        DB::transaction(function () use ($group, $option, $data): void {
            if ((bool) ($data['is_default'] ?? false)) {
                $group->options()->whereKeyNot($option->id)->update(['is_default' => false]);
            }

            $option->fill($data)->save();
        });

        return $option;
    }

    public function deleteOption(ProductOption $option): void
    {
        $option->delete();
    }
}
