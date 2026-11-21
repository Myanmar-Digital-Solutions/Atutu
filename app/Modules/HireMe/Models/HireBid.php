<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Jobs\Models\JobTeam;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HireBid extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_REJECTED,
        self::STATUS_WITHDRAWN,
        self::STATUS_EXPIRED,
    ];

    public const SOURCE_REQUEST_FEED = 'request_feed';

    public const SOURCE_CHAT = 'chat';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'service_request_id',
        'hire_profile_id',
        'professional_id',
        'team_id',
        'amount',
        'currency',
        'eta_minutes',
        'message',
        'status',
        'source',
        'conversation_id',
        'withdrawn_at',
        'rejected_reason',
        'expires_at',
        'responded_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'eta_minutes' => 'integer',
            'withdrawn_at' => 'datetime',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class);
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(HireProfile::class, 'hire_profile_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
