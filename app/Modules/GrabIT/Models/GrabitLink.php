<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Models;

use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\GrabIT\Support\Uris;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A link a member pasted, and everything the platform learned about it.
 *
 * This row is the record; `grabit_grabs` is the work. Keeping them apart is what
 * lets a member look at one paste and start it three times in three qualities,
 * and what lets a retry re-resolve without losing the title somebody chose. A
 * link is unique per member, not globally — two people pasting the same post are
 * two people with two different rights to keep a copy.
 */
class GrabitLink extends Model
{
    public const STATUS_RESOLVING = 'resolving';

    public const STATUS_READY = 'ready';

    public const STATUS_ERROR = 'error';

    public const STATUS_QUEUED = 'queued';

    public const STATUSES = [
        self::STATUS_RESOLVING,
        self::STATUS_READY,
        self::STATUS_ERROR,
        self::STATUS_QUEUED,
    ];

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_SEARCH = 'search';

    public const SOURCE_CHAT = 'chat';

    protected $fillable = [
        'user_id',
        'url',
        'url_hash',
        'final_url',
        'host',
        'resolver',
        'kind',
        'site',
        'title',
        'uploader',
        'duration_seconds',
        'view_count',
        'published_at',
        'description',
        'is_live',
        'thumbnail_path',
        'thumbnail_url',
        'thumbnail_token',
        'file_name',
        'file_ext',
        'file_bytes',
        'meta',
        'status',
        'error_code',
        'error',
        'hint',
        'attempts',
        'source',
        'resolved_at',
        'queued_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'is_live' => 'boolean',
            'published_at' => 'date',
            'duration_seconds' => 'integer',
            'view_count' => 'integer',
            'file_bytes' => 'integer',
            'attempts' => 'integer',
            'resolved_at' => 'datetime',
            'queued_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function grabs(): HasMany
    {
        return $this->hasMany(GrabitGrab::class, 'link_id');
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Rows a resolve left unfinished: a worker died, or a member closed the app
     * while the page was still being read.
     */
    public function scopeStuck(Builder $query, int $seconds): Builder
    {
        return $query
            ->where('status', self::STATUS_RESOLVING)
            ->where('updated_at', '<', now()->subSeconds($seconds));
    }

    public static function hashOf(string $url): string
    {
        return md5(strtolower($url));
    }

    public function kindKey(): string
    {
        return LinkKind::keyOfStored((string) $this->url, (string) $this->file_ext);
    }

    /**
     * @return array{key: string, en: string, my: string}
     */
    public function kind(): array
    {
        return LinkKind::get($this->kindKey());
    }

    public function isLiveStream(): bool
    {
        return (bool) $this->is_live;
    }

    public function thumbnailRef(): string
    {
        // The re-served copy wins when there is one: the CDN that gave us the
        // frame usually refuses a request that arrives from somebody else's page.
        if ($this->thumbnail_path !== null && $this->thumbnail_path !== '') {
            return '/api/v1/grabit/thumb/'.$this->thumbnail_token;
        }

        return (string) $this->thumbnail_url;
    }

    /**
     * The address a retry should re-read — the page the member pasted, not the
     * expiring file address a resolver found last time.
     */
    public function retryUrl(): string
    {
        return (string) ($this->final_url !== null && $this->final_url !== '' ? $this->final_url : $this->url);
    }

    public function markError(string $code, string $message, string $hint = ''): void
    {
        $this->forceFill([
            'status' => self::STATUS_ERROR,
            'error_code' => mb_substr($code, 0, 32),
            'error' => mb_substr($message, 0, 191),
            'hint' => $hint === '' ? null : mb_substr($hint, 0, 191),
            'attempts' => (int) $this->attempts + 1,
        ])->save();
    }

    public function markReady(?string $token = null): void
    {
        $this->forceFill([
            'status' => self::STATUS_READY,
            'error_code' => null,
            'error' => null,
            'hint' => null,
            'resolved_at' => now(),
            'thumbnail_token' => $token ?? $this->thumbnail_token,
        ])->save();
    }

    /**
     * A display line for a row that has no title: the file it is called, or the
     * host it came from.
     */
    public function displayTitle(): string
    {
        $title = trim((string) $this->title);

        if ($title !== '') {
            return $title;
        }

        $name = Uris::safeName((string) ($this->file_name ?: ''), '');

        return $name !== '' ? $name : (string) ($this->host ?: 'Link');
    }
}
