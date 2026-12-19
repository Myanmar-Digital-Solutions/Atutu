<?php

namespace App\Modules\Voice\Http\Requests;

use App\Modules\Voice\Support\VoicePresets;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Saving the capture settings a member wants waiting for them next time.
 *
 * Every field is `sometimes` because the recorder sheet saves whatever was touched: a
 * member who only flips noise suppression should not have to resend rates they never
 * changed, and a half-sent sheet must not silently reset the rest.
 */
class SaveVoicePreferencesRequest extends FormRequest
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
            'mode' => ['sometimes', 'string', Rule::in(VoicePresets::MODES)],
            'format' => ['sometimes', 'string', Rule::in(VoicePresets::FORMATS)],
            'sample_rate' => ['sometimes', 'integer', 'between:8000,192000'],
            'bit_rate' => ['sometimes', 'nullable', 'integer', 'between:8,512'],
            'channels' => ['sometimes', 'integer', 'in:1,2'],
            'device_id' => ['sometimes', 'nullable', 'string', 'max:180'],
            'echo_cancellation' => ['sometimes', 'boolean'],
            'noise_suppression' => ['sometimes', 'boolean'],
            'auto_gain_control' => ['sometimes', 'boolean'],
            'auto_backup' => ['sometimes', 'boolean'],
        ];
    }
}
