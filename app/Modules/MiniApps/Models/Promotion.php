<?php

namespace App\Modules\MiniApps\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Promotion extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'business_id',
        'title',
        'description',
        'code',
        'discount_label',
        'image_url',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('starts_at')
                ->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $query) => $query
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>=', $now));
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->active()->where(fn (Builder $query) => $query
            ->whereNull('business_id')
            ->orWhereHas('business', fn (Builder $query) => $query
                ->where('is_active', true)
                ->whereNull('deleted_at')));
    }
}
