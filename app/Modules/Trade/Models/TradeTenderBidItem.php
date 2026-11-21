<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeTenderBidItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'bid_id',
        'lot_id',
        'quantity',
        'unit_price',
        'line_total',
        'lead_time_days',
        'specs',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'lead_time_days' => 'integer',
            'specs' => 'array',
        ];
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(TradeTenderBid::class, 'bid_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(TradeTenderLot::class, 'lot_id');
    }
}
