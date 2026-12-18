<?php

namespace App\Modules\Expo\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpoHall extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_event_id',
        'code',
        'name',
        'name_myanmar',
        'description',
        'map_image_url',
        'map_width',
        'map_height',
        'position',
        'color',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'map_width' => 'integer',
            'map_height' => 'integer',
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function booths(): HasMany
    {
        return $this->hasMany(ExpoBooth::class, 'expo_hall_id')->orderBy('code');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(ExpoSession::class, 'expo_hall_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
