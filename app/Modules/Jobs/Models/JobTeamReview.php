<?php

namespace App\Modules\Jobs\Models;

use App\Modules\HireMe\Models\HireInvoice;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An employer's review of a crew after a completed engagement. The team row
 * keeps cached aggregates so discovery can sort by rating without a join.
 */
class JobTeamReview extends Model
{
    public const STATUS_PUBLISHED = 'published';

    public const STATUS_HIDDEN = 'hidden';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'team_id',
        'engagement_id',
        'job_posting_id',
        'invoice_id',
        'author_id',
        'rating',
        'work_quality',
        'timeliness',
        'communication',
        'comment',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'work_quality' => 'integer',
            'timeliness' => 'integer',
            'communication' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $review): void {
            $review->uuid ??= (string) Str::ulid();
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function engagement(): BelongsTo
    {
        return $this->belongsTo(JobTeamEngagement::class, 'engagement_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(HireInvoice::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
