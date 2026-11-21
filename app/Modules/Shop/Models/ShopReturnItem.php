<?php

namespace App\Modules\Shop\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopReturnItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'shop_return_request_id',
        'order_item_id',
        'quantity',
        'refund_amount',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'refund_amount' => 'integer',
        ];
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ShopReturnRequest::class, 'shop_return_request_id');
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }
}
