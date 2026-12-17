<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How this member likes downloads arranged, one row per account.
 *
 * These are the reference app's own settings screen, kept at the values the
 * Flutter client ships with so a person who used it recognises the numbers. They
 * are preferences, not permissions: the platform's caps in `config/grabit.php`
 * are enforced separately and always win, because a member asking for twelve
 * connections is not a reason to let one account take a shared line.
 */
class GrabitPref extends Model
{
    protected $table = 'grabit_prefs';

    public const QUALITIES = ['best', '2160', '1440', '1080', '720', '480', '360', 'audio'];

    public const AUDIO_FORMATS = ['m4a'];

    public const AUDIO_BITRATES = ['128', '192', '256', '320'];

    protected $fillable = [
        'user_id',
        'folder_label',
        'max_concurrent',
        'slices',
        'default_quality',
        'default_audio_format',
        'default_audio_bitrate',
        'notify_done',
        'notify_failed',
        'notify_queued',
    ];

    protected function casts(): array
    {
        return [
            'max_concurrent' => 'integer',
            'slices' => 'integer',
            'notify_done' => 'boolean',
            'notify_failed' => 'boolean',
            'notify_queued' => 'boolean',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function for(User|int $user): self
    {
        $userId = is_int($user) ? $user : (int) $user->getKey();

        return self::query()->firstOrCreate(
            ['user_id' => $userId],
            self::defaultsFor($userId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaultsFor(int $userId): array
    {
        return [
            'folder_label' => 'My downloads',
            'max_concurrent' => max(1, min(6, (int) config('grabit.quota.active_jobs', 3))),
            'slices' => max(1, min(
                (int) config('grabit.parallel.max_slices', 12),
                (int) config('grabit.parallel.default_slices', 4),
            )),
            'default_quality' => 'best',
            'default_audio_format' => 'm4a',
            'default_audio_bitrate' => '192',
            'notify_done' => true,
            'notify_failed' => true,
            'notify_queued' => false,
        ];
    }

    /**
     * Connections this member may actually have: what they asked for, but never
     * more than the platform allows a single file to use.
     */
    public function slicesAllowed(): int
    {
        return max(1, min((int) $this->slices, (int) config('grabit.parallel.max_slices', 12)));
    }

    public function concurrentAllowed(): int
    {
        return max(1, min((int) $this->max_concurrent, (int) config('grabit.quota.active_jobs', 3)));
    }

    /**
     * The payload the settings screen edits, and the engine reads.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'folderLabel' => (string) $this->folder_label,
            'maxConcurrent' => $this->concurrentAllowed(),
            'slices' => $this->slicesAllowed(),
            'defaultQuality' => (string) $this->default_quality,
            'defaultAudioFormat' => (string) $this->default_audio_format,
            'defaultAudioBitrate' => (string) $this->default_audio_bitrate,
            'notifyDone' => (bool) $this->notify_done,
            'notifyFailed' => (bool) $this->notify_failed,
            'notifyQueued' => (bool) $this->notify_queued,
            'connectionPresets' => [1, 2, 3, 4, 6, 8, 12],
            'concurrentPresets' => [1, 2, 3, 4, 6],
            'qualityPresets' => self::QUALITIES,
            'audioFormats' => self::AUDIO_FORMATS,
            'audioBitrates' => self::AUDIO_BITRATES,
            'limits' => [
                'maxFileMb' => (int) round((int) config('grabit.limits.max_file_bytes', 536870912) / 1048576),
                'retentionDays' => (int) config('grabit.retention_days', 7),
                'dailyJobs' => (int) config('grabit.quota.daily_jobs', 60),
                'monthlyGb' => (int) round((int) config('grabit.quota.monthly_bytes', 21474836480) / 1073741824),
            ],
            'folderPickerAvailable' => false,
        ];
    }

    /**
     * A folder label is a name the member typed for a place Atutu cannot see:
     * their browser saves into it, so the label is for their eyes only.
     */
    public function folderHint(): string
    {
        return trim((string) $this->folder_label) === '' ? 'My downloads' : (string) $this->folder_label;
    }
}
