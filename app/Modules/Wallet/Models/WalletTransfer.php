<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Chat\Models\Conversation;
use App\Modules\Chat\Models\Message;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransfer extends Model
{
    public const KIND_TRANSFER = 'transfer';

    public const KIND_QR = 'qr';

    public const KIND_INSTANT = 'instant';

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_RETURNED = 'returned';

    public const STATUS_EXPIRED = 'expired';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'kind',
        'sender_id',
        'recipient_id',
        'amount',
        'fee',
        'note',
        'status',
        'conversation_id',
        'message_id',
        'accepted_at',
        'returned_at',
        'expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'fee' => 'integer',
            'accepted_at' => 'datetime',
            'returned_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Waiting for recipient',
            self::STATUS_ACCEPTED => 'Completed',
            self::STATUS_RETURNED => 'Returned',
            self::STATUS_EXPIRED => 'Expired',
            default => ucfirst((string) $this->status),
        };
    }
}
