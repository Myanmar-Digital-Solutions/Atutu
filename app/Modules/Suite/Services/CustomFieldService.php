<?php

namespace App\Modules\Suite\Services;

use App\Modules\Suite\Models\CustomField;
use App\Modules\Suite\Models\CustomValue;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The columns a shop adds to itself.
 *
 * A field is defined once against one subject in one app, then every record of
 * that subject can answer it. The answers are typed — a number is stored as
 * text but compared as a number, a select only accepts its own choices — so a
 * filter or a rule built on a custom field behaves like one built on a real
 * column, which is the entire point of having the field.
 */
class CustomFieldService
{
    public const MAX_FIELDS = 40;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?CustomField $field = null): CustomField
    {
        $token = (string) ($attributes['subject_type'] ?? $field?->subject_type ?? '');

        if (! SuiteSubjects::has($token)) {
            throw ValidationException::withMessages([
                'subject_type' => ['That kind of record cannot carry custom fields.'],
            ]);
        }

        $label = trim((string) ($attributes['label'] ?? $field?->label ?? ''));

        if (mb_strlen($label) < 2 || mb_strlen($label) > 120) {
            throw ValidationException::withMessages(['label' => ['A field needs a label of 2 to 120 characters.']]);
        }

        $type = (string) ($attributes['type'] ?? $field?->type ?? CustomField::TYPE_TEXT);

        if (! in_array($type, CustomField::TYPES, true)) {
            throw ValidationException::withMessages(['type' => ['That is not a field type this platform stores.']]);
        }

        $key = $this->key((string) ($attributes['key'] ?? ''), $label, $field);

        $clash = CustomField::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('key', $key)
            ->when($field !== null, fn ($query) => $query->whereKeyNot($field->id))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'key' => [sprintf('This workspace already has a %s field on a %s.', $key, strtolower(SuiteSubjects::label($token)))],
            ]);
        }

        if ($field === null && CustomField::query()->where('workspace_id', $workspace->id)->count() >= self::MAX_FIELDS) {
            throw ValidationException::withMessages([
                'key' => [sprintf('A workspace defines %d custom fields at most.', self::MAX_FIELDS)],
            ]);
        }

        $options = $type === CustomField::TYPE_SELECT ? $this->options($attributes['options'] ?? []) : null;

        if ($type === CustomField::TYPE_SELECT && $options === []) {
            throw ValidationException::withMessages([
                'options' => ['A choice field needs at least one choice to pick.'],
            ]);
        }

        $attributes = [
            'app' => (string) ($attributes['app'] ?? $field?->app ?? SuiteSubjects::app($token)),
            'subject_type' => $token,
            'key' => $key,
            'label' => $label,
            'type' => $type,
            'options' => $options === [] ? null : $options,
            'is_required' => (bool) ($attributes['is_required'] ?? $field?->is_required ?? false),
            'is_active' => array_key_exists('is_active', $attributes)
                ? (bool) $attributes['is_active']
                : (bool) ($field?->is_active ?? true),
            'position' => (int) ($attributes['position'] ?? $field?->position ?? $this->nextPosition($workspace, $token)),
        ];

        if (! SuiteApps::has($attributes['app'])) {
            throw ValidationException::withMessages(['app' => ['That is not a suite app.']]);
        }

        if ($field === null) {
            $attributes['workspace_id'] = $workspace->id;

            return CustomField::query()->create($attributes);
        }

        $field->fill($attributes)->save();

        // Retyping or narrowing a field must not leave answers behind that the
        // new type cannot explain.
        if ($field->wasChanged('type')) {
            $this->revalidateStored($field);
        }

        return $field->fresh();
    }

    /**
     * @return Collection<int, CustomField>
     */
    public function fields(SuiteWorkspace $workspace, string $token, bool $activeOnly = true): Collection
    {
        return CustomField::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->when($activeOnly, fn ($query) => $query->active())
            ->orderBy('position')
            ->orderBy('id')
            ->get();
    }

    /**
     * The answers for one record as a flat key => value map, ready to sit beside
     * a record's own columns in a payload.
     *
     * @return array<string, mixed>
     */
    public function valuesFor(SuiteWorkspace $workspace, string $token, int $subjectId): array
    {
        $rows = CustomValue::query()
            ->with('field')
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->where('subject_id', $subjectId)
            ->get();

        $values = [];

        foreach ($rows as $row) {
            $key = (string) ($row->field?->key ?? '');

            if ($key !== '') {
                $values[$key] = self::cast($row->field, $row->value);
            }
        }

        return $values;
    }

    /**
     * Store a batch of answers.
     *
     * Unknown keys are refused rather than ignored: a form that silently drops a
     * field is a form whose data nobody can trust later.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function putValues(
        SuiteWorkspace $workspace,
        string $token,
        int $subjectId,
        array $values,
        bool $requireAll = false,
    ): array {
        SuiteSubjects::found($workspace, $token, $subjectId);

        $fields = $this->fields($workspace, $token)->keyBy('key');
        $written = [];

        foreach ($values as $key => $raw) {
            $key = (string) $key;
            $field = $fields->get($key);

            if ($field === null) {
                throw ValidationException::withMessages([
                    "custom.$key" => [sprintf('No %s field called "%s" is defined here.', strtolower(SuiteSubjects::label($token)), $key)],
                ]);
            }

            if (! $field->is_active) {
                throw ValidationException::withMessages([
                    "custom.{$key}" => [sprintf('The field "%s" is retired, so it no longer takes answers.', $field->label)],
                ]);
            }

            $value = $this->normalize($field, $raw);

            if (! $field->accepts($value)) {
                throw ValidationException::withMessages([
                    "custom.$key" => [sprintf('"%s" needs %s.', $field->label, $this->shape($field))],
                ]);
            }

            $row = CustomValue::query()->firstOrNew([
                'custom_field_id' => $field->id,
                'subject_type' => $token,
                'subject_id' => $subjectId,
            ]);
            $row->workspace_id = $workspace->id;
            $row->value = $value;
            $row->save();

            $written[$key] = $value;
        }

        if ($requireAll) {
            $held = $this->valuesFor($workspace, $token, $subjectId);
            $messages = [];

            foreach ($fields->where('is_required', true) as $field) {
                $answer = $held[(string) $field->key] ?? null;

                if ($answer === null || $answer === '') {
                    $messages["custom.{$field->key}"] = [sprintf('The field "%s" needs an answer.', $field->label)];
                }
            }

            if ($messages !== []) {
                throw ValidationException::withMessages($messages);
            }
        }

        return $written;
    }

    /**
     * The fields a record must answer before an app may change it.
     *
     * @return list<string>
     */
    public function requiredKeys(SuiteWorkspace $workspace, string $token): array
    {
        return $this->fields($workspace, $token)
            ->where('is_required', true)
            ->pluck('key')
            ->map(static fn ($key): string => (string) $key)
            ->values()
            ->all();
    }

    /**
     * Refuse an edit while a required field is still blank.
     *
     * The apps call this on the update path, not on create: a record has to
     * exist before its answers have anywhere to hang, so the gate is "you may
     * open it, but you may not change it until you say what was asked".
     */
    public function assertAnswered(SuiteWorkspace $workspace, string $token, int $subjectId): void
    {
        $this->putValues($workspace, $token, $subjectId, [], true);
    }

    public function retire(SuiteWorkspace $workspace, CustomField $field): CustomField
    {
        $field->forceFill(['is_active' => false])->save();

        return $field->fresh();
    }

    public function remove(SuiteWorkspace $workspace, CustomField $field): void
    {
        CustomValue::query()
            ->where('workspace_id', $workspace->id)
            ->where('custom_field_id', $field->id)
            ->delete();

        $field->delete();
    }

    /**
     * @return list<string>
     */
    public static function types(): array
    {
        return CustomField::TYPES;
    }

    /**
     * A stored value keeps its shape only as far as the type says it should:
     * numbers arrive as numbers so a chart can add them, a checkbox as a bool so
     * a template can branch on it, everything else as the text it was typed as.
     */
    public static function cast(?CustomField $field, ?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ((string) $field?->type) {
            CustomField::TYPE_NUMBER => is_numeric($value) ? $value + 0 : $value,
            CustomField::TYPE_MONEY => is_numeric($value) ? (int) $value : $value,
            CustomField::TYPE_BOOL => in_array(strtolower($value), ['1', 'true', 'yes'], true),
            default => $value,
        };
    }

    /**
     * A filter or a sort on a custom field is addressed as `custom.region`, so
     * it can never be confused with a real column of the same name.
     */
    public static function isVirtual(string $field): bool
    {
        return Str::startsWith($field, 'custom.');
    }

    private function normalize(CustomField $field, mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_bool($raw)) {
            return $raw ? '1' : '0';
        }

        if (is_array($raw)) {
            return implode(',', array_map(static fn ($item): string => trim((string) $item), $raw));
        }

        $value = trim((string) $raw);

        if ($value === '') {
            return null;
        }

        return match ($field->type) {
            CustomField::TYPE_BOOL => in_array(strtolower($value), ['1', 'true', 'yes', 'y', 'on'], true) ? '1' : '0',
            CustomField::TYPE_MONEY => (string) (int) $value,
            CustomField::TYPE_NUMBER => $value,
            CustomField::TYPE_DATE => $this->day($value),
            default => Str::limit($value, CustomField::MAX_VALUE_LENGTH, ''),
        };
    }

    /**
     * Dates are stored the one way the filter grammar can compare them. An
     * unparseable value is handed back untouched so `accepts()` reports it as
     * the field's own error, with the field's own name.
     */
    private function day(string $value): string
    {
        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('Y-m-d', $timestamp);
    }

    private function shape(CustomField $field): string
    {
        return match ($field->type) {
            CustomField::TYPE_SELECT => 'one of: '.implode(', ', $field->choices()),
            CustomField::TYPE_NUMBER, CustomField::TYPE_MONEY => 'a number',
            CustomField::TYPE_DATE => 'a date',
            CustomField::TYPE_BOOL => 'yes or no',
            CustomField::TYPE_EMAIL => 'an email address',
            CustomField::TYPE_URL => 'a web address',
            default => 'text',
        };
    }

    /**
     * @return list<string>
     */
    private function options(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = preg_split('/[\r\n,]+/', $raw) ?: [];
        }

        $options = [];

        foreach ((array) $raw as $option) {
            $option = trim((string) (is_array($option) ? ($option['value'] ?? $option['label'] ?? '') : $option));

            if ($option !== '' && ! in_array($option, $options, true)) {
                $options[] = Str::limit($option, 80, '');
            }
        }

        return array_slice($options, 0, 60);
    }

    private function key(string $given, string $label, ?CustomField $field): string
    {
        $key = Str::slug($given !== '' ? $given : $label, '_');

        if ($key === '') {
            $key = $field?->key ?? 'field_'.Str::random(6);
        }

        if (mb_strlen($key) > 60) {
            $key = Str::limit($key, 60, '');
        }

        // A leading digit or a reserved word would make the key unusable as a
        // filter path, so it becomes a name instead.
        return preg_match('/^[a-z_][a-z0-9_]*$/', $key) === 1 ? $key : 'field_'.$key;
    }

    private function nextPosition(SuiteWorkspace $workspace, string $token): int
    {
        return (int) CustomField::query()
            ->where('workspace_id', $workspace->id)
            ->where('subject_type', $token)
            ->max('position') + 1;
    }

    private function revalidateStored(CustomField $field): void
    {
        $bad = CustomValue::query()
            ->where('custom_field_id', $field->id)
            ->get()
            ->reject(fn (CustomValue $row): bool => $field->accepts($row->value))
            ->count();

        if ($bad > 0) {
            throw ValidationException::withMessages([
                'type' => [sprintf(
                    '%d record%s already %s an answer that "%s" cannot hold. Retire the field and define a new one instead.',
                    $bad,
                    $bad === 1 ? '' : 's',
                    $bad === 1 ? 'has' : 'have',
                    $field->label,
                )],
            ]);
        }
    }
}
