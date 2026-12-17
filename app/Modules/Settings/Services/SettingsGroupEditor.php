<?php

namespace App\Modules\Settings\Services;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Settings\Support\ApiUrlResolver;
use App\Modules\Settings\Support\SettingImageStorage;
use App\Modules\Settings\Support\SettingsSchema;
use App\Modules\Shared\Uploads\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class SettingsGroupEditor
{
    public function __construct(
        private readonly SettingsSchema $schema,
        private readonly SettingsRepository $settings,
        private readonly ApiUrlResolver $apiUrls,
        private readonly SettingImageStorage $images,
    ) {}

    /**
     * @return array{
     *     definition: array<string, mixed>,
     *     fields: array<string, array<string, mixed>>,
     *     values: array<string, mixed>,
     *     configured: array<string, bool>,
     *     secretSet: array<string, bool>,
     *     options: array<string, array<string, string>>
     * }
     */
    public function read(Request $request, string $group): array
    {
        $definition = $this->definition($group);
        $fields = $this->schema->fieldsFor($group);
        $stored = $this->settings->all();
        $values = [];
        $configured = [];
        $secretSet = [];

        // Stated on the field so the form describes the same ceiling it validates against.
        foreach ($fields as $key => $field) {
            if (($field['type'] ?? 'text') === 'image') {
                $fields[$key]['max_kb'] = $this->images->maxKb();
            }
        }

        foreach ($fields as $key => $field) {
            $storageKey = $this->schema->storageKey($group, $key);
            $isConfigured = array_key_exists($storageKey, $stored);
            $configured[$key] = $isConfigured;

            $value = $isConfigured ? $stored[$storageKey] : ($field['default'] ?? null);

            if ($this->schema->isSecret($field)) {
                $secretSet[$key] = $isConfigured && $value !== null && $value !== '';
                $value = '';
            }

            $values[$key] = $value;
        }

        if ($group === 'integrations' && ! $configured['api_url']) {
            $values['api_url'] = $this->apiUrls->generate($request);
            $this->settings->setMany([
                $this->schema->storageKey($group, 'api_url') => $values['api_url'],
            ], $group);
            $configured['api_url'] = true;
        }

        return [
            'definition' => $definition,
            'fields' => $fields,
            'values' => $values,
            'configured' => $configured,
            'secretSet' => $secretSet,
            'options' => $this->optionsFor($fields),
        ];
    }

    public function save(Request $request, string $group, AuditLogger $audit): void
    {
        $this->definition($group);

        $fields = $this->schema->fieldsFor($group);
        $rules = $this->rulesFor($fields);
        $attributes = [];

        foreach ($fields as $key => $field) {
            $attributes['settings.'.$key] = (string) ($field['label'] ?? $key);
        }

        if ($rules !== []) {
            $request->validate($rules, [], $attributes);
        }

        $input = $request->input('settings', []);
        $input = is_array($input) ? $input : [];
        $clear = $request->input('clear_settings', []);
        $clear = is_array($clear) ? $clear : [];

        $toStore = [];
        $toForget = [];
        $toDelete = [];
        $changed = [];

        foreach ($fields as $key => $field) {
            $storageKey = $this->schema->storageKey($group, $key);

            if ($this->schema->isSecret($field)) {
                if (! empty($clear[$key])) {
                    $toForget[] = $storageKey;
                    $changed[] = $key;

                    continue;
                }

                $provided = array_key_exists($key, $input) && is_string($input[$key])
                    ? trim($input[$key])
                    : '';

                if ($provided === '') {
                    continue;
                }

                $toStore[$storageKey] = SettingsRepository::encryptSecret($provided);
                $changed[] = $key;

                continue;
            }

            $type = $field['type'] ?? 'text';

            if ($type === 'image') {
                $previous = (string) $this->settings->get($storageKey, '');

                if (! empty($clear[$key])) {
                    $toForget[] = $storageKey;
                    $toDelete[] = $previous;
                    $changed[] = $key;

                    continue;
                }

                // An untouched file input is not submitted at all, so the saved
                // asset stays put until the admin picks a replacement.
                $file = $request->file('settings.'.$key);

                if ($file instanceof UploadedFile) {
                    $toStore[$storageKey] = $this->images->store($file, $group, $key);
                    $toDelete[] = $previous;
                    $changed[] = $key;
                }

                continue;
            }

            if ($type === 'boolean') {
                $toStore[$storageKey] = (bool) ($input[$key] ?? false);
                $changed[] = $key;

                continue;
            }

            if ($type === 'multiselect') {
                $toStore[$storageKey] = $this->normalise($field, $input[$key] ?? []);
                $changed[] = $key;

                continue;
            }

            if (! array_key_exists($key, $input)) {
                continue;
            }

            $toStore[$storageKey] = $this->normalise($field, $input[$key]);
            $changed[] = $key;
        }

        $this->settings->setMany($toStore, $group);

        foreach ($toForget as $key) {
            $this->settings->forget($key);
        }

        // Only after the new value is persisted, so a failed upload never
        // destroys the asset the site is currently showing.
        foreach ($toDelete as $url) {
            $this->images->delete($url);
        }

        $audit->log('settings.updated', null, null, [
            'group' => $group,
            'fields' => $changed,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(string $group): array
    {
        $definition = $this->schema->group($group);

        abort_if($definition === null, 404);

        return $definition;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function rulesFor(array $fields): array
    {
        $rules = [
            'settings' => ['nullable', 'array'],
            'clear_settings' => ['nullable', 'array'],
        ];

        foreach ($fields as $key => $field) {
            $path = 'settings.'.$key;
            $type = $field['type'] ?? 'text';

            if ($type === 'image') {
                $rules[$path] = ['nullable', ...UploadRules::image($this->images->maxKb())];

                continue;
            }

            if ($type === 'boolean') {
                $rules[$path] = ['nullable', 'boolean'];

                continue;
            }

            if ($type === 'multiselect') {
                $rules[$path] = ['nullable', 'array'];
                $options = array_keys($this->schema->options($field));

                if ($options !== []) {
                    $rules[$path.'.*'] = [Rule::in($options)];
                }

                continue;
            }

            $fieldRules = $field['rules'] ?? ['nullable', 'string', 'max:255'];

            if (! is_array($fieldRules)) {
                $fieldRules = [$fieldRules];
            }

            if ($type === 'select') {
                $options = array_keys($this->schema->options($field));

                if ($options !== []) {
                    $fieldRules[] = Rule::in($options);
                }
            }

            $rules[$path] = $fieldRules;
        }

        return $rules;
    }

    private function normalise(array $field, mixed $value): mixed
    {
        return match ($field['type'] ?? 'text') {
            'number' => $value === null || $value === '' ? null : (int) $value,
            'decimal' => $value === null || $value === '' ? null : (float) $value,
            'multiselect' => array_values(array_intersect(
                array_keys($this->schema->options($field)),
                is_array($value) ? $value : [],
            )),
            'json' => $this->jsonValue($value),
            'list' => $this->listValue($value),
            default => is_string($value) ? trim($value) : $value,
        };
    }

    private function jsonValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return list<string>
     */
    private function listValue(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $items = preg_split('/[\r\n,]+/', (string) $value) ?: [];
        }

        return array_values(array_filter(array_map(
            static fn ($item) => trim((string) $item),
            $items,
        ), static fn (string $item) => $item !== ''));
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, array<string, string>>
     */
    private function optionsFor(array $fields): array
    {
        $options = [];

        foreach ($fields as $key => $field) {
            if (in_array($field['type'] ?? 'text', ['select', 'multiselect'], true)) {
                $options[$key] = $this->schema->options($field);
            }
        }

        return $options;
    }
}
