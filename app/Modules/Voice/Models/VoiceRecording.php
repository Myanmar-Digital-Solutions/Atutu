<?php

namespace App\Modules\Voice\Models;

use App\Modules\Users\Models\User;
use App\Modules\Voice\Support\VoicePresets;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One recording in a member's library.
 *
 * The row describes the capture, not the file: the preset and the negotiated rate are
 * kept because they are the two things a member cannot read back off a `.webm` six
 * months later, and because "why is this one so much bigger" is a question the library
 * should be able to answer.
 *
 * `path` is the bytes as recorded and is never rewritten. A trim lands in `edit_path`
 * beside it, so the cut stays reversible; `effective*()` are what the player and the
 * quota read.
 */
class VoiceRecording extends Model
{
    use SoftDeletes;

    public const SOURCE_MIC = 'mic';

    public const SOURCE_FILE = 'file';

    public const SOURCES = [self::SOURCE_MIC, self::SOURCE_FILE];

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'title',
        'mode',
        'format',
        'mime',
        'codec',
        'sample_rate',
        'bit_rate',
        'channels',
        'duration_ms',
        'size_bytes',
        'disk',
        'path',
        'peaks',
        'is_favorite',
        'note',
        'source',
        'device',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'peaks' => 'array',
            'edit' => 'array',
            'device' => 'array',
            'is_favorite' => 'boolean',
            'sample_rate' => 'integer',
            'bit_rate' => 'integer',
            'channels' => 'integer',
            'duration_ms' => 'integer',
            'size_bytes' => 'integer',
            'edit_bytes' => 'integer',
            'edit_duration_ms' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(VoiceMark::class, 'recording_id')->orderBy('position_ms');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(VoiceTag::class, 'voice_recording_tag', 'recording_id', 'tag_id');
    }

    public function scopeFor(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    public function scopeFavorite(Builder $query): Builder
    {
        return $query->where('is_favorite', true);
    }

    /**
     * Title, body and tag names, since a member searching their own voice memos is
     * trying to recall what they said and who it was about.
     */
    public function scopeSearched(Builder $query, string $term): Builder
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($term)).'%';

        return $query->where(function (Builder $inner) use ($like): void {
            $inner->where('title', 'like', $like)
                ->orWhere('note', 'like', $like)
                ->orWhereHas('tags', fn (Builder $tags): Builder => $tags->where('name', 'like', $like));
        });
    }

    public function hasEdit(): bool
    {
        return filled($this->edit_path);
    }

    /** The bytes the player should open: the trim when there is one, else the recording. */
    public function effectivePath(): string
    {
        return $this->hasEdit() ? (string) $this->edit_path : (string) $this->path;
    }

    public function effectiveMime(): string
    {
        return $this->hasEdit()
            ? (string) ($this->edit_mime ?: $this->mime)
            : (string) $this->mime;
    }

    public function effectiveDurationMs(): int
    {
        return $this->hasEdit() && (int) $this->edit_duration_ms > 0
            ? (int) $this->edit_duration_ms
            : (int) $this->duration_ms;
    }

    /**
     * Everything the member's quota is carrying: both the original and its trim. The
     * cut version is not a replacement, so counting only it would let a library of
     * heavily trimmed recordings grow without ever hitting the ceiling.
     */
    public function heldBytes(): int
    {
        return (int) $this->size_bytes + (int) $this->edit_bytes;
    }

    public function seconds(): int
    {
        return (int) intdiv($this->effectiveDurationMs(), 1000);
    }

    /**
     * Bit depth is implied for PCM rather than stored: a wav written by this client is
     * always 16-bit, so the rate and channel count already state the file's size.
     */
    public function bytesPerSecond(): int
    {
        return VoicePresets::bytesPerSecond(
            (string) $this->format,
            max(8000, (int) $this->sample_rate),
            $this->bit_rate === null ? null : (int) $this->bit_rate,
            max(1, (int) $this->channels),
        );
    }
}
