<?php

namespace App\Modules\Mate\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One layer of an avatar: a hair, a face, an outfit, a frame, an aura.
 *
 * An item is a drawing recipe, not an image file. `traits` carries the colours and paths a
 * client paints, so the same hat is identical on Android, on the web shell and in a room seat
 * without shipping art through a release, and an operator can add one by inserting a row.
 */
class MateAvatarItem extends Model
{
    /** Paint order. A client iterates this list and draws whatever the member owns. */
    public const LAYERS = ['background', 'face', 'hair', 'eyes', 'outfit', 'aura', 'frame'];

    public const RARITIES = ['common', 'rare', 'epic', 'legendary'];

    protected $table = 'mate_avatar_items';

    protected $fillable = [
        'code',
        'kind',
        'name',
        'name_myanmar',
        'diamonds',
        'rarity',
        'vip_only',
        'is_active',
        'sort',
        'traits',
    ];

    protected function casts(): array
    {
        return [
            'traits' => 'array',
            'diamonds' => 'integer',
            'vip_only' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function ownership(): HasOne
    {
        return $this->hasOne(MateAvatarOwned::class, 'item_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(bool $owned = false): array
    {
        return [
            'id' => (int) $this->id,
            'code' => $this->code,
            'kind' => $this->kind,
            'name' => $this->name,
            'name_myanmar' => $this->name_myanmar,
            'rarity' => $this->rarity,
            'diamonds' => (int) $this->diamonds,
            'vip_only' => (bool) $this->vip_only,
            'traits' => (array) ($this->traits ?? []),
            'is_owned' => $owned,
        ];
    }

    /**
     * The free starting kit, granted the moment a profile exists.
     *
     * Without a default layer per kind, a new member's avatar renders as an empty circle, and
     * the first thing they learn about Mate is that it looks broken.
     *
     * @return list<array<string, mixed>>
     */
    public static function starterCodes(): array
    {
        return self::query()->where('is_active', true)->where('diamonds', 0)->pluck('code')->all();
    }
}
