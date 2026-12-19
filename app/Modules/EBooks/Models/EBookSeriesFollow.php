<?php

namespace App\Modules\EBooks\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reader who wants the next chapter without searching for it. Kept apart from Shop's
 * shelves because a shelf is a place a member puts a book and a follow is a promise the
 * series makes back — it carries the last episode they saw so the update feed can say
 * "3 new chapters" instead of redrawing a list.
 */
class EBookSeriesFollow extends Model
{
    protected $table = 'ebook_series_follows';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'series_id',
        'last_episode_id',
        'muted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_episode_id' => 'integer',
            'muted' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(EBookSeries::class, 'series_id');
    }

    public function lastEpisode(): BelongsTo
    {
        return $this->belongsTo(EBookEpisode::class, 'last_episode_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return [
            'series_id' => (int) $this->series_id,
            'last_episode_id' => $this->last_episode_id === null ? null : (int) $this->last_episode_id,
            'muted' => (bool) $this->muted,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
