<?php

namespace App\Modules\Trade\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradeReview extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'reviewer_user_id',
        'reviewer_org_id',
        'reviewee_org_id',
        'rating',
        'quality_rating',
        'communication_rating',
        'shipping_rating',
        'service_rating',
        'body',
        'reply_body',
        'replied_by',
        'replied_at',
        'is_hidden',
        'hidden_reason',
        'hidden_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'quality_rating' => 'integer',
            'communication_rating' => 'integer',
            'shipping_rating' => 'integer',
            'service_rating' => 'integer',
            'replied_at' => 'datetime',
            'is_hidden' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(TradeOrder::class, 'order_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function reviewerOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'reviewer_org_id');
    }

    public function revieweeOrg(): BelongsTo
    {
        return $this->belongsTo(TradeOrganization::class, 'reviewee_org_id');
    }

    public function replier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
