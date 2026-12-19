<?php

namespace App\Modules\Voice\Http\Requests;

use App\Modules\Shared\Uploads\UploadRules;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Support\VoicePresets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validating a capture on its way into the library.
 *
 * The numbers here are ranges rather than the preset grid on purpose: a client that has
 * never seen this deployment's presets should still be able to save, and
 * {@see VoicePresets::snap()} brings an odd value onto the grid. What is refused outright
 * is anything that would put an unusable file on the disk — a non-audio upload, a
 * twelve-hour take, or a waveform envelope large enough to slow the library down.
 */
class StoreVoiceRecordingRequest extends FormRequest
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
        $markLimit = max(1, (int) config('atutu.voice.mark_limit', 64));
        $tagLimit = max(1, (int) config('atutu.voice.tag_limit', 40));

        return [
            // `file` on its own skips an absent field, which would reach the library as a
            // null and surface as a 500 where the member needs to be told the upload is missing.
            'file' => array_merge(['required'], UploadRules::audio(max(64, (int) config('atutu.voice.max_kb', 204800)))),
            'title' => ['nullable', 'string', 'max:180'],
            'mode' => ['nullable', 'string', Rule::in(VoicePresets::MODES)],
            'format' => ['nullable', 'string', Rule::in(VoicePresets::FORMATS)],
            // What the encoder reported, kept for the library's own explanation of a file.
            'mime' => ['nullable', 'string', 'max:60'],
            'codec' => ['nullable', 'string', 'max:40'],
            'sample_rate' => ['nullable', 'integer', 'between:8000,192000'],
            // Kilobits per second, matching the preset grid. A wav carries none.
            'bit_rate' => ['nullable', 'integer', 'between:8,512'],
            'channels' => ['nullable', 'integer', 'in:1,2'],
            'duration_ms' => ['nullable', 'integer', 'between:0,43200000'],
            'peaks' => ['nullable', 'array', 'max:1024'],
            'peaks.*' => ['numeric', 'between:0,1'],
            'is_favorite' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'source' => ['nullable', 'string', Rule::in(VoiceRecording::SOURCES)],
            'device' => ['nullable', 'array'],
            'device.mic' => ['nullable', 'string', 'max:180'],
            'device.engine' => ['nullable', 'string', 'max:60'],
            'device.os' => ['nullable', 'string', 'max:60'],
            'tags' => ['nullable', 'array', 'max:'.$tagLimit],
            'tags.*' => ['string', 'max:40'],
            'marks' => ['nullable', 'array', 'max:'.$markLimit],
            'marks.*.position_ms' => ['required', 'integer', 'between:0,43200000'],
            'marks.*.label' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimetypes' => 'That file is not audio this recorder can keep.',
            'file.max' => 'That recording is too large for one save. Trim it, or record in a smaller mode.',
        ];
    }
}
