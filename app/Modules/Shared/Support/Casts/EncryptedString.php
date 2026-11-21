<?php

namespace App\Modules\Shared\Support\Casts;

use App\Modules\Shared\Support\EncryptedValue;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<string|null, string|null>
 */
class EncryptedString implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return EncryptedValue::decrypt($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return EncryptedValue::encrypt($value === null ? null : (string) $value);
    }
}
