<?php

namespace App\Modules\HireMe\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HireReview extends Model
{
    public const ROLE_CUSTOMER = 'customer';

    public const ROLE_PROFESSIONAL = 'professional';

    public const ROLES = [self::ROLE_CUSTOMER, self::ROLE_PROFESSIONAL];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'service_request_id',
        'invoice_id',
        'session_id',
        'customer_id',
        'professional_id',
        'reviewer_role',
        'rating',
        'comment',
        'tags',
        'dimensions',
        'is_public',
        'professional_reply',
        'replied_at',
        'hidden_at',
        'hidden_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'tags' => 'array',
            'dimensions' => 'array',
            'is_public' => 'boolean',
            'replied_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    public function serviceRequest(): BelongsTo
    {
        return $this->belongsTo(HireServiceRequest::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(HireInvoice::class, 'invoice_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(HireJobSession::class, 'session_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }

    public function hiddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_by');
    }

    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->whereNull('hidden_at');
    }

    public function scopeHidden(Builder $query): Builder
    {
        return $query->whereNotNull('hidden_at');
    }
}
