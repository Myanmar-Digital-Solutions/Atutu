<?php

namespace App\Modules\Trade\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradeCategory extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'slug',
        'name_en',
        'name_my',
        'icon',
        'applies_to',
        'position',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('position');
    }

    public function products(): HasMany
    {
        return $this->hasMany(TradeProduct::class, 'trade_category_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function label(bool $burmese = false): string
    {
        return $burmese && $this->name_my ? $this->name_my : $this->name_en;
    }
}
