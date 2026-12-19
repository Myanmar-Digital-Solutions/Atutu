<?php

namespace App\Modules\MusicPlayer\Http\Resources;

use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A playlist as the library screen draws it.
 *
 * `track_count` and `duration_ms` are the server's recomputed figures, not the member's last
 * sync — that is the whole reason the columns exist, and the reason the totals in this payload
 * can never disagree with the rows in `tracks` when both are present.
 *
 * `tracks` is emitted only when the relationship was actually loaded, and null when it was
 * not. An empty array would read as "this list has no songs", which is a different statement
 * from "this was the index call" — a restore that trusted the first would clear a full list.
 *
 * `server_id` mirrors `id` for the client's own bookkeeping: the handset keeps a local integer
 * key of its own and needs a stable name for the row that came from Atutu.
 */
class MusicPlaylistResource extends JsonResource
{
    /**
     * @param  array<string, array{plays?: int, last_played_at?: string|null}>  $playStats
     */
    public function __construct(private readonly MusicPlaylist $model, private readonly array $playStats = [])
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $mine = $this->model->isOwnedBy($viewer);

        return [
            'id' => (int) $this->model->id,
            'server_id' => (int) $this->model->id,
            'name' => (string) $this->model->name,
            'description' => $this->model->description,
            'is_public' => (bool) $this->model->is_public,
            'kind' => (string) $this->model->kind,
            'cover_color' => $this->model->cover_color,
            'track_count' => (int) $this->model->track_count,
            'duration_ms' => (int) $this->model->duration_ms,
            'duration_label' => MusicPlaylist::formatDuration((int) $this->model->duration_ms),
            'summary' => $this->model->summaryLine(),
            'play_count' => (int) $this->model->play_count,
            'tracks' => $this->model->relationLoaded('tracks')
                ? $this->model->tracks->map(function (MusicPlaylistTrack $track) use ($request): array {
                    return (new MusicPlaylistTrackResource(
                        $track,
                        $track->file_key === '' ? null : ($this->playStats[$track->file_key] ?? null)
                    ))->toArray($request);
                })->values()->all()
                : null,
            'created_at' => $this->model->created_at?->toIso8601String(),
            'updated_at' => $this->model->updated_at?->toIso8601String(),
            // Only the owner is told who owns the row. A stranger reading a public list has no
            // need of an internal user id, and the list carries no author name to show them.
            'owner_id' => $mine ? (int) $this->model->user_id : null,
        ];
    }
}
