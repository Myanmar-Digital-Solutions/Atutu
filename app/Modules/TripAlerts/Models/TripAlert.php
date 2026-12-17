<?php

namespace App\Modules\TripAlerts\Models;

use App\Modules\Taxi\Models\TaxiRide;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TripAlert extends Model
{
    public const TRANSPORT_TAXI = 'taxi';

    public const TRANSPORT_BUS = 'bus';

    public const TRANSPORT_OTHER = 'other';

    public const TRANSPORTS = [
        self::TRANSPORT_TAXI,
        self::TRANSPORT_BUS,
        self::TRANSPORT_OTHER,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARRIVED = 'arrived';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const CONTEXT_TRAVEL = 'travel';

    public const CONTEXT_HIRE = 'hire';

    public const CONTEXT_DINING = 'dining';

    public const CONTEXT_MARKET = 'market';

    public const CONTEXT_DELIVERY = 'delivery';

    public const CONTEXT_CINEMA = 'cinema';

    public const CONTEXT_EVENT = 'event';

    public const CONTEXT_STAY = 'stay';

    public const CONTEXTS = [
        self::CONTEXT_TRAVEL,
        self::CONTEXT_HIRE,
        self::CONTEXT_DINING,
        self::CONTEXT_MARKET,
        self::CONTEXT_DELIVERY,
        self::CONTEXT_CINEMA,
        self::CONTEXT_EVENT,
        self::CONTEXT_STAY,
    ];

    public const AUDIENCE_CUSTOMER = 'customer';

    public const AUDIENCE_PROVIDER = 'provider';

    public const AUDIENCES = [
        self::AUDIENCE_CUSTOMER,
        self::AUDIENCE_PROVIDER,
    ];

    public const KIND_ARRIVAL = 'arrival';

    public const KIND_APPROACH = 'approach';

    public const KIND_NEARBY = 'nearby';

    public const KINDS = [
        self::KIND_ARRIVAL,
        self::KIND_APPROACH,
        self::KIND_NEARBY,
    ];

    /**
     * Which side of the booking is expected to travel towards the recorded
     * destination: the alert's owner (a guest walking to a venue) or the
     * counterparty (a professional or courier travelling to the customer).
     */
    public const MOVER_SELF = 'self';

    public const MOVER_COUNTERPARTY = 'counterparty';

    public const MOVERS = [
        self::MOVER_SELF,
        self::MOVER_COUNTERPARTY,
    ];

    public const SOURCE_TAXI_RIDE = 'taxi_ride';

    public const SOURCE_HIRE_REQUEST = 'hire_request';

    public const SOURCE_DINING_RESERVATION = 'dining_reservation';

    public const SOURCE_MARKET_REDEMPTION = 'market_redemption';

    public const SOURCE_DELIVERY = 'delivery';

    public const SOURCE_CINEMA_ORDER = 'cinema_order';

    public const SOURCE_EVENT_TICKET_ORDER = 'event_ticket_order';

    public const SOURCE_STAY = 'stay';

    public const SOURCE_TYPES = [
        self::SOURCE_TAXI_RIDE,
        self::SOURCE_HIRE_REQUEST,
        self::SOURCE_DINING_RESERVATION,
        self::SOURCE_MARKET_REDEMPTION,
        self::SOURCE_DELIVERY,
        self::SOURCE_CINEMA_ORDER,
        self::SOURCE_EVENT_TICKET_ORDER,
        self::SOURCE_STAY,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'ride_id',
        'transport',
        'context',
        'audience',
        'kind',
        'mover',
        'source_type',
        'source_id',
        'counterparty_user_id',
        'title',
        'destination_label',
        'destination_lat',
        'destination_lng',
        'radius_m',
        'lead_m',
        'status',
        'approach_notified_at',
        'arrived_at',
        'cancelled_at',
        'expires_at',
        'last_distance_m',
        'last_observed_at',
        'metadata',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'destination_lat' => 'float',
            'destination_lng' => 'float',
            'source_id' => 'integer',
            'counterparty_user_id' => 'integer',
            'radius_m' => 'integer',
            'lead_m' => 'integer',
            'approach_notified_at' => 'datetime',
            'arrived_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_distance_m' => 'integer',
            'last_observed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ride(): BelongsTo
    {
        return $this->belongsTo(TaxiRide::class, 'ride_id');
    }

    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(User::class, 'counterparty_user_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForContext(Builder $query, string $context): Builder
    {
        return $query->where('context', $context);
    }

    public function scopeForAudience(Builder $query, string $audience): Builder
    {
        return $query->where('audience', $audience);
    }

    public function scopeForSource(Builder $query, string $sourceType, int $sourceId): Builder
    {
        return $query->where('source_type', $sourceType)->where('source_id', $sourceId);
    }

    public function isCustomerAudience(): bool
    {
        return $this->audience === self::AUDIENCE_CUSTOMER;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
