<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeShipment extends Model
{
    public const MODE_SEA = 'sea';

    public const MODE_AIR = 'air';

    public const MODE_LAND = 'land';

    public const MODE_RAIL = 'rail';

    public const MODE_COURIER = 'courier';

    public const MODES = [self::MODE_SEA, self::MODE_AIR, self::MODE_LAND, self::MODE_RAIL, self::MODE_COURIER];

    public const STATUS_BOOKED = 'booked';

    public const STATUS_IN_TRANSIT = 'in_transit';

    public const STATUS_ARRIVED = 'arrived';

    public const STATUS_CUSTOMS = 'customs';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_EXCEPTION = 'exception';

    public const STATUSES = [
        self::STATUS_BOOKED,
        self::STATUS_IN_TRANSIT,
        self::STATUS_ARRIVED,
        self::STATUS_CUSTOMS,
        self::STATUS_DELIVERED,
        self::STATUS_EXCEPTION,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'carrier',
        'mode',
        'tracking_number',
        'booking_no',
        'container_no',
        'port_of_loading',
        'port_of_discharge',
        'etd',
        'eta',
        'actual_departure_at',
        'actual_arrival_at',
        'status',
        'exception_note',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'etd' => 'datetime',
            'eta' => 'datetime',
            'actual_departure_at' => 'datetime',
            'actual_arrival_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
