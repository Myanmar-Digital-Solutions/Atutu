<?php

namespace App\Modules\Mate\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A gift someone can send, and what it costs.
 *
 * The catalogue is data, not code, so an operator can retire a rose before Valentine's and add
 * a fireworks without a release. `code` is what a send and a client animation both name, which
 * is why a retired gift keeps its row: the sends reference it.
 */
class MateGift extends Model
{
    protected $table = 'mate_gifts';

    protected $fillable = [
        'code',
        'name',
        'name_myanmar',
        'icon',
        'diamonds',
        'vip_only',
        'is_active',
        'sort',
    ];

    protected function casts(): array
    {
        return [
            'diamonds' => 'integer',
            'vip_only' => 'boolean',
            'is_active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    public function sends(): HasMany
    {
        return $this->hasMany(MateGiftSend::class, 'gift_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toClient(): array
    {
        return [
            'id' => (int) $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'name_myanmar' => $this->name_myanmar,
            'icon' => $this->icon,
            'diamonds' => (int) $this->diamonds,
            'vip_only' => (bool) $this->vip_only,
        ];
    }
}
