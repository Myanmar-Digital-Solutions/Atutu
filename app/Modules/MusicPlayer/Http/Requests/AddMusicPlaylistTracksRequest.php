<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tracks being added to a list the member already has.
 *
 * The payload is the phone's own library rows, so the fields are the ones the scanner can
 * actually read off MediaStore. `file_key` is required and non-empty because it is the only
 * thing that lets a re-send be recognised as the same song rather than a second copy of it.
 *
 * Two hundred tracks per call is a deliberate cap on one request, not on a list: the whole
 * list holds up to {@see MusicPlaylistTrack::MAX_TRACKS}, and a sync that arrives in pages
 * is a sync that finishes on a bad connection.
 */
class AddMusicPlaylistTracksRequest extends FormRequest
{
    /** @var int */
    public const BATCH_LIMIT = 200;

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
            'tracks' => ['required', 'array', 'min:1', 'max:'.self::BATCH_LIMIT],
            'tracks.*.file_key' => ['required', 'string', 'min:1', 'max:64'],
            'tracks.*.title' => ['required', 'string', 'min:1', 'max:200'],
            'tracks.*.artist' => ['nullable', 'string', 'max:200'],
            'tracks.*.album' => ['nullable', 'string', 'max:200'],
            'tracks.*.uri' => ['nullable', 'string', 'max:2048'],
            'tracks.*.duration_ms' => ['nullable', 'integer', 'between:0,86400000'],
            'tracks.*.source' => ['nullable', 'string', Rule::in(MusicPlaylistTrack::SOURCES)],
            'tracks.*.meta' => ['nullable', 'array'],
            // An insert point is allowed but bounded: a position past the end of the list
            // would leave a run of empty slots that the player cannot render.
            'position' => ['nullable', 'integer', 'between:1,'.MusicPlaylistTrack::MAX_TRACKS],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tracks.required' => 'Nothing to add — send the tracks you want in this list.',
        ];
    }
}
