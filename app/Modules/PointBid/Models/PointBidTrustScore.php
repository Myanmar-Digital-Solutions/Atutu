<?php

namespace App\Modules\PointBid\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PointBidTrustScore extends Model
{
    public const NEUTRAL = 50;

    public const MIN = 0;

    public const MAX = 100;

    /**
     * Score floor per tier, best first. Both tier() and the client-facing
     * /pointbid/meta vocabulary read this list, so a band can only be moved here.
     *
     * @var list<array{value: string, min: int}>
     */
    public const TIERS = [
        ['value' => 'champion', 'min' => 90],
        ['value' => 'trusted', 'min' => 75],
        ['value' => 'reliable', 'min' => 60],
        ['value' => 'developing', 'min' => 40],
        ['value' => 'at_risk', 'min' => 0],
    ];

    protected $table = 'pointbid_trust_scores';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'deals',
        'rating_count',
        'average_rating',
        'positive_count',
        'negative_count',
        'open_disputes',
        'lost_disputes',
        'score',
        'recalculated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'deals' => 'integer',
            'rating_count' => 'integer',
            'average_rating' => 'decimal:2',
            'positive_count' => 'integer',
            'negative_count' => 'integer',
            'open_disputes' => 'integer',
            'lost_disputes' => 'integer',
            'score' => 'integer',
            'recalculated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tier(): string
    {
        foreach (self::TIERS as $tier) {
            if ($this->score >= $tier['min']) {
                return $tier['value'];
            }
        }

        return (string) self::TIERS[count(self::TIERS) - 1]['value'];
    }
}
