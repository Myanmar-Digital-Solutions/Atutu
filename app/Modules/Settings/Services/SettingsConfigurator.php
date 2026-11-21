<?php

namespace App\Modules\Settings\Services;

use App\Modules\Settings\Support\SettingsSchema;

class SettingsConfigurator
{
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsRepository $settings,
    ) {}

    /**
     * Apply saved settings to runtime configuration. Stored values win over
     * environment defaults; unset settings leave configuration untouched.
     */
    public function apply(): void
    {
        $values = $this->settings->all();

        if ($values === []) {
            return;
        }

        foreach ($this->schema->fields() as $key => $field) {
            $configKey = $field['config'] ?? null;

            if (! is_string($configKey) || $configKey === '' || ! array_key_exists($key, $values)) {
                continue;
            }

            $value = $this->cast($field, $values[$key]);
            $value = $this->normalize($configKey, $value);

            if (($field['null_when_empty'] ?? false) && ($value === '' || $value === null)) {
                $value = null;
            }

            config([$configKey => $value]);

            if ($configKey === 'broadcasting.connections.reverb.options.scheme') {
                config(['broadcasting.connections.reverb.options.useTLS' => $value === 'https']);
            }
        }
    }

    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'text') {
            'number' => (int) $value,
            'decimal' => (float) $value,
            'boolean' => (bool) $value,
            'json' => is_array($value) ? $value : (json_decode((string) $value, true) ?: []),
            'multiselect' => is_array($value) ? array_values($value) : [],
            'list' => $this->listValue($value),
            default => $value,
        };
    }

    /**
     * Symfony's SMTP factory only understands the "smtp" and "smtps" schemes.
     * Older admin UI versions stored "tls"/"ssl", which made every send throw
     * before connecting, so translate them at runtime.
     */
    private function normalize(string $configKey, mixed $value): mixed
    {
        if ($configKey !== 'mail.mailers.smtp.scheme' || ! is_string($value)) {
            return $value;
        }

        return match ($value) {
            'tls' => 'smtp',
            'ssl' => 'smtps',
            default => $value,
        };
    }

    /**
     * @return list<string>
     */
    private function listValue(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(
                static fn ($item) => trim((string) $item),
                $value,
            )));
        }

        $parts = preg_split('/[\r\n,]+/', (string) $value) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn ($item) => $item !== ''));
    }
}
