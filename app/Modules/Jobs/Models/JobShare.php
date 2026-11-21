<?php

namespace App\Modules\Jobs\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class JobShare extends Model
{
    public const CHANNEL_LINK = 'link';

    public const CHANNEL_CHAT = 'chat';

    public const CHANNEL_TEAM = 'team';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_OTHER = 'other';

    public const CHANNELS = [
        self::CHANNEL_LINK,
        self::CHANNEL_CHAT,
        self::CHANNEL_TEAM,
        self::CHANNEL_SMS,
        self::CHANNEL_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'job_posting_id',
        'user_id',
        'team_id',
        'channel',
        'note',
        'clicks_count',
        'applications_count',
        'hires_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'clicks_count' => 'integer',
            'applications_count' => 'integer',
            'hires_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $share): void {
            $share->uuid ??= (string) Str::ulid();
        });
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class, 'job_posting_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(JobTeam::class, 'team_id');
    }

    public function rewards(): HasMany
    {
        return $this->hasMany(JobShareReward::class, 'job_share_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class, 'job_share_id');
    }

    public function shareUrl(): string
    {
        $template = (string) config(
            'atutu.jobs.referral.share_url',
            '{app_url}/j/{token}',
        );

        return str_replace(
            ['{app_url}', '{token}', '{job_id}'],
            [rtrim((string) config('app.url'), '/'), $this->uuid, (string) $this->job_posting_id],
            $template,
        );
    }
}
