<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeProductTier extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'min_qty',
        'max_qty',
        'unit_price',
        'currency',
        'currency_exponent',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'min_qty' => 'integer',
            'max_qty' => 'integer',
            'unit_price' => 'integer',
            'currency_exponent' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(TradeProduct::class, 'product_id');
    }
}
