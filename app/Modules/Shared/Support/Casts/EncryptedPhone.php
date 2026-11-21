<?php

namespace App\Modules\Shared\Support\Casts;

use App\Modules\Shared\Support\Phone;
use Illuminate\Database\Eloquent\Model;

class EncryptedPhone extends EncryptedString
{
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;
        $normalized = Phone::normalize($value);

        return parent::set($model, $key, $normalized !== '' ? $normalized : $value, $attributes);
    }
}
