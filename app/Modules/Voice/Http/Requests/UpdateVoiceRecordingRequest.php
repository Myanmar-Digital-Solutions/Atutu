<?php

namespace App\Modules\Voice\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Renaming, starring, annotating, filing or re-marking a recording that already exists.
 */
class UpdateVoiceRecordingRequest extends FormRequest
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
            'title' => ['sometimes', 'string', 'max:180'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_favorite' => ['sometimes', 'boolean'],
            'tags' => ['sometimes', 'array', 'max:'.$tagLimit],
            'tags.*' => ['string', 'max:40'],
            'marks' => ['sometimes', 'array', 'max:'.$markLimit],
            'marks.*.position_ms' => ['required', 'integer', 'between:0,43200000'],
            'marks.*.label' => ['sometimes', 'nullable', 'string', 'max:120'],
        ];
    }
}
