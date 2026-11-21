<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeRfqItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'rfq_id',
        'line_no',
        'name',
        'description',
        'quantity',
        'unit',
        'target_unit_price',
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
            'target_unit_price' => 'integer',
            'specs' => 'array',
        ];
    }

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(TradeRfq::class, 'rfq_id');
    }
}
