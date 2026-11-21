<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'product_id',
        'product_variant_id',
        'variant_key',
        'options',
        'quantity',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'product_variant_id' => 'integer',
            'options' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function unitPrice(): int
    {
        $base = (int) ($this->variant?->effectivePrice() ?? $this->product?->effectivePrice() ?? 0);

        return $base + $this->optionsTotal();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function selectedOptions(): array
    {
        return array_values(array_filter(
            array_map(
                fn ($option): array => is_array($option) ? $option : [],
                (array) ($this->options ?? []),
            ),
            fn (array $option): bool => isset($option['id']),
        ));
    }

    public function optionsTotal(): int
    {
        return (int) collect($this->selectedOptions())->sum(fn (array $option): int => (int) ($option['price_delta'] ?? 0));
    }

    /**
     * A stable cart key: variant plus the chosen option combination, so the
     * same dish with different extras is kept on separate lines.
     *
     * @param  array<int, int|string>  $optionIds
     */
    public static function keyFor(?int $variantId, array $optionIds): string
    {
        $ids = collect($optionIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->sort()
            ->values();

        if ($ids->isEmpty()) {
            return $variantId === null ? '' : (string) $variantId;
        }

        return 'o'.substr(sha1(($variantId ?? 0).'|'.$ids->implode(',')), 0, 24);
    }

    /**
     * True when the selected options no longer satisfy the dish's groups.
     */
    public function optionsStillValid(): bool
    {
        $product = $this->product;

        if ($product === null) {
            return false;
        }

        if (! $product->relationLoaded('optionGroups')) {
            $product->load(['optionGroups.options']);
        }

        $groups = $product->optionGroups
            ->map(function ($group) {
                $group->setRelation('options', $group->options->where('is_active', true)->values());

                return $group;
            })
            ->filter(fn ($group): bool => $group->options->isNotEmpty());

        $selected = collect($this->selectedOptions());
        $activeIds = $groups->flatMap(fn ($group) => $group->options)->pluck('id')->map(fn ($id): int => (int) $id);

        if ($selected->pluck('id')->map(fn ($id): int => (int) $id)->diff($activeIds)->isNotEmpty()) {
            return false;
        }

        foreach ($groups as $group) {
            $count = $selected
                ->filter(fn (array $option): bool => (int) ($option['group_id'] ?? 0) === (int) $group->id)
                ->count();

            if ($count < $group->minimumSelections() || $count > $group->maximumSelections()) {
                return false;
            }
        }

        return true;
    }

    public function lineTotal(): int
    {
        return $this->unitPrice() * $this->quantity;
    }

    public function isAvailable(): bool
    {
        $product = $this->product;

        if ($product === null
            || $product->trashed()
            || ! $product->isOrderable()) {
            return false;
        }

        if ($product->isDigital()) {
            return $product->hasDigitalFile();
        }

        if (! $this->optionsStillValid()) {
            return false;
        }

        if (! $product->tracksStock()) {
            return true;
        }

        $variant = $this->variant;

        if ($this->product_variant_id !== null) {
            return $variant !== null
                && $variant->product_id === $product->id
                && $variant->is_active
                && $this->quantity <= $variant->stock_quantity;
        }

        if ($product->requiresVariant()) {
            return false;
        }

        return $this->quantity <= $product->stock_quantity;
    }

    /**
     * Remaining sellable quantity for this cart line, or null when the product
     * is prepared on demand and does not hold an inventory count.
     */
    public function availableStock(): ?int
    {
        if ($this->product !== null && ! $this->product->tracksStock()) {
            return null;
        }

        $variant = $this->variant;

        if ($this->product_variant_id !== null) {
            return (int) ($variant?->stock_quantity ?? 0);
        }

        return (int) ($this->product?->stock_quantity ?? 0);
    }
}
