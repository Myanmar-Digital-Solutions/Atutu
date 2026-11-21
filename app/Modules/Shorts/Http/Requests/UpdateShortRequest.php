<?php

namespace App\Modules\Shorts\Http\Requests;

use App\Modules\Shorts\Models\Short;
use App\Modules\Shared\Uploads\UploadRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateShortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The video itself is immutable once published; edits cover the words and
     * the audience, so a creator cannot swap the file under an accumulating
     * like and view count.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'caption' => ['nullable', 'string', 'max:'.max(1, (int) config('atutu.shorts.caption_max', 500))],
            'topic' => ['nullable', 'string', 'max:60'],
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
