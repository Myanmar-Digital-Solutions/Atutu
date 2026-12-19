<?php

namespace App\Modules\MusicPlayer\Http\Resources;

use App\Modules\MusicPlayer\Models\MusicPlay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One entry in the listening ledger, flattened.
 *
 * The client reads a play as one record rather than as a track with a few fields bolted on,
 * which is also how the row is stored: the title and artist were copied in at the moment of
 * listening, so the history still says what the member saw that day even after the file is
 * renamed or the playlist deleted.
 *
 * `played_ms` and `duration_ms` are the clamped pair the service settled on, so a progress bar
 * built from them cannot exceed the track. `day` is the label the history header shows,
 * computed from the same instant as `played_at` so a list grouped by it never straddles two
 * headings.
 */
class MusicPlayResource extends JsonResource
{
    public function __construct(private readonly MusicPlay $model)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $playedAt = $this->model->played_at;

        return [
            'id' => (int) $this->model->id,
            'title' => (string) $this->model->title,
            'artist' => $this->model->artist,
            'album' => $this->model->album,
            'file_key' => $this->model->file_key,
            'duration_ms' => (int) $this->model->duration_ms,
            'played_ms' => (int) $this->model->played_ms,
            'progress' => $this->model->progressRatio(),
            'completed' => (bool) $this->model->completed,
            'source' => (string) $this->model->source,
            'playlist_id' => $this->model->playlist_id === null ? null : (int) $this->model->playlist_id,
            'device_id' => $this->model->device_id,
            'played_at' => $playedAt?->toIso8601String(),
            'day' => $playedAt === null ? null : $this->day($playedAt),
        ];
    }

    /**
     * The three words a member wants on a history heading, and nothing else.
     */
    private function day(\DateTimeInterface $at): string
    {
        $day = Carbon::instance($at)->startOfDay();
        $today = Carbon::today();

        return match (true) {
            $day->eq($today) => 'today',
            $day->eq($today->copy()->subDay()) => 'yesterday',
            $day->gt($today->copy()->subDays(7)) => $day->format('l'),
            default => $day->format('j M'),
        };
    }
}
