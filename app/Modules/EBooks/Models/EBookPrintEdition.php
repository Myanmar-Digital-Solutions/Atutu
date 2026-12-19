<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Shop\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The paper copy of a digital title. Deliberately a pointer, not a duplicate: the physical
 * book is an ordinary Shop `product` with stock, weight and a shipping address, so the cart,
 * the courier and the ledger all keep working the way they do for every other object Atutu
 * sells. This row is only the seam that lets the reader tap "order the paper one" from the
 * page they are already looking at.
 *
 * `free_delivery` defaults to true because the published offer is the reason the feature
 * exists — the store pays postage so a hardcover does not cost more at home than on the bus.
 */
class EBookPrintEdition extends Model
{
    protected $table = 'ebook_print_editions';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'physical_product_id',
        'note',
        'note_my',
        'delivery_fee',
        'free_delivery',
        'is_available',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'physical_product_id' => 'integer',
            'delivery_fee' => 'integer',
            'free_delivery' => 'boolean',
            'is_available' => 'boolean',
        ];
    }

    /**
     * The e-book whose page shows this order button.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * The paper book that actually gets sold.
     */
    public function physical(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'physical_product_id')->withTrashed();
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeOrderable(Builder $query): Builder
    {
        return $query->where('is_available', true);
    }

    /**
     * What the member pays to have it brought to them, which is zero whenever the shop has
     * agreed to carry the title to the door.
     */
    public function deliveryCost(): int
    {
        return $this->free_delivery ? 0 : max(0, (int) $this->delivery_fee);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'product_id' => (int) $this->product_id,
            'physical_product_id' => $this->physical_product_id === null ? null : (int) $this->physical_product_id,
            'note' => $this->note,
            'note_my' => $this->note_my,
            'delivery_fee' => $this->deliveryCost(),
            'free_delivery' => (bool) $this->free_delivery,
            'available' => (bool) $this->is_available,
        ];
    }
}
