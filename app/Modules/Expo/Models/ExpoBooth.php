<?php

namespace App\Modules\Expo\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExpoBooth extends Model
{
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_OCCUPIED = 'occupied';

    public const STATUS_CLOSED = 'closed';

    public const KIND_STANDARD = 'standard';

    public const KIND_PREMIUM = 'premium';

    public const KIND_ISLAND = 'island';

    public const KIND_PAVILION = 'pavilion';

    public const KIND_OUTDOOR = 'outdoor';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_AVAILABLE,
        self::STATUS_RESERVED,
        self::STATUS_OCCUPIED,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'expo_hall_id',
        'expo_event_id',
        'code',
        'label',
        'kind',
        'size_sqm',
        'pos_x',
        'pos_y',
        'pos_w',
        'pos_h',
        'zone',
        'expo_exhibitor_id',
        'rent_amount',
        'rent_currency',
        'staff_note',
        'status',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_sqm' => 'float',
            'pos_x' => 'integer',
            'pos_y' => 'integer',
            'pos_w' => 'integer',
            'pos_h' => 'integer',
            'rent_amount' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function hall(): BelongsTo
    {
        return $this->belongsTo(ExpoHall::class, 'expo_hall_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(ExpoEvent::class, 'expo_event_id');
    }

    public function exhibitor(): BelongsTo
    {
        return $this->belongsTo(ExpoExhibitor::class, 'expo_exhibitor_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOccupied(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OCCUPIED);
    }

    /** Whether a visitor is standing at the booth the floor plan says is theirs. */
    public function isAssigned(): bool
    {
        return $this->expo_exhibitor_id !== null;
    }
}
