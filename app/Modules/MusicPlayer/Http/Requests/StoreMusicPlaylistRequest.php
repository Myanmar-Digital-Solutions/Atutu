<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new list, and optionally the tracks that go in it.
 *
 * Creating a list and filling it in one call matters here: the member is syncing a library
 * built offline, and a half-written list left behind by a dropped second request would look
 * like a bug in their player. So `tracks` rides along when the client has them.
 *
 * The name cap is the column's own — 120 characters is what the library row can hold, and a
 * longer name would be truncated without anyone being told. `cover_color` is checked as a
 * real hex string rather than a free-form label because the player paints it directly, and a
 * malformed value would render as a black tile instead of failing loudly.
 */
class StoreMusicPlaylistRequest extends FormRequest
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
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'cover_color' => ['nullable', 'string', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'],
            'kind' => ['nullable', 'string', Rule::in(MusicPlaylist::KINDS)],
            'is_public' => ['nullable', 'boolean'],
            'tracks' => ['nullable', 'array', 'max:200'],
            'tracks.*.file_key' => ['required', 'string', 'min:1', 'max:64'],
            'tracks.*.title' => ['required', 'string', 'min:1', 'max:200'],
            'tracks.*.artist' => ['nullable', 'string', 'max:200'],
            'tracks.*.album' => ['nullable', 'string', 'max:200'],
            'tracks.*.uri' => ['nullable', 'string', 'max:2048'],
            // A day is the ceiling: anything longer is a corrupt tag or a stream with no
            // declared length, and neither belongs in a total the member reads as minutes.
            'tracks.*.duration_ms' => ['nullable', 'integer', 'between:0,86400000'],
            'tracks.*.source' => ['nullable', 'string', Rule::in(MusicPlaylistTrack::SOURCES)],
            'tracks.*.meta' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the list a name so you can find it again.',
            'cover_color.regex' => 'A cover colour is a hex value like #6D28D9.',
        ];
    }
}
