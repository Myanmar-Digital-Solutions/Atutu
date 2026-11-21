<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductOption;
use App\Modules\Shop\Models\ProductOptionGroup;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ProductOptionService
{
    /**
     * Active choice groups for a dish, ordered for the menu sheet.
     *
     * @return Collection<int, ProductOptionGroup>
     */
    public function groups(Product $product): Collection
    {
        $groups = $product->relationLoaded('optionGroups')
            ? $product->optionGroups
            : $product->optionGroups()->with('options')->get();

        return $groups
            ->map(function (ProductOptionGroup $group): ProductOptionGroup {
                $options = $group->options
                    ->where('is_active', true)
                    ->sortBy([['position', 'asc'], ['id', 'asc']])
                    ->values()
                    ->each(fn (ProductOption $option) => $option->setRelation('group', $group));

                $group->setRelation('options', $options);

                return $group;
            })
            ->filter(fn (ProductOptionGroup $group): bool => $group->options->isNotEmpty())
            ->values();
    }

    /**
     * Validate a buyer's selection against the dish groups and return the
     * priced snapshot stored on the cart line and the order.
     *
     * @param  array<int, int|string>  $optionIds
     * @return array{options: list<array<string, mixed>>, total: int}
     */
    public function resolve(Product $product, array $optionIds): array
    {
        $ids = collect($optionIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $groups = $this->groups($product);
        $options = $groups->flatMap(fn (ProductOptionGroup $group) => $group->options);
        $byId = $options->keyBy('id');

        if ($ids->isNotEmpty() && $byId->isEmpty()) {
            throw ValidationException::withMessages([
                'options' => ['This item does not have options.'],
            ]);
        }

        $selectedByGroup = $ids
            ->map(fn (int $id) => $byId->get($id))
            ->filter();

        if ($selectedByGroup->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'options' => ['One of the selected options is no longer available.'],
            ]);
        }

        foreach ($groups as $group) {
            $count = $selectedByGroup
                ->filter(fn (ProductOption $option): bool => (int) $option->product_option_group_id === (int) $group->id)
                ->count();
            $minimum = $group->minimumSelections();
            $maximum = $group->maximumSelections();

            if ($count < $minimum) {
                throw ValidationException::withMessages([
                    'options' => [$minimum === 1
                        ? "Choose an option for {$group->name}."
                        : "Choose at least {$minimum} options for {$group->name}."],
                ]);
            }

            if ($count > $maximum) {
                throw ValidationException::withMessages([
                    'options' => ["Choose up to {$maximum} option".($maximum === 1 ? '' : 's')." for {$group->name}."],
                ]);
            }
        }

        $snapshot = $options
            ->filter(fn (ProductOption $option): bool => $ids->contains((int) $option->id))
            ->sortBy(fn (ProductOption $option): string => sprintf(
                '%05d-%05d-%010d',
                (int) ($option->group?->position ?? 0),
                (int) $option->position,
                (int) $option->id,
            ))
            ->map(fn (ProductOption $option): array => [
                'id' => $option->id,
                'group_id' => $option->product_option_group_id,
                'group_name' => $option->group?->name,
                'name' => $option->name,
                'price_delta' => (int) $option->price_delta,
            ])
            ->values()
            ->all();

        return [
            'options' => $snapshot,
            'total' => (int) collect($snapshot)->sum('price_delta'),
        ];
    }

    /**
     * @param  array<int, int|string>  $optionIds
     */
    public function key(array $optionIds): string
    {
        $ids = collect($optionIds)->map(fn ($id): int => (int) $id)->filter()->unique()->sort()->values();

        return $ids->isEmpty() ? '' : substr(sha1($ids->implode(',')), 0, 16);
    }

    /**
     * @return list<int>
     */
    public function idsFromSnapshot(mixed $snapshot): array
    {
        return collect(is_array($snapshot) ? $snapshot : [])
            ->map(fn ($option): int => (int) (is_array($option) ? ($option['id'] ?? 0) : 0))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    public function optionTotal(array $options): int
    {
        return (int) collect($options)->sum(fn (array $option): int => (int) ($option['price_delta'] ?? 0));
    }

    /**
     * @param  list<array<string, mixed>>  $options
     */
    public static function optionLabel(array $options): string
    {
        return collect($options)
            ->pluck('name')
            ->filter()
            ->implode(', ');
    }
}
