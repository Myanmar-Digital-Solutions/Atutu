<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The order a member now sees, sent as the complete list.
 *
 * A drag handle produces "this track is at index 3 now", which is why each row carries an
 * explicit position rather than an index in the array — a client that sends a page, or a
 * subset it reordered, cannot be told apart from one that sent the whole list by looking at
 * the array order alone. Duplicate ids and duplicate slots are refused here rather than
 * repaired server-side, because two tracks claiming one slot means the member's gesture was
 * lost, and silently picking a winner would rewrite their list in a way they did not ask for.
 *
 * Whether the rows really are the whole list is the service's job — it is the only place that
 * knows what the list currently holds.
 */
class ReorderMusicPlaylistRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tracks' => ['required', 'array', 'min:1', 'max:'.MusicPlaylistTrack::MAX_TRACKS],
            'tracks.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'tracks.*.position' => ['required', 'integer', 'between:1,'.MusicPlaylistTrack::MAX_TRACKS, 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tracks.*.id.distinct' => 'A track appears twice in the new order.',
            'tracks.*.position.distinct' => 'Two tracks are being placed in the same slot.',
        ];
    }

    /**
     * The intended order, lowest slot first, as a plain list of track ids.
     *
     * @return list<int>
     */
    public function orderedIds(): array
    {
        $rows = $this->input('tracks', []);

        usort($rows, static fn (array $a, array $b): int => (int) $a['position'] <=> (int) $b['position']);

        return array_values(array_map(static fn (array $row): int => (int) $row['id'], $rows));
    }
}
