<?php

namespace App\Modules\Voice\Http\Requests;

use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Voice\Support\VoicePresets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A trim, sent back as the cut audio plus the selection that made it.
 *
 * The selection travels with the bytes so the library can show "kept 3:10–18:40" and,
 * more usefully, so the member can widen the cut later from the original. The client
 * did the decoding; the server only checks the numbers describe a real slice.
 */
class TrimVoiceRecordingRequest extends FormRequest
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
            'file' => array_merge(['required'], UploadRules::audio(max(64, (int) config('atutu.voice.max_kb', 204800)))),
            'mime' => ['nullable', 'string', 'max:60'],
            'format' => ['nullable', 'string', Rule::in(VoicePresets::FORMATS)],
            'start_ms' => ['required', 'integer', 'min:0'],
            'end_ms' => ['required', 'integer', 'gt:start_ms', 'max:43200000'],
            'duration_ms' => ['nullable', 'integer', 'between:1,43200000'],
            'fade_ms' => ['nullable', 'integer', 'between:0,5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'end_ms.gt' => 'The end of a trim has to come after its start.',
        ];
    }
}
