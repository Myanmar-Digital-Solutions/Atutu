<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeTenderEvaluation extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'tender_id',
        'bid_id',
        'committee_user_id',
        'technical_score',
        'financial_score',
        'comments',
        'conflict_declared',
        'submitted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'technical_score' => 'float',
            'financial_score' => 'float',
            'conflict_declared' => 'boolean',
            'submitted_at' => 'datetime',
        ];
    }

    public function tender(): BelongsTo
    {
        return $this->belongsTo(TradeTender::class, 'tender_id');
    }

    public function bid(): BelongsTo
    {
        return $this->belongsTo(TradeTenderBid::class, 'bid_id');
    }

    public function committeeMember(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committee_user_id');
    }
}
