<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Marketplace\Models\MarketplaceListing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PointBidDispute extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_UNDER_REVIEW = 'under_review';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_UNDER_REVIEW,
        self::STATUS_RESOLVED,
        self::STATUS_DISMISSED,
    ];

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_UNDER_REVIEW,
    ];

    public const ROLE_SELLER = 'seller';

    public const ROLE_BUYER = 'buyer';

    public const RESOLUTION_REFUND_BUYER = 'refund_buyer';

    public const RESOLUTION_RELEASE_SELLER = 'release_to_seller';

    public const RESOLUTION_SPLIT = 'split';

    public const RESOLUTION_NO_FAULT = 'no_fault';

    public const RESOLUTIONS = [
        self::RESOLUTION_REFUND_BUYER,
        self::RESOLUTION_RELEASE_SELLER,
        self::RESOLUTION_SPLIT,
        self::RESOLUTION_NO_FAULT,
    ];

    public const REASONS = [
        'not_as_described',
        'not_delivered',
        'damaged',
        'counterfeit',
        'payment_not_received',
        'other',
    ];

    protected $table = 'pointbid_disputes';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'pointbid_private_transaction_id',
        'marketplace_listing_id',
        'opener_id',
        'respondent_id',
        'opener_role',
        'reason',
        'description',
        'amount_claimed',
        'status',
        'resolution',
        'resolution_note',
        'refund_amount',
        'seller_amount',
        'resolved_by',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_claimed' => 'integer',
            'refund_amount' => 'integer',
            'seller_amount' => 'integer',
            'resolved_at' => 'datetime',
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

    public function opener(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opener_id');
    }

    public function respondent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'respondent_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * @return HasMany<PointBidDisputeMessage>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(PointBidDisputeMessage::class, 'pointbid_dispute_id')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function isParty(User $user): bool
    {
        return (int) $user->id === (int) $this->opener_id || (int) $user->id === (int) $this->respondent_id;
    }

    /**
     * @return Collection<int, PointBidDisputeMessage>
     */
    public function visibleMessages(User $user): Collection
    {
        return $this->messages()
            ->when(! $user->isAdmin(), fn ($query) => $query->where('internal', false))
            ->get();
    }
}
