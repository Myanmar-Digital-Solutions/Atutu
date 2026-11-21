<?php

namespace App\Modules\Shorts\Http\Requests;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shared\Uploads\UploadRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreShortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = max(1, (int) config('atutu.shorts.video_max_kb', 51200));
        $maxSeconds = max(1, (int) config('atutu.shorts.max_duration_seconds', 180));
        $mimes = implode(',', UploadRules::VIDEO_MIMES);
        $posterMimes = implode(',', UploadRules::IMAGE_MIMES);

        return [
            'video' => [
                'required',
                'file',
                'max:'.$maxKb,
                'mimetypes:'.$mimes,
            ],
            'poster' => ['nullable', 'file', 'max:8192', 'mimetypes:'.$posterMimes],
            'caption' => ['nullable', 'string', 'max:'.max(1, (int) config('atutu.shorts.caption_max', 500))],
            'topic' => ['nullable', 'string', 'max:60'],
            'duration_seconds' => ['nullable', 'integer', 'min:1', 'max:'.$maxSeconds],
            'width' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'height' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'visibility' => ['nullable', Rule::in(Short::VISIBILITIES)],
            'allow_comments' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('caption') && is_string($this->input('caption'))) {
            $this->merge(['caption' => trim($this->input('caption'))]);
        }

        if ($this->has('topic') && is_string($this->input('topic'))) {
            $this->merge(['topic' => trim($this->input('topic'))]);
        }
    }
}
