<?php

namespace App\Modules\Users\Http\Requests;

use App\Modules\Shared\Support\BlindIndex;
use App\Modules\Users\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('username') && is_string($this->input('username'))) {
            $username = strtolower(ltrim(trim($this->input('username')), '@'));
            $this->merge(['username' => $username === '' ? null : $username]);
        }

        if ($this->has('name') && is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }

        foreach (['about', 'location', 'website'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = trim($this->input($field));
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }

        if ($this->has('gender') && $this->input('gender') === '') {
            $this->merge(['gender' => null]);
        }

        if ($this->has('account_type') && is_string($this->input('account_type'))) {
            $value = strtolower(trim($this->input('account_type')));
            $this->merge(['account_type' => $value === '' ? User::ACCOUNT_TYPE_NORMAL : $value]);
        }

        if ($this->has('date_of_birth') && $this->input('date_of_birth') === '') {
            $this->merge(['date_of_birth' => null]);
        }

        foreach (['country_code'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $value = strtoupper(trim($this->input($field)));
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }

        if ($this->has('city_id') && $this->input('city_id') === '') {
            $this->merge(['city_id' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $privacy = [User::PRIVACY_EVERYONE, User::PRIVACY_CONTACTS, User::PRIVACY_NOBODY];

        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:60'],
            'username' => [
                'sometimes',
                'nullable',
                'string',
                'min:3',
                'max:30',
                'regex:/^[a-z0-9_]+$/',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null) {
                        return;
                    }

                    $index = BlindIndex::username((string) $value);

                    if ($index !== null && User::query()
                        ->where('username_index', $index)
                        ->whereKeyNot($this->user()->id)
                        ->exists()) {
                        $fail('The username has already been taken.');
                    }
                },
            ],
            'about' => ['sometimes', 'nullable', 'string', 'max:160'],
            'account_type' => ['sometimes', 'required', Rule::in(User::ACCOUNT_TYPES)],
            'date_of_birth' => [
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
                'before:today',
                'after_or_equal:1900-01-01',
            ],
            'gender' => ['sometimes', 'nullable', Rule::in(User::GENDERS)],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'country_code' => [
                'sometimes',
                'nullable',
                'string',
                'size:2',
                Rule::exists('countries', 'code')->where('is_active', true),
            ],
            'city_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('cities', 'id')->where('is_active', true),
            ],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'discoverable' => ['sometimes', 'boolean'],
            'message_privacy' => ['sometimes', Rule::in($privacy)],
            'call_privacy' => ['sometimes', Rule::in($privacy)],
            'ringtone_style' => ['sometimes', Rule::in(User::RINGTONES)],
            'caller_identity' => ['sometimes', Rule::in(User::CALLER_IDENTITIES)],
            'last_seen_visibility' => ['sometimes', Rule::in($privacy)],
            'profile_photo_visibility' => ['sometimes', Rule::in($privacy)],
            'location_privacy' => ['sometimes', Rule::in($privacy)],
            'moments_visible_days' => ['sometimes', 'integer', Rule::in(User::MOMENTS_VISIBLE_WINDOWS)],
            'read_receipts' => ['sometimes', 'boolean'],
            'push_notifications' => ['sometimes', 'boolean'],
            'push_previews' => ['sometimes', 'boolean'],
        ];
    }
}
