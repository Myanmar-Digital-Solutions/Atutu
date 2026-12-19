<?php

namespace App\Modules\Voice\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The capture settings a member last chose, so the recorder opens ready rather than
 * back on the default preset every time the tab is reloaded.
 *
 * The row stores intent, not a promise: a saved 96 kHz microphone is used when the
 * device still has one and snapped to the nearest offered rate when it does not.
 */
class VoicePreference extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'mode',
        'format',
        'sample_rate',
        'bit_rate',
        'channels',
        'device_id',
        'echo_cancellation',
        'noise_suppression',
        'auto_gain_control',
        'auto_backup',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sample_rate' => 'integer',
            'bit_rate' => 'integer',
            'channels' => 'integer',
            'echo_cancellation' => 'boolean',
            'noise_suppression' => 'boolean',
            'auto_gain_control' => 'boolean',
            'auto_backup' => 'boolean',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * A preference row is created on first read, and the columns arrive with the
     * migration's defaults rather than anything this process chose. Without the
     * refresh, the in-memory model of a brand new row has no attributes at all, and
     * the recorder would open on 0 Hz / 0 channels / every filter off for a member
     * who never touched a setting.
     */
    public static function for(User $user): self
    {
        $existing = self::query()->where('user_id', $user->id)->first();

        if ($existing instanceof self) {
            return $existing;
        }

        try {
            return self::query()->create(['user_id' => $user->id])->refresh();
        } catch (UniqueConstraintViolationException) {
            // Two tabs opening the recorder at once: the row exists by the time we
            // lose the race, so read the winner's instead of failing the request.
            return self::query()->where('user_id', $user->id)->firstOrFail();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'mode' => (string) $this->mode,
            'format' => (string) $this->format,
            'sample_rate' => (int) $this->sample_rate,
            'bit_rate' => $this->bit_rate === null ? null : (int) $this->bit_rate,
            'channels' => (int) $this->channels,
            'device_id' => $this->device_id === null ? null : (string) $this->device_id,
            'echo_cancellation' => (bool) $this->echo_cancellation,
            'noise_suppression' => (bool) $this->noise_suppression,
            'auto_gain_control' => (bool) $this->auto_gain_control,
            'auto_backup' => (bool) $this->auto_backup,
        ];
    }
}
