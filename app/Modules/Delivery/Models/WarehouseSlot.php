<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WarehouseSlot extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'courier_partner_id',
        'starts_at',
        'ends_at',
        'capacity',
        'booked',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
            'booked' => 'integer',
        ];
    }

    public function courierPartner(): BelongsTo
    {
        return $this->belongsTo(CourierPartner::class);
    }

    public function remaining(): int
    {
        return max(0, $this->capacity - $this->booked);
    }

    public function isFull(): bool
    {
        return $this->remaining() <= 0;
    }
}
