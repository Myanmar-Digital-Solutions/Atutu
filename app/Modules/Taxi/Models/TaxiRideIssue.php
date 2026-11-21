<?php

namespace App\Modules\Taxi\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxiRideIssue extends Model
{
    public const TYPE_LOST_ITEM = 'lost_item';

    public const TYPE_SAFETY = 'safety';

    public const TYPE_FARE = 'fare';

    public const TYPE_DRIVER = 'driver';

    public const TYPE_ROUTE = 'route';

    public const TYPE_OTHER = 'other';

    public const TYPES = [
        self::TYPE_LOST_ITEM,
        self::TYPE_SAFETY,
        self::TYPE_FARE,
        self::TYPE_DRIVER,
        self::TYPE_ROUTE,
        self::TYPE_OTHER,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_IN_REVIEW,
        self::STATUS_RESOLVED,
        self::STATUS_REJECTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ride_id',
        'user_id',
        'type',
        'subject',
        'description',
        'status',
        'resolution',
        'resolved_by',
        'resolved_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(TaxiRide::class, 'ride_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
