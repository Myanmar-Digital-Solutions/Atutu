<?php

namespace App\Modules\Delivery\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryStop extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ARRIVED = 'arrived';

    public const STATUS_DEPARTED = 'departed';

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_ARRIVED => 'Arrived',
        self::STATUS_DEPARTED => 'Departed',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'delivery_id',
        'position',
        'name',
        'phone',
        'address',
        'lat',
        'lng',
        'notes',
        'status',
        'arrived_at',
        'departed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'lat' => 'float',
            'lng' => 'float',
            'arrived_at' => 'datetime',
            'departed_at' => 'datetime',
        ];
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function isDeparted(): bool
    {
        return $this->status === self::STATUS_DEPARTED;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst($this->status);
    }
}
