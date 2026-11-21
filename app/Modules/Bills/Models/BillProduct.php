<?php

namespace App\Modules\Bills\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillProduct extends Model
{
    public const TYPE_TOPUP = 'topup';

    public const TYPE_DATA = 'data';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bill_provider_id',
        'sku',
        'name',
        'type',
        'amount',
        'validity_days',
        'description',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'validity_days' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(BillProvider::class, 'bill_provider_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function isData(): bool
    {
        return $this->type === self::TYPE_DATA;
    }
}
