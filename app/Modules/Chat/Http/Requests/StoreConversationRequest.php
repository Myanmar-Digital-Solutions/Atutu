<?php

namespace App\Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreConversationRequest extends FormRequest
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
        $group = $this->input('type') === 'group';

        return [
            'type' => ['nullable', 'string', 'in:direct,group'],
            'user_id' => [
                $group ? 'nullable' : 'required',
                'integer',
                'exists:users,id',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ((int) $value === (int) $this->user()->id) {
                        $fail('You cannot start a chat with yourself.');
                    }
                },
            ],
            'title' => [$group ? 'required' : 'nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:255'],
            'user_ids' => [$group ? 'required' : 'nullable', 'array', 'min:1', 'max:199'],
            'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_ids.required' => 'Choose at least one member for the group.',
            'title.required' => 'Give your group a name.',
        ];
    }
}
