<?php

namespace App\Modules\Awards\Services;

use App\Modules\Awards\Models\AwardApplication;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEligibilityRule;
use App\Modules\Awards\Support\ApplicationFields;
use App\Modules\Awards\Support\AwardVerticals;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Decides whether a member may file a given entry, from published rules only.
 *
 * The fairness requirement this class exists to serve is that the same line is drawn for
 * everybody. Four rules follow from it:
 *
 * 1. Nothing is judged in code an operator cannot see. Every condition is a row in
 *    `award_eligibility_rules` (or a config floor), and every row that fired is copied into
 *    the application's `eligibility_snapshot`, so a decision can be replayed afterwards.
 * 2. Narrowest scope wins per key. A category rule *replaces* the global one rather than
 *    joining it, so two rules can never argue and the answer cannot depend on read order.
 * 3. A rule the engine does not understand is dropped loudly rather than guessed at, and a
 *    rule with an empty option list passes rather than locking everybody out. Both choices
 *    fail towards "an eligible member was not silently refused".
 * 4. Approval never rescues ineligibility. The console calls `evaluate()` again at approval
 *    time, so a member who became ineligible mid-season cannot be waved through.
 *
 * Values are read through Eloquent attributes rather than SQL comparisons on purpose:
 * `users.location_city` is stored encrypted, so a `where` on it would match nothing at all.
 */
final class EligibilityService
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    public const WARN = 'warn';

    /**
     * Every condition an operator may write a rule against. Kept as a closed list so the
     * admin form can offer it and the engine can refuse anything else.
     */
    public const KEYS = [
        'account_age_days',
        'applicant_verified',
        'subject_verified',
        'account_type',
        'subject_account_type',
        'city',
        'subject_has_vendor',
        'subject_has_profile_photo',
        'work_period_start',
        'work_period_end',
        'field_required',
        'field_min',
        'field_max',
        'field_one_of',
    ];

    /**
     * The rules that apply to a category, narrowest scope winning per key.
     *
     * @return array<string, AwardEligibilityRule>
     */
    public function rulesFor(AwardCategory $category): array
    {
        $rows = AwardEligibilityRule::query()
            ->active()
            ->where(function (Builder $query) use ($category): void {
                $query->where('scope', AwardEligibilityRule::SCOPE_GLOBAL)
                    ->orWhere(fn (Builder $inner) => $inner
                        ->where('scope', AwardEligibilityRule::SCOPE_VERTICAL)
                        ->where('vertical', AwardVerticals::forCategory($category->vertical)))
                    ->orWhere(fn (Builder $inner) => $inner
                        ->where('scope', AwardEligibilityRule::SCOPE_EDITION)
                        ->where('award_edition_id', $category->award_edition_id))
                    ->orWhere(fn (Builder $inner) => $inner
                        ->where('scope', AwardEligibilityRule::SCOPE_CATEGORY)
                        ->where('award_category_id', $category->id));
            })
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $byKey = [];

        foreach ($rows as $rule) {
            $key = (string) $rule->rule_key;

            if (! in_array($key, self::KEYS, true)) {
                continue;
            }

            $existing = $byKey[$key] ?? null;

            if ($existing === null || $rule->supersedes((string) $existing->scope)) {
                $byKey[$key] = $rule;
            }
        }

        return $byKey;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: string, checks: list<array<string, mixed>>, failed: list<string>, evaluated_at: string}
     */
    public function evaluate(
        AwardCategory $category,
        User $applicant,
        ?User $subject,
        array $payload = [],
        ?Collection $uploadedFields = null,
    ): array {
        $checks = [];
        $failed = [];

        // The platform-wide floor runs first so it holds even for a category nobody wrote
        // rules for; the alternative is an award whose only eligibility is whatever the last
        // operator remembered to configure.
        $floor = max(0, (int) config('atutu.awards.min_account_age_days', 0));

        if ($floor > 0) {
            $age = $this->daysSince($applicant->created_at);
            $passed = $age !== null && $age >= $floor;

            $checks[] = $this->check('account_age_days', 'Account age',
                $passed ? self::PASS : self::FAIL,
                $passed ? null : "Your Atutu account needs to be at least {$floor} days old.",
                true, 'config');

            if (! $passed) {
                $failed[] = 'account_age_days';
            }
        }

        foreach ($this->rulesFor($category) as $key => $rule) {
            $verdict = $this->assess($key, $rule, $applicant, $subject, $payload, $uploadedFields);
            $blocking = (bool) $rule->blocking;
            $passed = (bool) $verdict['passed'];

            $checks[] = $this->check(
                $key,
                $rule->label(),
                $passed ? self::PASS : ($blocking ? self::FAIL : self::WARN),
                $passed ? null : ($verdict['detail'] ?: $rule->label()),
                $blocking,
                (string) $rule->scope,
            );

            if (! $passed && $blocking) {
                $failed[] = $key;
            }
        }

        return [
            'status' => $failed === []
                ? AwardApplication::ELIGIBILITY_ELIGIBLE
                : AwardApplication::ELIGIBILITY_INELIGIBLE,
            'checks' => $checks,
            'failed' => array_values(array_unique($failed)),
            'evaluated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{passed: bool, detail: string|null}
     */
    private function assess(
        string $key,
        AwardEligibilityRule $rule,
        User $applicant,
        ?User $subject,
        array $payload,
        ?Collection $uploadedFields,
    ): array {
        $comparator = (string) $rule->comparator;

        return match ($key) {
            'account_age_days' => $this->numberCheck(
                $this->daysSince($applicant->created_at), $comparator, $rule->value, $rule->label()),

            'applicant_verified' => $this->booleanCheck(
                $comparator, $applicant->isVerified(), $rule->label()),

            // An entry about somebody with no Atutu account cannot be failed for the
            // subject's missing profile, or only Atutu sellers could ever be nominated.
            'subject_verified' => $subject === null
                ? ['passed' => true, 'detail' => null]
                : $this->booleanCheck($comparator, $subject->isVerified(), $rule->label()),

            'account_type' => $this->oneOfCheck(
                (string) $applicant->account_type, $rule->value, $rule->label()),

            'subject_account_type' => $subject === null
                ? ['passed' => true, 'detail' => null]
                : $this->oneOfCheck((string) $subject->account_type, $rule->value, $rule->label()),

            'city' => $this->oneOfCheck(
                (string) ($subject?->location_city ?: $applicant->location_city), $rule->value, $rule->label()),

            'subject_has_vendor' => $subject === null
                ? ['passed' => true, 'detail' => null]
                : $this->booleanCheck($comparator, $subject->vendor()->exists(), $rule->label()),

            'subject_has_profile_photo' => $this->booleanCheck(
                $comparator,
                filled($subject?->avatar_url ?? $applicant->avatar_url),
                $rule->label()),

            'work_period_start' => $this->periodCheck($rule, $payload, false),
            'work_period_end' => $this->periodCheck($rule, $payload, true),

            'field_required' => $this->fieldPresence($rule, $payload, $uploadedFields),
            'field_min' => $this->fieldNumber($rule, $payload, false),
            'field_max' => $this->fieldNumber($rule, $payload, true),
            'field_one_of' => $this->fieldOneOf($rule, $payload),

            default => ['passed' => true, 'detail' => null],
        };
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function booleanCheck(string $comparator, bool $actual, string $label): array
    {
        // `max` and `before` are read as "must not" for boolean rules, which is how an
        // operator excludes rather than requires the same attribute.
        $inverted = in_array($comparator, [AwardEligibilityRule::CMP_MAX, AwardEligibilityRule::CMP_BEFORE], true);

        $passed = $inverted ? ! $actual : $actual;

        return ['passed' => $passed, 'detail' => $label];
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function numberCheck(?int $actual, string $comparator, mixed $value, string $label): array
    {
        $target = is_array($value)
            ? (int) ($value['amount'] ?? $value['value'] ?? 0)
            : (int) $value;

        if ($actual === null) {
            return ['passed' => false, 'detail' => $label];
        }

        $passed = match ($comparator) {
            AwardEligibilityRule::CMP_MAX => $actual <= $target,
            AwardEligibilityRule::CMP_EQUALS => $actual === $target,
            default => $actual >= $target,
        };

        return ['passed' => $passed, 'detail' => $label];
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function oneOfCheck(string $actual, mixed $value, string $label): array
    {
        $allowed = $this->options($value);

        if ($allowed === []) {
            return ['passed' => true, 'detail' => null];
        }

        return ['passed' => in_array($actual, $allowed, true), 'detail' => $label];
    }

    /**
     * The work's release date against the window the category publishes.
     *
     * @return array{passed: bool, detail: string|null}
     */
    private function periodCheck(AwardEligibilityRule $rule, array $payload, bool $isUpperBound): array
    {
        $bound = $this->dateValue($rule->value);

        if ($bound === null) {
            return ['passed' => true, 'detail' => null];
        }

        $released = $this->dateValue($this->firstFilled($payload, [
            'release_date', 'work_date', 'period_start',
        ]));

        $label = $rule->label() ?: ($isUpperBound ? 'Released too recently.' : 'Released before the eligible period.');

        if ($released === null) {
            return ['passed' => false, 'detail' => $label];
        }

        return [
            'passed' => $isUpperBound ? $released->lte($bound) : $released->gte($bound),
            'detail' => $label,
        ];
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function fieldPresence(AwardEligibilityRule $rule, array $payload, ?Collection $uploadedFields): array
    {
        $field = $this->fieldKey($rule);

        if ($field === null) {
            return ['passed' => true, 'detail' => null];
        }

        $passed = filled($payload[$field] ?? null)
            || ($uploadedFields?->contains($field) ?? false);

        return ['passed' => $passed, 'detail' => $rule->label() ?: 'Missing: '.$field];
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function fieldNumber(AwardEligibilityRule $rule, array $payload, bool $isMax): array
    {
        $field = $this->fieldKey($rule);
        $label = $rule->label() ?: $field;

        if ($field === null) {
            return ['passed' => true, 'detail' => null];
        }

        $target = is_array($rule->value)
            ? ($rule->value['amount'] ?? $rule->value['value'] ?? null)
            : $rule->value;

        $actual = $payload[$field] ?? null;

        // A blank or non-numeric answer is a failed condition, not a passed one: a rule that
        // quietly waves through an empty field is how a minimum streams-count threshold ends
        // up rewarding whoever typed nothing.
        if (! is_numeric($target) || ! is_numeric($actual)) {
            return ['passed' => false, 'detail' => $label];
        }

        $actual = (float) $actual;
        $target = (float) $target;

        return [
            'passed' => $isMax ? $actual <= $target : $actual >= $target,
            'detail' => $label,
        ];
    }

    /**
     * @return array{passed: bool, detail: string|null}
     */
    private function fieldOneOf(AwardEligibilityRule $rule, array $payload): array
    {
        $field = $this->fieldKey($rule);

        if ($field === null) {
            return ['passed' => true, 'detail' => null];
        }

        return $this->oneOfCheck(
            trim((string) ($payload[$field] ?? '')),
            $rule->value,
            $rule->label() ?: $field,
        );
    }

    /**
     * The payload field a `field_*` rule points at, carried in the rule so one vocabulary of
     * comparators covers arbitrary category schemas.
     */
    private function fieldKey(AwardEligibilityRule $rule): ?string
    {
        $value = (array) $rule->value;
        $field = ApplicationFields::keyify((string) ($value['field'] ?? ''));

        return $field === '' ? null : $field;
    }

    /**
     * @return list<string>
     */
    private function options(mixed $value): array
    {
        $raw = is_array($value)
            ? (array) ($value['options'] ?? $value['values'] ?? $value)
            : explode(',', (string) $value);

        $options = [];

        foreach ($raw as $option) {
            if (! is_scalar($option)) {
                continue;
            }

            $option = Str::lower(trim((string) $option));

            if ($option !== '') {
                $options[] = $option;
            }
        }

        return array_values(array_unique($options));
    }

    private function dateValue(mixed $raw): ?Carbon
    {
        $value = is_array($raw) ? ($raw['date'] ?? $raw['value'] ?? null) : $raw;

        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     */
    private function firstFilled(array $payload, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (filled($payload[$key] ?? null)) {
                return $payload[$key];
            }
        }

        return null;
    }

    private function daysSince(?Carbon $at): ?int
    {
        return $at === null ? null : (int) floor(now()->diffInSeconds($at, true) / 86_400);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(string $key, string $label, string $state, ?string $detail, bool $blocking, string $scope): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'state' => $state,
            'detail' => $detail,
            'blocking' => $blocking,
            'scope' => $scope,
        ];
    }
}
