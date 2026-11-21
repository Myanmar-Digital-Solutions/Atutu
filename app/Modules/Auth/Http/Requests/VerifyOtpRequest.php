<?php

namespace App\Modules\Auth\Http\Requests;

use App\Modules\Shared\Support\Phone;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VerifyOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('account_type') && is_string($this->input('account_type'))) {
            $value = strtolower(trim($this->input('account_type')));
            $this->merge(['account_type' => $value === '' ? null : $value]);
        }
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
                        $fail('Enter a valid phone number.');
                    }
                },
            ],
            'code' => ['required', 'string', 'digits:6'],
            'account_type' => ['nullable', Rule::in(User::ACCOUNT_TYPES)],
            'device_name' => ['nullable', 'string', 'max:100'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'platform' => ['nullable', Rule::in(['android', 'ios', 'web'])],
            'push_token' => ['nullable', 'string', 'max:512'],
            'install_id' => ['nullable', 'string', 'max:64'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'os_version' => ['nullable', 'string', 'max:60'],
        ];
    }
}
