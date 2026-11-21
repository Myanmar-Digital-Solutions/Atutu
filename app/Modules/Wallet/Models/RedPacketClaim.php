<?php

namespace App\Modules\Wallet\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RedPacketClaim extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'red_packet_id',
        'user_id',
        'amount',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
        ];
    }

    public function redPacket(): BelongsTo
    {
        return $this->belongsTo(RedPacket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
