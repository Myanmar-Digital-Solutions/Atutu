<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Diamonds that left one member and landed on another.
 *
 * The price is copied onto the row instead of read from the catalogue, because a gift's cost is
 * a fact about the past. If a rose goes from 20 to 50 diamonds, the refund path and the
 * receiver's earnings list must still agree about what was actually paid.
 */
class MateGiftSend extends Model
{
    protected $table = 'mate_gift_sends';

    protected $fillable = [
        'gift_id',
        'sender_user_id',
        'receiver_user_id',
        'diamonds',
        'message',
        'is_combo',
        'room_id',
        'post_id',
        'match_id',
        'wallet_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'diamonds' => 'integer',
            'is_combo' => 'boolean',
        ];
    }

    public function gift(): BelongsTo
    {
        return $this->belongsTo(MateGift::class, 'gift_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function senderProfile(): BelongsTo
    {
        return $this->belongsTo(MateProfile::class, 'sender_user_id', 'user_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'receiver_user_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(MateRoom::class, 'room_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(?int $viewerId = null): array
    {
        $this->loadMissing(['gift:id,code,name,icon', 'senderProfile:id,user_id,handle']);
        $anonymous = $viewerId !== null && (int) $this->sender_user_id !== $viewerId;

        return [
            'id' => (int) $this->id,
            'gift' => $this->gift?->code,
            'gift_name' => $this->gift?->name,
            'icon' => $this->gift?->icon,
            'diamonds' => (int) $this->diamonds,
            'from' => $anonymous ? null : ($this->senderProfile?->handle ?? 'someone'),
            'message' => $this->message,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
