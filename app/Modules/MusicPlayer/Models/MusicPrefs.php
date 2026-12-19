<?php

namespace App\Modules\MusicPlayer\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member's playback settings, mirrored so a second handset opens where they left off.
 *
 * The row is keyed by member rather than by device on purpose. The equalizer gains belong
 * to the ear, not to the phone: a member who switches headsets and handsets wants the same
 * curve, and the device-specific parts (which output the curve was measured against) stay
 * on the handset where they belong.
 *
 * Every column is nullable except the flags. A null is the honest answer to "what did you
 * choose?" for someone who never opened the screen — the app shows its own default instead
 * of the server claiming a preference nobody set.
 *
 * `volume` is stored in thousandths (0..1000) because the client sends a double and a float
 * column would give us rounding to argue about; nothing in this module divides it by 1000
 * except {@see self::volumeUnit()} on the way out.
 */
class MusicPrefs extends Model
{
    public const REPEAT_OFF = 'off';

    public const REPEAT_ALL = 'all';

    public const REPEAT_ONE = 'one';

    /**
     * Mirrors RepeatMode in the Flutter domain layer.
     *
     * @var list<string>
     */
    public const REPEAT_MODES = [
        self::REPEAT_OFF,
        self::REPEAT_ALL,
        self::REPEAT_ONE,
    ];

    /** The client's default curve is five bands; the hardware may offer up to ten. */
    public const MAX_EQ_BANDS = 10;

    /**
     * android.media.audiofx.Equalizer.getBandLevelRange() is expressed in millibel
     * and answers ±1500 (±15 dB) on practically every handset. Held any looser, a
     * client that confused decibels with millibel would store a curve the unit then
     * silently clamps, so the member's saved setting would not be the one they hear.
     */
    public const MAX_GAIN_MILLIBEL = 1500;

    public const MIN_GAIN_MILLIBEL = -self::MAX_GAIN_MILLIBEL;

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'equalizer',
        'volume',
        'repeat_mode',
        'shuffle',
        'sleep_minutes',
        'crossfade_seconds',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'equalizer' => 'array',
            'volume' => 'integer',
            'shuffle' => 'boolean',
            'sleep_minutes' => 'integer',
            'crossfade_seconds' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The member's row, created empty on first read so a GET and a PUT cannot disagree.
     */
    public static function for(User $user): self
    {
        return self::query()->firstOrCreate(['user_id' => $user->id]);
    }

    /**
     * @param  int<0,1000>|null  $unit  Volume as the client sends it, 0..1, in thousandths.
     */
    public static function volumeFromUnit(?int $milliUnit): ?int
    {
        return $milliUnit === null ? null : max(0, min(1000, $milliUnit));
    }

    /**
     * Volume back out as thousandths of unity, or null when the member never set one.
     */
    public function volumeUnit(): ?float
    {
        return $this->volume === null ? null : round(((int) $this->volume) / 1000, 3);
    }

    /**
     * The shape the player parses. Keys match PlaybackPrefs.fromJson exactly, and a
     * preference nobody chose is emitted as null rather than as a guess.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'repeat_mode' => $this->repeat_mode === null ? null : (string) $this->repeat_mode,
            'shuffle' => (bool) $this->shuffle,
            'volume' => $this->volumeUnit(),
            'sleep_minutes' => $this->sleep_minutes === null ? null : (int) $this->sleep_minutes,
            'crossfade_seconds' => $this->crossfade_seconds === null ? null : (int) $this->crossfade_seconds,
            'equalizer' => $this->equalizer,
        ];
    }
}
