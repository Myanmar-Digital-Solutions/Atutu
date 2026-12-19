<?php

namespace App\Modules\Mate\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The fact that a member owns an avatar item.
 *
 * Kept as its own row rather than a json list on the profile because ownership has to be
 * provable after a refund, a ban, or a cosmetic retirement, and a json array cannot be indexed
 * when support asks who bought the winter coat.
 */
class MateAvatarOwned extends Model
{
    public const SOURCES = ['purchase', 'grant', 'vip', 'gift'];

    protected $table = 'mate_avatar_owned';

    protected $fillable = ['user_id', 'item_id', 'source', 'wallet_entry_id'];

    protected function casts(): array
    {
        return [
            'wallet_entry_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(MateAvatarItem::class, 'item_id');
    }
}
