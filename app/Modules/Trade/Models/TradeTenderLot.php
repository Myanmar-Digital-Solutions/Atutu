<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeTenderLot extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'tender_id',
        'lot_no',
        'title',
        'description',
        'quantity',
        'unit',
        'budget',
        'specs',
        'delivery_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lot_no' => 'integer',
            'quantity' => 'integer',
            'budget' => 'integer',
            'specs' => 'array',
            'delivery_at' => 'datetime',
        ];
    }

    public function tender(): BelongsTo
    {
        return $this->belongsTo(TradeTender::class, 'tender_id');
    }

    public function bidItems(): HasMany
    {
        return $this->hasMany(TradeTenderBidItem::class, 'lot_id');
    }
}
