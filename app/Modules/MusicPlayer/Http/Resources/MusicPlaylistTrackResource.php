<?php

namespace App\Modules\MusicPlayer\Http\Resources;

use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of a playlist, in the shape the player's track model parses.
 *
 * `file_key` leads and `id` is absent from the track body because the row's primary key
 * means nothing to the handset — it cannot open a database row. The key is what re-links the
 * entry to a file on the phone after a re-scan, and the client matches on it alone.
 *
 * Fields this deployment genuinely does not have are returned as null rather than as zeros:
 * `path`, `folder`, `bitrate`, `year` come from the device's own scan, so a restored list
 * shows them empty until the phone reads the tags again. `album_artist`, `genre`, `year`,
 * `track_number` and friends live in `meta`, which is whatever the member's tags held at the
 * time — passed through untouched so nothing is invented and nothing is quietly dropped.
 *
 * `play_count` and `last_played_at` are filled only when the listener's own ledger was read
 * for this view. When it was not, they are null: "the server did not look" is a different
 * fact from "you never played this", and the second one would overwrite the phone's own true
 * count with a lie.
 */
class MusicPlaylistTrackResource extends JsonResource
{
    /**
     * @param  array{plays?: int, last_played_at?: string|null}|null  $stats
     */
    public function __construct(private readonly MusicPlaylistTrack $model, private readonly ?array $stats = null)
    {
        parent::__construct($model);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $meta = is_array($this->model->meta) ? $this->model->meta : [];

        return [
            'id' => (int) $this->model->id,
            'position' => (int) $this->model->position,
            'file_key' => (string) $this->model->file_key,
            'title' => (string) $this->model->title,
            'artist' => $this->model->artist,
            'album' => $this->model->album,
            'album_artist' => $this->nullableText($meta, 'album_artist'),
            'genre' => $this->nullableText($meta, 'genre'),
            'display_name' => $this->nullableText($meta, 'display_name'),
            'uri' => $this->model->uri,
            'path' => null,
            'folder' => null,
            'folder_name' => null,
            'duration_ms' => (int) $this->model->duration_ms,
            'bitrate' => isset($meta['bitrate']) && is_numeric($meta['bitrate']) ? (int) $meta['bitrate'] : null,
            'year' => isset($meta['year']) && is_numeric($meta['year']) ? (int) $meta['year'] : null,
            'track_number' => isset($meta['track_number']) && is_numeric($meta['track_number']) ? (int) $meta['track_number'] : null,
            'source' => (string) $this->model->source,
            'last_played_at' => $this->stats === null ? null : ($this->stats['last_played_at'] ?? null),
            'play_count' => $this->stats === null ? null : (int) ($this->stats['plays'] ?? 0),
            'added_at' => $this->model->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function nullableText(array $meta, string $key): ?string
    {
        $value = $meta[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
