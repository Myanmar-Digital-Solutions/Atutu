<?php

namespace App\Modules\Bookings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookingRoomType extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'booking_property_id',
        'name',
        'description',
        'max_guests',
        'beds',
        'size_sqm',
        'base_price',
        'total_units',
        'amenities',
        'images',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'max_guests' => 'integer',
            'beds' => 'integer',
            'size_sqm' => 'integer',
            'base_price' => 'integer',
            'total_units' => 'integer',
            'amenities' => 'array',
            'images' => 'array',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(BookingProperty::class, 'booking_property_id');
    }

    public function inventory(): HasMany
    {
        return $this->hasMany(BookingInventory::class);
    }

    public function stays(): HasMany
    {
        return $this->hasMany(BookingStay::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function inventoryFor(string $date): ?BookingInventory
    {
        return $this->inventory->firstWhere('date', $date);
    }
}
