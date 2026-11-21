<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeQuoteItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'quote_id',
        'rfq_item_id',
        'line_no',
        'name',
        'description',
        'quantity',
        'unit',
        'unit_price',
        'line_total',
        'specs',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
            'specs' => 'array',
        ];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(TradeQuote::class, 'quote_id');
    }

    public function rfqItem(): BelongsTo
    {
        return $this->belongsTo(TradeRfqItem::class, 'rfq_item_id');
    }
}
