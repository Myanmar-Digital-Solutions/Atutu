<?php

namespace App\Modules\Calls\Http\Requests;

use App\Modules\Calls\Support\CallPath;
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
            'type' => ['required', 'string', Rule::in(['offer', 'answer', 'ice', 'path'])],
            'to_user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'payload' => ['required', 'array'],
            'payload.sdp' => ['required_if:type,offer,answer', 'string', 'max:20000'],
            'payload.candidate' => ['required_if:type,ice', 'array'],

            // What the client can see about its own side: which interface WebRTC bound to, and
            // which candidate pair getStats() selected once media flowed. Both only ever feed a
            // hashed label on the server (see CallPath), and a client that says nothing is left
            // unknown rather than guessed.
            'payload.network_type' => ['nullable', 'string', Rule::in(CallPath::IFACES)],
            'payload.pair_type' => ['nullable', 'string', Rule::in(CallPath::PAIRS)],
        ];
    }
}
