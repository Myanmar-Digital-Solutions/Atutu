<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidReview extends Model
{
    public const ROLE_SELLER = 'seller';

    public const ROLE_BUYER = 'buyer';

    public const ROLES = [
        self::ROLE_SELLER,
        self::ROLE_BUYER,
    ];

    public const VISIBILITY_PUBLISHED = 'published';

    public const VISIBILITY_HIDDEN = 'hidden';

    public const VISIBILITIES = [
        self::VISIBILITY_PUBLISHED,
        self::VISIBILITY_HIDDEN,
    ];

    public const MIN_RATING = 1;

    public const MAX_RATING = 5;

    public const POSITIVE_FROM = 4;

    public const NEGATIVE_UP_TO = 2;

    protected $table = 'pointbid_reviews';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_private_transaction_id',
        'marketplace_listing_id',
        'reviewer_id',
        'reviewee_id',
        'reviewer_role',
        'rating',
        'comment',
        'visibility',
        'hidden_by',
        'hidden_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'hidden_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PointBidPrivateTransaction::class, 'pointbid_private_transaction_id');
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(MarketplaceListing::class, 'marketplace_listing_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function reviewee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewee_id');
    }

    public function isPublished(): bool
    {
        return $this->visibility === self::VISIBILITY_PUBLISHED;
    }

    public function isPositive(): bool
    {
        return (int) $this->rating >= self::POSITIVE_FROM;
    }

    public function isNegative(): bool
    {
        return (int) $this->rating <= self::NEGATIVE_UP_TO;
    }

    public function isOpenTo(User $user): bool
    {
        return (int) $user->id === (int) $this->reviewer_id;
    }
}
