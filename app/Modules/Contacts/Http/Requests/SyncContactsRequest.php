<?php

namespace App\Modules\Contacts\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncContactsRequest extends FormRequest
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
            'contacts' => ['required', 'array', 'max:10000'],
            'contacts.*.name' => ['nullable', 'string', 'max:255'],
            'contacts.*.phones' => ['present', 'array', 'max:20'],
            'contacts.*.phones.*' => ['nullable', 'string', 'max:40'],
        ];
    }
}
