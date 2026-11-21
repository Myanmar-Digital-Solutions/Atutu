<?php

namespace App\Modules\Shop\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends Model
{
    /**
     * @var list<string>
     */
    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_CREDITED = 'credited';

    public const PAYOUT_REVERSED = 'reversed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'product_id',
        'product_type',
        'vendor_id',
        'contributor_id',
        'reseller_link_id',
        'product_variant_id',
        'name',
        'variant_name',
        'options',
        'sku',
        'unit_price',
        'quantity',
        'line_total',
        'commission_amount',
        'vendor_amount',
        'royalty_total',
        'reseller_bps',
        'reseller_amount',
        'payout_status',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'quantity' => 'integer',
            'line_total' => 'integer',
            'commission_amount' => 'integer',
            'vendor_amount' => 'integer',
            'royalty_total' => 'integer',
            'product_variant_id' => 'integer',
            'contributor_id' => 'integer',
            'options' => 'array',
            'meta' => 'array',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function selectedOptions(): array
    {
        return collect($this->options ?? [])
            ->filter(fn ($option): bool => is_array($option) && isset($option['name']))
            ->values()
            ->all();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function contributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contributor_id');
    }

    public function royaltySplits(): HasMany
    {
        return $this->hasMany(OrderItemRoyaltySplit::class);
    }
}
