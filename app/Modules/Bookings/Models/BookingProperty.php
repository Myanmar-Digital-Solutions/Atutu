<?php

namespace App\Modules\Bookings\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookingProperty extends Model
{
    public const TYPE_HOTEL = 'hotel';

    public const TYPE_GUESTHOUSE = 'guesthouse';

    public const TYPE_HOMESTAY = 'homestay';

    public const TYPE_APARTMENT = 'apartment';

    public const TYPE_VILLA = 'villa';

    public const TYPE_HOSTEL = 'hostel';

    public const TYPE_RESORT = 'resort';

    public const TYPES = [
        self::TYPE_HOTEL,
        self::TYPE_GUESTHOUSE,
        self::TYPE_HOMESTAY,
        self::TYPE_APARTMENT,
        self::TYPE_VILLA,
        self::TYPE_HOSTEL,
        self::TYPE_RESORT,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_SUSPENDED,
        self::STATUS_ARCHIVED,
    ];

    public const POLICY_FLEXIBLE = 'flexible';

    public const POLICY_MODERATE = 'moderate';

    public const POLICY_STRICT = 'strict';

    public const POLICY_NON_REFUNDABLE = 'non_refundable';

    public const POLICIES = [
        self::POLICY_FLEXIBLE,
        self::POLICY_MODERATE,
        self::POLICY_STRICT,
        self::POLICY_NON_REFUNDABLE,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'slug',
        'name',
        'type',
        'description',
        'address',
        'city',
        'area',
        'latitude',
        'longitude',
        'amenities',
        'images',
        'cover_image_url',
        'check_in_time',
        'check_out_time',
        'cancellation_policy',
        'cancellation_free_hours',
        'cancellation_refund_bps',
        'rating_avg',
        'reviews_count',
        'min_price',
        'currency',
        'provider_user_id',
        'status',
        'is_featured',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amenities' => 'array',
            'images' => 'array',
            'latitude' => 'float',
            'longitude' => 'float',
            'cancellation_free_hours' => 'integer',
            'cancellation_refund_bps' => 'integer',
            'rating_avg' => 'float',
            'reviews_count' => 'integer',
            'min_price' => 'integer',
            'provider_user_id' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function roomTypes(): HasMany
    {
        return $this->hasMany(BookingRoomType::class);
    }

    public function stays(): HasMany
    {
        return $this->hasMany(BookingStay::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(BookingStayReview::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_user_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * @return array{free_hours: int, refund_bps: int}
     */
    public function cancellationTerms(): array
    {
        $policy = (string) $this->cancellation_policy;

        if ($this->cancellation_free_hours !== null) {
            return [
                'free_hours' => (int) $this->cancellation_free_hours,
                'refund_bps' => (int) $this->cancellation_refund_bps,
            ];
        }

        $configured = (array) config('atutu.bookings.cancellation.'.$policy, []);

        return [
            'free_hours' => (int) ($configured['free_hours'] ?? 0),
            'refund_bps' => (int) ($configured['refund_bps'] ?? 0),
        ];
    }

    public function refreshRating(): void
    {
        $summary = $this->reviews()
            ->selectRaw('COUNT(*) as total, AVG(rating) as average')
            ->first();

        $this->forceFill([
            'reviews_count' => (int) ($summary->total ?? 0),
            'rating_avg' => round((float) ($summary->average ?? 0), 2),
        ])->save();
    }
}
