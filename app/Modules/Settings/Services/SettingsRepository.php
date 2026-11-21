<?php

namespace App\Modules\Settings\Services;

use App\Modules\Settings\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SettingsRepository
{
    public const CACHE_KEY = 'atutu.settings.values';

    private const ENCRYPTED_PREFIX = 'enc:v1:';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $memo = null;

    /**
     * @return array<string, mixed> Stored key ({group}.{field}) to decoded value.
     */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        try {
            $values = Cache::rememberForever(self::CACHE_KEY, function (): array {
                if (! Schema::hasTable('settings')) {
                    throw new \RuntimeException('The settings table is not available yet.');
                }

                return Setting::query()
                    ->get(['key', 'value'])
                    ->mapWithKeys(fn (Setting $setting) => [
                        $setting->key => $this->decode($setting->value),
                    ])
                    ->all();
            });
        } catch (Throwable) {
            return $this->memo = [];
        }

        return $this->memo = is_array($values) ? $values : [];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $values = $this->all();

        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function setMany(array $values, ?string $group = null): void
    {
        if ($values === []) {
            return;
        }

        DB::transaction(function () use ($values, $group): void {
            foreach ($values as $key => $value) {
                Setting::query()->updateOrCreate(
                    ['key' => $key],
                    [
                        'group' => $group ?? $this->groupFromKey($key),
                        'value' => $this->encode($value),
                    ],
                );
            }
        });

        $this->flush();
    }

    public function forget(string $key): void
    {
        Setting::query()->where('key', $key)->delete();

        $this->flush();
    }

    public function flush(): void
    {
        $this->memo = null;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // Cache may not be available during installation; the next write flushes it again.
        }
    }

    public static function encryptSecret(string $value): string
    {
        return self::ENCRYPTED_PREFIX.Crypt::encryptString($value);
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null';
    }

    private function decode(?string $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $decoded = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $value;
        }

        if (is_string($decoded) && str_starts_with($decoded, self::ENCRYPTED_PREFIX)) {
            try {
                return Crypt::decryptString(substr($decoded, strlen(self::ENCRYPTED_PREFIX)));
            } catch (Throwable) {
                return null;
            }
        }

        return $decoded;
    }

    private function groupFromKey(string $key): string
    {
        $position = strpos($key, '.');

        return $position === false ? 'general' : substr($key, 0, $position);
    }
}
