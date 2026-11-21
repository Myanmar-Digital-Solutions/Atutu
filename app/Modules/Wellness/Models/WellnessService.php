<?php

namespace App\Modules\Wellness\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WellnessService extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'wellness_venue_id',
        'name',
        'type',
        'description',
        'duration_minutes',
        'price',
        'capacity',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'duration_minutes' => 'integer',
            'price' => 'integer',
            'capacity' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(WellnessVenue::class, 'wellness_venue_id');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(WellnessAppointment::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
