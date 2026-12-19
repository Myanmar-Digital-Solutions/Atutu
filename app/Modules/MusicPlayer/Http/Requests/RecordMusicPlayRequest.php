<?php

namespace App\Modules\MusicPlayer\Http\Requests;

use App\Modules\MusicPlayer\Models\MusicPlay;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One listen the member's phone reported.
 *
 * This is the module's only write that arrives from the background — the player fires it when
 * a track ends or is skipped — so the rules are deliberately permissive about what is missing
 * and strict about what cannot be true. A title is required because a history row that names
 * nothing is worthless; a duration is not, because a stream may never have declared one.
 *
 * `played_ms` is bounded by a day rather than by `duration_ms` here because a record can
 * legitimately arrive with a stale duration, and the clamp that actually protects the totals
 * happens in the service, where both numbers are in one place. Refusing the whole report at
 * the door would lose the listen; clamping it keeps the truth and drops the exaggeration.
 *
 * `played_at` may be sent, and that is the point: a phone that was offline for two days syncs
 * a history with real dates on it, and stamping everything with the arrival time would turn
 * "what did I listen to last week" into a lie.
 */
class RecordMusicPlayRequest extends FormRequest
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
            'title' => ['required', 'string', 'min:1', 'max:200'],
            'artist' => ['nullable', 'string', 'max:200'],
            'album' => ['nullable', 'string', 'max:200'],
            'file_key' => ['nullable', 'string', 'max:64'],
            'duration_ms' => ['nullable', 'integer', 'between:0,86400000'],
            'played_ms' => ['nullable', 'integer', 'between:0,86400000'],
            'completed' => ['nullable', 'boolean'],
            'source' => ['nullable', 'string', Rule::in(MusicPlay::SOURCES)],
            'device_id' => ['nullable', 'string', 'max:64'],
            'playlist_id' => ['nullable', 'integer', 'min:1'],
            'played_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'A played track needs a title, or the history has nothing to show.',
        ];
    }
}
