<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiningTable extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'dining_venue_id',
        'name',
        'capacity',
        'area',
        'is_active',
        'position',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(DiningVenue::class, 'dining_venue_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(DiningReservation::class);
    }
}
