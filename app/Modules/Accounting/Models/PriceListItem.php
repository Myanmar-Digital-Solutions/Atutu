<?php

namespace App\Modules\Accounting\Models;

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceListItem extends Model
{
    protected $connection = BusinessSchema::CONNECTION;

    protected $table = 'price_list_items';

    protected $fillable = [
        'item_id',
        'unit_amount',
        'min_quantity',
    ];

    protected function casts(): array
    {
        return [
            'unit_amount' => 'integer',
            'min_quantity' => 'integer',
        ];
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }
}
