<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Models;

use App\Modules\GrabIT\Support\LinkKind;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transfer, and the only place a file's bytes are counted.
 *
 * `bytes_done` is the truth the engine writes and the progress bar reads, and it
 * is the resume point: a pump that ran out of time, died, or was cancelled stops
 * where it was and continues from this number with a Range header. `stream_url`
 * is kept separately from the link's address because the sites worth grabbing
 * hand out file links that stop working within minutes, and a job that trusts a
 * stale one fails in a way the member cannot fix.
 */
class GrabitGrab extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_WORKING = 'working';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_PURGED = 'purged';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_WORKING,
        self::STATUS_WAITING,
        self::STATUS_DONE,
        self::STATUS_FAILED,
        self::STATUS_CANCELED,
        self::STATUS_PURGED,
    ];

    /** Statuses that still hold a file on disk. */
    public const LIVE_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_WORKING,
        self::STATUS_WAITING,
    ];

    public const FINISHED_STATUSES = [
        self::STATUS_DONE,
        self::STATUS_FAILED,
        self::STATUS_CANCELED,
        self::STATUS_PURGED,
    ];

    public const WAIT_RESOLVE = 'resolve';

    public const WAIT_QUOTA = 'quota';

    public const WAIT_HOST = 'host';

    public const WAIT_RETRY = 'retry';

    protected $fillable = [
        'user_id',
        'link_id',
        'kind',
        'mode',
        'format_id',
        'source_url',
        'stream_url',
        'stream_host',
        'resolved_at',
        'resolver',
        'site',
        'title',
        'quality',
        'audio_format',
        'audio_bitrate',
        'container',
        'filename',
        'disk',
        'path',
        'part_path',
        'bytes_total',
        'bytes_done',
        'progress',
        'speed_bps',
        'eta_seconds',
        'max_bytes',
        'slices',
        'priority',
        'status',
        'wait_code',
        'wait_until',
        'error_code',
        'error',
        'hint',
        'attempts',
        'meta',
        'started_at',
        'heartbeat_at',
        'finished_at',
        'expires_at',
        'purged_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'bytes_total' => 'integer',
            'bytes_done' => 'integer',
            'progress' => 'float',
            'speed_bps' => 'integer',
            'eta_seconds' => 'integer',
            'max_bytes' => 'integer',
            'slices' => 'integer',
            'priority' => 'integer',
            'attempts' => 'integer',
            'resolved_at' => 'datetime',
            'wait_until' => 'datetime',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'finished_at' => 'datetime',
            'expires_at' => 'datetime',
            'purged_at' => 'datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(GrabitLink::class, 'link_id');
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function scopeFinished(Builder $query): Builder
    {
        return $query->whereIn('status', self::FINISHED_STATUSES);
    }

    /**
     * Work the engine may start now, in the order a member expects: newest
     * first, because the paste at the top of the screen is the one they want.
     */
    public function scopeRunnable(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_QUEUED)
            ->orderByDesc('priority')
            ->orderByDesc('id');
    }

    /**
     * Rows parked until a moment has passed — a rate limit, a quota window, a
     * re-resolve that is not yet due.
     */
    public function scopeDue(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_WAITING)
            ->where(function (Builder $inner): void {
                $inner->whereNull('wait_until')->orWhere('wait_until', '<=', now());
            });
    }

    public function isActive(): bool
    {
        return in_array((string) $this->status, self::LIVE_STATUSES, true);
    }

    public function isFinished(): bool
    {
        return in_array((string) $this->status, self::FINISHED_STATUSES, true);
    }

    public function isDownloading(): bool
    {
        return $this->status === self::STATUS_WORKING;
    }

    /**
     * A working row whose heartbeat has gone quiet is not downloading: the
     * worker was killed, the box rebooted, or XAMPP lost the process.
     */
    public function isStale(): bool
    {
        if (! $this->isDownloading()) {
            return false;
        }

        $seconds = max(60, (int) config('grabit.stale_grab_seconds', 900));
        $last = $this->heartbeat_at ?? $this->updated_at;

        return $last === null || $last->lt(now()->subSeconds($seconds));
    }

    public function bytesLeft(): int
    {
        $total = (int) $this->bytes_total;

        if ($total <= 0) {
            return 0;
        }

        return max(0, $total - (int) $this->bytes_done);
    }

    /**
     * Fraction complete, unknown size included. A host that never said how long
     * the file is still has to draw something, so an active row creeps toward
     * 95% rather than sitting at zero while bytes arrive.
     */
    public function ratio(): float
    {
        $total = (int) $this->bytes_total;

        if ($total > 0) {
            return min(1.0, (float) ((int) $this->bytes_done / $total));
        }

        if (! $this->isActive()) {
            return (float) $this->progress > 0 ? 1.0 : 0.0;
        }

        return min(0.95, ((int) $this->bytes_done / 10485760) * 0.05 + 0.02);
    }

    public function statusLabel(): string
    {
        return (string) match ((string) $this->status) {
            self::STATUS_WORKING => 'Downloading',
            self::STATUS_WAITING => 'Waiting',
            self::STATUS_DONE => 'Saved',
            self::STATUS_FAILED => 'Failed',
            self::STATUS_CANCELED => 'Canceled',
            self::STATUS_PURGED => 'Removed',
            default => 'Queued',
        };
    }

    /**
     * The colour the queue badge draws with, in the tones the web shell already
     * knows: working is blue, parked is amber, saved is green, dead is red.
     */
    public function tone(): string
    {
        return (string) match ((string) $this->status) {
            self::STATUS_WORKING => 'blue',
            self::STATUS_QUEUED => 'grey',
            self::STATUS_WAITING => 'amber',
            self::STATUS_DONE => 'green',
            self::STATUS_FAILED, self::STATUS_CANCELED => 'red',
            default => 'grey',
        };
    }

    public function kindKey(): string
    {
        return LinkKind::keyOf((string) $this->source_url, (string) $this->container);
    }

    /**
     * The last moment this row may be re-resolved from, as an ISO string the
     * client can compare against its own clock.
     */
    public function streamAgeSeconds(): int
    {
        $resolved = $this->resolved_at;

        return $resolved === null ? PHP_INT_MAX : max(0, (int) now()->diffInSeconds($resolved, true));
    }

    /**
     * @param  array<string, string>  $columns
     */
    public function markFailed(array $columns): void
    {
        $this->forceFill($columns + [
            'status' => self::STATUS_FAILED,
            'finished_at' => now(),
        ])->save();
    }
}
