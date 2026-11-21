<?php

namespace App\Modules\Calls\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SignalCallRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(['offer', 'answer', 'ice'])],
            'to_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'payload' => ['required', 'array'],
            'payload.sdp' => ['required_if:type,offer,answer', 'string', 'max:20000'],
            'payload.candidate' => ['required_if:type,ice', 'array'],
        ];
    }
}
