<?php

namespace App\Modules\Auth\Http\Requests;

use App\Modules\Shared\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

class RequestOtpRequest extends FormRequest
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
        return [
            'phone' => [
                'required',
                'string',
                'max:40',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (! is_string($value) || ! Phone::isValid($value)) {
                        $fail('Enter a valid phone number, e.g. 09 123 456 789 or +959123456789.');
                    }
                },
            ],
        ];
    }
}
