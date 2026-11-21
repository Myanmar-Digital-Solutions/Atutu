<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RedPacket extends Model
{
    public const TYPE_LUCKY = 'lucky';

    public const TYPE_EQUAL = 'equal';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FINISHED = 'finished';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'share_code',
        'sender_id',
        'conversation_id',
        'message_id',
        'type',
        'total_amount',
        'total_count',
        'remaining_amount',
        'remaining_count',
        'greeting',
        'status',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_amount' => 'integer',
            'total_count' => 'integer',
            'remaining_amount' => 'integer',
            'remaining_count' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function claims(): HasMany
    {
        return $this->hasMany(RedPacketClaim::class);
    }

    public function isShared(): bool
    {
        return $this->conversation_id === null;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
