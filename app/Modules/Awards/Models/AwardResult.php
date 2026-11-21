<?php

namespace App\Modules\Awards\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AwardResult extends Model
{
    public const STATUS_SEALED = 'sealed';

    public const STATUS_REVEALED = 'revealed';

    public const STATUSES = [
        self::STATUS_SEALED,
        self::STATUS_REVEALED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'award_edition_id',
        'award_category_id',
        'award_nominee_id',
        'award_round_id',
        'placement',
        'votes_total',
        'jury_score',
        'final_score',
        'is_winner',
        'status',
        'sealed_by',
        'revealed_by',
        'revealed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'placement' => 'integer',
            'votes_total' => 'integer',
            'jury_score' => 'decimal:2',
            'final_score' => 'decimal:2',
            'is_winner' => 'boolean',
            'revealed_at' => 'datetime',
        ];
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(AwardEdition::class, 'award_edition_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AwardCategory::class, 'award_category_id');
    }

    public function nominee(): BelongsTo
    {
        return $this->belongsTo(AwardNominee::class, 'award_nominee_id');
    }

    public function round(): BelongsTo
    {
        return $this->belongsTo(AwardRound::class, 'award_round_id');
    }

    public function sealer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sealed_by');
    }

    public function revealer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revealed_by');
    }

    public function scopeRevealed(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_REVEALED);
    }

    public function isRevealed(): bool
    {
        return $this->status === self::STATUS_REVEALED;
    }
}
