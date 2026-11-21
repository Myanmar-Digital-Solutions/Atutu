<?php

namespace App\Modules\MiniApps\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One declared mini-app-to-mini-app connection and whether it is switched on.
 *
 * The manifest decides which connections exist; this table lets an operator pause
 * a single edge (for example shop -> wallet while a provider is degraded) without
 * a deploy.
 */
class MiniAppConnection extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'consumer_slug',
        'provider_slug',
        'capability',
        'status',
        'note',
        'paused_at',
        'paused_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'paused_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isActive(): bool
    {
        return (string) $this->status === self::STATUS_ACTIVE;
    }
}
