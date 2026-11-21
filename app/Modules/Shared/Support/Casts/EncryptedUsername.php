<?php

namespace App\Modules\Shared\Support\Casts;

use Illuminate\Database\Eloquent\Model;

class EncryptedUsername extends EncryptedString
{
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strtolower(ltrim(trim((string) $value), '@'));

        return parent::set($model, $key, $value, $attributes);
    }
}
