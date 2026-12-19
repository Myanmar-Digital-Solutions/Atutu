<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPlaylist;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Renaming a list, or opening it to the rest of the platform.
 *
 * Everything is optional because this route is a PATCH: the rename dialog sends a name and
 * the share switch sends a flag, and neither should have to resend the other. An absent key
 * means "unchanged", never "clear it" — clearing a description is done by sending an empty
 * string, which the framework's request normalization hands over as null.
 *
 * `is_public` is the only field here with consequences beyond the row: it is what makes a
 * list readable by somebody who is not the owner, and what puts it in cross-app search.
 */
class UpdateMusicPlaylistRequest extends FormRequest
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
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'cover_color' => ['sometimes', 'nullable', 'string', 'regex:/^#([0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/'],
            'kind' => ['sometimes', 'required', 'string', Rule::in(MusicPlaylist::KINDS)],
            'is_public' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'is_public.boolean' => 'The share switch is either on or off.',
            'cover_color.regex' => 'A cover colour is a hex value like #6D28D9.',
        ];
    }

    /**
     * Whether this call is the one that makes the list visible to strangers.
     */
    public function makesPublic(): bool
    {
        $playlist = $this->route('playlist');

        return $this->boolean('is_public')
            && $playlist instanceof MusicPlaylist
            && ! $playlist->isPublic();
    }
}
