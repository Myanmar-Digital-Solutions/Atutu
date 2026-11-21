<?php

namespace App\Modules\Suite\Support;

use App\Modules\Suite\Models\CustomField;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one grammar for "which rows" — shared by a saved view that filters a list
 * and an automation that decides whether a rule applies.
 *
 * Two evaluations exist on purpose: `matches()` answers about a row already in
 * hand, which is what a rule fired at save time needs, and `apply()` turns the
 * same conditions into a query, which is what a list needs. Keeping both here
 * means a view and a rule that look identical cannot quietly mean different
 * things.
 *
 * Field names are checked against the real columns of the subject's table before
 * they reach either path, so a filter is a question about a column that exists —
 * never a fragment of SQL wearing a JSON value.
 */
final class FilterGrammar
{
    /** The prefix that says a condition asks about an answer, not a column. */
    public const CUSTOM_PREFIX = 'custom.';

    /**
     * The one field name that is not a column and not an answer: the labels a
     * record carries. It is spelled the same in a saved view and in a rule, so
     * "the Floor ones" means one thing wherever it is written.
     */
    public const TAG_FIELD = 'tag';

    /** @var array<string, array<string, string>> one workspace and subject to key => type */
    private static array $custom = [];

    public const OP_EQ = 'eq';

    public const OP_NEQ = 'neq';

    public const OP_CONTAINS = 'contains';

    public const OP_GT = 'gt';

    public const OP_GTE = 'gte';

    public const OP_LT = 'lt';

    public const OP_LTE = 'lte';

    public const OP_IN = 'in';

    public const OP_NOT_IN = 'not_in';

    public const OP_EMPTY = 'empty';

    public const OP_NOT_EMPTY = 'not_empty';

    /**
     * @var list<string>
     */
    public const OPS = [
        self::OP_EQ, self::OP_NEQ, self::OP_CONTAINS, self::OP_GT, self::OP_GTE,
        self::OP_LT, self::OP_LTE, self::OP_IN, self::OP_NOT_IN,
        self::OP_EMPTY, self::OP_NOT_EMPTY,
    ];

    /** @var array<string, string> */
    private const ALIASES = [
        '=' => self::OP_EQ,
        'is' => self::OP_EQ,
        'is_not' => self::OP_NEQ,
        '!=' => self::OP_NEQ,
        '<>' => self::OP_NEQ,
        'like' => self::OP_CONTAINS,
        'greater_than' => self::OP_GT,
        'at_least' => self::OP_GTE,
        'less_than' => self::OP_LT,
        'at_most' => self::OP_LTE,
        'before' => self::OP_LT,
        'after' => self::OP_GT,
        'is_empty' => self::OP_EMPTY,
        'is_filled' => self::OP_NOT_EMPTY,
        'not_empty' => self::OP_NOT_EMPTY,
        'any_of' => self::OP_IN,
    ];

    /**
     * Normalise and validate a condition list, failing with the field the caller
     * can actually fix.
     *
     * @param  array<int, mixed>  $conditions
     * @return list<array{field: string, op: string, value: mixed}>
     */
    public static function compile(SuiteWorkspace $workspace, string $token, array $conditions, int $limit): array
    {
        if (count($conditions) > $limit) {
            throw ValidationException::withMessages([
                'conditions' => [sprintf('A rule can carry at most %d conditions.', $limit)],
            ]);
        }

        $custom = self::customTypes($workspace, $token);
        $compiled = [];

        foreach (array_values($conditions) as $index => $condition) {
            if (! is_array($condition)) {
                throw ValidationException::withMessages([
                    "conditions.{$index}" => ['Each condition needs a field, an operator and a value.'],
                ]);
            }

            $field = trim((string) ($condition['field'] ?? ''));
            $op = self::operator((string) ($condition['op'] ?? $condition['operator'] ?? self::OP_EQ));
            $value = $condition['value'] ?? null;

            if ($field === '' || ! self::knows($workspace, $token, $field, $custom)) {
                throw ValidationException::withMessages([
                    "conditions.{$index}.field" => [sprintf(
                        'There is no %s column to filter %s records by.',
                        $field === '' ? 'field' : $field,
                        strtolower(SuiteSubjects::label($token)),
                    )],
                ]);
            }

            if (! in_array($op, self::OPS, true)) {
                throw ValidationException::withMessages([
                    "conditions.{$index}.op" => ['That is not an operator this platform understands.'],
                ]);
            }

            $needsValue = ! in_array($op, [self::OP_EMPTY, self::OP_NOT_EMPTY], true);

            if ($needsValue && ($value === null || $value === '' || (is_array($value) && $value === []))) {
                throw ValidationException::withMessages([
                    "conditions.{$index}.value" => ['Say what to compare against.'],
                ]);
            }

            $compiled[] = [
                'field' => $field,
                'op' => $op,
                'value' => in_array($op, [self::OP_IN, self::OP_NOT_IN], true)
                    ? self::list($value)
                    : $value,
            ];
        }

        return $compiled;
    }

    /**
     * Read conditions back from a row that was written earlier — a saved view
     * or a stored rule — without failing on them. A column a later release
     * removed drops out of the filter rather than breaking the list that used
     * it: a view is a convenience, and a convenience that throws is a bug
     * report.
     *
     * @param  array<int, mixed>  $conditions
     * @return list<array{field: string, op: string, value: mixed}>
     */
    public static function read(SuiteWorkspace $workspace, string $token, array $conditions): array
    {
        $custom = self::customTypes($workspace, $token);
        $read = [];

        foreach ($conditions as $condition) {
            if (! is_array($condition)) {
                continue;
            }

            $field = trim((string) ($condition['field'] ?? ''));
            $op = self::operator((string) ($condition['op'] ?? $condition['operator'] ?? self::OP_EQ));

            if (! self::knows($workspace, $token, $field, $custom) || ! in_array($op, self::OPS, true)) {
                continue;
            }

            $read[] = [
                'field' => $field,
                'op' => $op,
                'value' => in_array($op, [self::OP_IN, self::OP_NOT_IN], true)
                    ? self::list($condition['value'] ?? null)
                    : ($condition['value'] ?? null),
            ];
        }

        return $read;
    }

    public static function operator(string $raw): string
    {
        $key = strtolower(trim($raw));

        return self::ALIASES[$key] ?? $key;
    }

    /**
     * Does this row satisfy every condition? Conditions are joined with AND,
     * which is what "the tickets like this" means to a person writing a rule.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<array{field: string, op: string, value: mixed}>  $conditions
     */
    public static function matches(array $facts, array $conditions): bool
    {
        foreach ($conditions as $condition) {
            if (! self::matchesOne($facts, $condition)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array{field: string, op: string, value: mixed}  $condition
     */
    private static function matchesOne(array $facts, array $condition): bool
    {
        $actual = $facts[$condition['field']] ?? null;
        $expected = $condition['value'];

        if ($condition['op'] === self::OP_EMPTY) {
            return $actual === null || $actual === '' || $actual === 0 || $actual === false || $actual === [];
        }

        if ($condition['op'] === self::OP_NOT_EMPTY) {
            return ! ($actual === null || $actual === '' || $actual === 0 || $actual === false || $actual === []);
        }

        if ($condition['field'] === self::TAG_FIELD) {
            return self::matchesTag((array) $actual, $condition);
        }

        $comparable = in_array($condition['op'], [self::OP_GT, self::OP_GTE, self::OP_LT, self::OP_LTE], true);

        if ($comparable) {
            [$left, $right] = self::pair($actual, $expected);

            if ($left === null || $right === null) {
                return false;
            }

            return match ($condition['op']) {
                self::OP_GT => $left > $right,
                self::OP_GTE => $left >= $right,
                self::OP_LT => $left < $right,
                default => $left <= $right,
            };
        }

        if ($condition['op'] === self::OP_IN) {
            return in_array(self::text($actual), array_map([self::class, 'text'], (array) $expected), true);
        }

        if ($condition['op'] === self::OP_NOT_IN) {
            return ! in_array(self::text($actual), array_map([self::class, 'text'], (array) $expected), true);
        }

        if ($condition['op'] === self::OP_CONTAINS) {
            return $actual !== null
                && $actual !== ''
                && mb_stripos(self::text($actual), self::text($expected)) !== false;
        }

        $same = $actual instanceof \BackedEnum
            ? (string) $actual->value === self::text($expected)
            : self::text($actual) === self::text($expected);

        return $condition['op'] === self::OP_EQ ? $same : ! $same;
    }

    /**
     * The label question the list asks with a subquery, answered from the labels
     * already in hand, so a view and a rule that read alike do alike.
     *
     * @param  list<string>  $carried
     * @param  array{op: string, value: mixed}  $condition
     */
    private static function matchesTag(array $carried, array $condition): bool
    {
        $spelling = static fn (string $name): string => Tag::slugFor($name);

        $held = array_map($spelling, $carried);
        $wanted = array_map($spelling, self::list($condition['value']));

        $found = $condition['op'] === self::OP_CONTAINS
            ? array_filter(
                $held,
                static fn (string $slug): bool => $wanted !== [] && str_contains($slug, $wanted[0]),
            )
            : array_intersect($held, $wanted);

        return in_array($condition['op'], [self::OP_NEQ, self::OP_NOT_IN], true)
            ? $found === []
            : $found !== [];
    }

    /**
     * Both sides as numbers when they are numbers, otherwise both as dates when
     * they are dates: a rule comparing an amount must not be reading '12' and
     * '9' as text.
     *
     * @return array{0: float|Carbon|null, 1: float|Carbon|null}
     */
    private static function pair(mixed $actual, mixed $expected): array
    {
        if (is_numeric($actual) && is_numeric($expected)) {
            return [(float) $actual, (float) $expected];
        }

        $left = $actual instanceof Carbon ? $actual : self::date($actual);
        $right = $expected instanceof Carbon ? $expected : self::date($expected);

        return [$left, $right];
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value === null || is_bool($value) || is_array($value) || (is_string($value) && trim($value) === '')) {
            return null;
        }

        try {
            $parsed = Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }

        return $parsed->year >= 1970 && $parsed->year <= 2100 ? $parsed : null;
    }

    private static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof Carbon) {
            return $value->toDateTimeString();
        }

        return trim((string) $value);
    }

    /**
     * @param  array{field: string, op: string, value: mixed}  $condition
     */
    private static function where(SuiteWorkspace $workspace, string $token, Builder $query, array $condition): void
    {
        $field = $condition['field'];
        $value = $condition['value'];

        if ($field === self::TAG_FIELD) {
            self::whereTag($workspace, $token, $query, $condition);

            return;
        }

        if (str_starts_with((string) $field, self::CUSTOM_PREFIX)) {
            self::whereCustom($workspace, $token, $query, $condition);

            return;
        }

        match ($condition['op']) {
            self::OP_EQ => $query->where($field, '=', self::comparable($value)),
            self::OP_NEQ => $query->where($field, '!=', self::comparable($value)),
            self::OP_CONTAINS => $query->where($field, 'like', self::wildcard(self::text($value))),
            self::OP_GT, self::OP_GTE, self::OP_LT, self::OP_LTE => $query->where(
                $field,
                match ($condition['op']) {
                    self::OP_GT => '>',
                    self::OP_GTE => '>=',
                    self::OP_LT => '<',
                    default => '<=',
                },
                self::comparable($value),
            ),
            self::OP_IN => $query->whereIn($field, array_map([self::class, 'comparable'], (array) $value)),
            self::OP_NOT_IN => $query->whereNotIn($field, array_map([self::class, 'comparable'], (array) $value)),
            self::OP_EMPTY => $query->where(
                static fn (Builder $q) => $q->whereNull($field)->orWhere($field, '')->orWhere($field, 0),
            ),
            self::OP_NOT_EMPTY => $query->where(
                static fn (Builder $q) => $q->whereNotNull($field)->where($field, '!=', '')->where($field, '!=', 0),
            ),
            default => null,
        };
    }

    /**
     * A condition about an answer the workspace invented.
     *
     * The answers live in their own table, so the filter asks "does this record
     * carry an answer that reads this way" rather than naming a column. A record
     * with nothing written is the same as a blank: `not X` and `is empty` both
     * hold for it, which is what a person scanning a list expects.
     *
     * @param  array{field: string, op: string, value: mixed}  $condition
     */
    private static function whereCustom(SuiteWorkspace $workspace, string $token, Builder $query, array $condition): void
    {
        $key = substr((string) $condition['field'], strlen(self::CUSTOM_PREFIX));
        $op = (string) $condition['op'];
        $type = self::customTypes($workspace, $token)[$key] ?? CustomField::TYPE_TEXT;
        $value = $condition['value'];

        // The four operators that mean "not this" are the positive question with
        // the answer turned inside out, so one builder covers both.
        $inverted = in_array($op, [self::OP_NEQ, self::OP_NOT_IN, self::OP_EMPTY], true);

        $asked = match (true) {
            $op === self::OP_NEQ => self::OP_EQ,
            $op === self::OP_NOT_IN => self::OP_IN,
            $op === self::OP_EMPTY => self::OP_NOT_EMPTY,
            default => $op,
        };

        $table = self::table($query);

        $matcher = static function ($sub) use ($workspace, $token, $key, $table, $asked, $type, $value): void {
            $sub->select(DB::raw(1))
                ->from('suite_custom_values as cv')
                ->join('suite_custom_fields as cf', 'cf.id', '=', 'cv.custom_field_id')
                ->whereColumn('cv.subject_id', $table.'.id')
                ->where('cv.subject_type', $token)
                ->where('cv.workspace_id', $workspace->id)
                ->where('cf.workspace_id', $workspace->id)
                ->where('cf.subject_type', $token)
                ->where('cf.key', $key);

            $field = match ($asked) {
                self::OP_GT, self::OP_GTE, self::OP_LT, self::OP_LTE => in_array($type, [CustomField::TYPE_NUMBER, CustomField::TYPE_MONEY], true)
                    ? 'CAST(cv.value AS DECIMAL(20,4))'
                    : 'cv.value',
                default => 'cv.value',
            };

            match ($asked) {
                self::OP_NOT_EMPTY => $sub->whereNotNull('cv.value')->where('cv.value', '!=', ''),
                self::OP_CONTAINS => $sub->where('cv.value', 'like', self::wildcard(self::text($value))),
                self::OP_IN => $sub->whereIn('cv.value', array_map([self::class, 'comparable'], (array) $value)),
                self::OP_GT, self::OP_GTE, self::OP_LT, self::OP_LTE => $sub->whereNotNull('cv.value')->whereRaw(
                    $field.' '.match ($asked) {
                        self::OP_GT => '>',
                        self::OP_GTE => '>=',
                        self::OP_LT => '<',
                        default => '<=',
                    }.' ?',
                    [self::comparable($value)],
                ),
                default => $sub->where('cv.value', '=', self::comparable($value)),
            };
        };

        $inverted ? $query->whereNotExists($matcher) : $query->whereExists($matcher);
    }

    /**
     * A condition about the labels a record carries.
     *
     * Labels are compared by the slug they were stored under, so "Floor" and
     * "floor" are one question on every driver rather than two — the same
     * spelling rule TagService uses when it files the label.
     *
     * @param  array{field: string, op: string, value: mixed}  $condition
     */
    private static function whereTag(SuiteWorkspace $workspace, string $token, Builder $query, array $condition): void
    {
        $table = self::table($query);
        $op = (string) $condition['op'];
        $marks = $op !== self::OP_EMPTY && $op !== self::OP_NOT_EMPTY;

        $carries = static function ($sub) use ($workspace, $token, $table, $condition, $op, $marks): void {
            $sub->select(DB::raw(1))
                ->from('suite_taggings as tg')
                ->join('suite_tags as t', 't.id', '=', 'tg.tag_id')
                ->whereColumn('tg.subject_id', $table.'.id')
                ->where('tg.subject_type', $token)
                ->where('tg.workspace_id', $workspace->id)
                ->where('t.workspace_id', $workspace->id);

            if (! $marks) {
                return;
            }

            $wanted = array_map(
                static fn (string $name): string => Tag::slugFor($name),
                self::list($condition['value']),
            );

            if ($wanted === []) {
                return;
            }

            $op === self::OP_CONTAINS
                ? $sub->where('t.slug', 'like', self::wildcard($wanted[0]))
                : $sub->whereIn('t.slug', $wanted);
        };

        match ($op) {
            self::OP_NEQ, self::OP_NOT_IN, self::OP_EMPTY => $query->whereNotExists($carries),
            default => $query->whereExists($carries),
        };
    }

    /**
     * The table a condition is written against, so a subquery can point back at
     * the row the list is selecting.
     *
     * @param  Builder  $query
     */
    private static function table($query): string
    {
        return method_exists($query, 'getModel')
            ? $query->getModel()->getTable()
            : (string) ($query->getQuery()->from ?? '');
    }

    /**
     * A date written as text stays text: the columns are datetime, and a driver
     * compares an ISO string correctly without a second parse.
     */
    private static function comparable(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return $value instanceof Carbon ? $value->toDateTimeString() : $value;
    }

    private static function wildcard(string $term): string
    {
        return '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
    }

    /**
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map(static fn ($item): string => trim((string) $item), $value));
        }

        return array_values(array_filter(
            array_map('trim', explode(',', (string) $value)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    /**
     * Run the conditions as a query. The caller has already scoped the builder
     * to its workspace; this only adds the shop's own filters.
     *
     * @template T of Builder
     *
     * @param  Builder  $query
     * @param  list<array{field: string, op: string, value: mixed}>  $conditions
     * @return Builder
     */
    public static function apply(SuiteWorkspace $workspace, string $token, $query, array $conditions)
    {
        foreach ($conditions as $condition) {
            self::where($workspace, $token, $query, $condition);
        }

        return $query;
    }

    /**
     * Is this a field the grammar may ask about — a real column of the subject,
     * the labels it carries, or one of the answers the workspace defined for
     * itself?
     *
     * @param  array<string, string>  $custom
     */
    private static function knows(SuiteWorkspace $workspace, string $token, string $field, array $custom): bool
    {
        if ($field === self::TAG_FIELD) {
            return true;
        }

        if (! str_starts_with($field, self::CUSTOM_PREFIX)) {
            return in_array($field, SuiteSubjects::columns($token), true);
        }

        return isset($custom[substr($field, strlen(self::CUSTOM_PREFIX))]);
    }

    /**
     * The active custom fields of one subject in one workspace, keyed by the name
     * a filter uses and valued by the type the answer was asked for.
     *
     * @return array<string, string>
     */
    private static function customTypes(SuiteWorkspace $workspace, string $token): array
    {
        $cacheKey = $workspace->id.':'.$token;

        if (! isset(self::$custom[$cacheKey])) {
            self::$custom[$cacheKey] = CustomField::query()
                ->where('workspace_id', $workspace->id)
                ->where('subject_type', $token)
                ->where('is_active', true)
                ->pluck('type', 'key')
                ->map(static fn ($type): string => (string) $type)
                ->all();
        }

        return self::$custom[$cacheKey];
    }

    /**
     * A short phrase for a condition list, for the screen that shows the rule.
     *
     * @param  list<array{field: string, op: string, value: mixed}>  $conditions
     */
    public static function describe(array $conditions): string
    {
        return implode(' and ', array_map(
            static fn (array $c): string => sprintf(
                '%s %s%s',
                str_replace('_', ' ', $c['field']),
                str_replace('_', ' ', $c['op']),
                in_array($c['op'], [self::OP_EMPTY, self::OP_NOT_EMPTY], true) ? '' : ' '.json_encode($c['value'], JSON_UNESCAPED_UNICODE),
            ),
            $conditions,
        ));
    }
}
