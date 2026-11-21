<?php

namespace App\Modules\Settings\Support;

use DateTimeZone;

class SettingsSchema
{
    private const LOCALES = [
        'en' => 'English',
        'my' => 'Burmese',
        'th' => 'Thai',
        'zh' => 'Chinese',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'hi' => 'Hindi',
        'id' => 'Indonesian',
        'ms' => 'Malay',
        'vi' => 'Vietnamese',
        'fr' => 'French',
        'de' => 'German',
        'es' => 'Spanish',
        'pt' => 'Portuguese',
        'ru' => 'Russian',
        'ar' => 'Arabic',
        'tr' => 'Turkish',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function groups(): array
    {
        $groups = config('settings.groups', []);

        return is_array($groups) ? $groups : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function group(string $slug): ?array
    {
        return $this->groups()[$slug] ?? null;
    }

    public function exists(string $slug): bool
    {
        return $this->group($slug) !== null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function fieldsFor(string $slug): array
    {
        $group = $this->group($slug);

        if ($group === null) {
            return [];
        }

        $fields = [];

        foreach ($group['sections'] ?? [] as $section) {
            foreach ($section['fields'] ?? [] as $key => $field) {
                $fields[$key] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, array<string, mixed>> Stored key ({group}.{field}) to field definition.
     */
    public function fields(): array
    {
        $fields = [];

        foreach (array_keys($this->groups()) as $slug) {
            foreach ($this->fieldsFor($slug) as $key => $field) {
                $fields[$slug.'.'.$key] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    public function options(array $field): array
    {
        if (isset($field['options']) && is_array($field['options'])) {
            return $field['options'];
        }

        return match ($field['option_source'] ?? null) {
            'locales' => self::LOCALES,
            'timezones' => $this->timezones(),
            default => [],
        };
    }

    public function isSecret(array $field): bool
    {
        return ($field['type'] ?? null) === 'password' || ($field['secret'] ?? false);
    }

    public function storageKey(string $group, string $field): string
    {
        return $group.'.'.$field;
    }

    /**
     * @return array<string, string>
     */
    private function timezones(): array
    {
        $identifiers = DateTimeZone::listIdentifiers();
        $options = [];

        foreach ($identifiers as $identifier) {
            $options[$identifier] = str_replace('_', ' ', $identifier);
        }

        return $options;
    }
}
