<?php

namespace App\Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMessageRequest extends FormRequest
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
        $maxLength = max(100, (int) config('atutu.conversations.message_max_length', 4096));

        return [
            'body' => ['required', 'string', 'max:'.$maxLength],
            'client_id' => ['nullable', 'string', 'max:64'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
