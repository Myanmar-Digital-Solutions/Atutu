<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeTenderClarification extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'tender_id',
        'asked_by_user_id',
        'asked_by_org_id',
        'question',
        'answer',
        'answered_by',
        'answered_at',
        'is_public',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'is_public' => 'boolean',
        ];
    }

    public function tender(): BelongsTo
    {
        return $this->belongsTo(TradeTender::class, 'tender_id');
    }

    public function askedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by_user_id');
    }

    public function askedByOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'asked_by_org_id');
    }

    public function answerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'answered_by');
    }
}
