<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeOrderItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'product_id',
        'quote_item_id',
        'line_no',
        'name',
        'sku',
        'description',
        'specs',
        'quantity',
        'unit',
        'unit_price',
        'line_total',
        'hs_code',
        'origin_country',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'specs' => 'array',
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(TradeProduct::class, 'product_id');
    }
}
