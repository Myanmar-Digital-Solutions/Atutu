<?php

namespace App\Modules\Crm\Support;

use App\Modules\Crm\Services\LeadConfigService;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The one way a list of leads is asked for.
 *
 * A page, a report, an export and a bulk action all need the same selection of
 * leads, and they used to each build it. That is how an export starts quietly
 * containing rows the screen never showed — or the other way round, which is
 * worse, because the file looks like the work and is not.
 *
 * So the filters live here: the same keys, the same escaping, the same
 * permission-independent workspace scoping, and the statuses a workspace counts
 * as work read from its own picklist rather than from a guess.
 */
final class LeadFilter
{
    /**
     * The selection only, so a caller can put a saved view's sort in front of the
     * list's own ordering. Use apply() unless that ordering matters.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function scope(
        Builder $query,
        SuiteWorkspace $workspace,
        array $filters,
        LeadConfigService $config,
    ): Builder {
        $status = (string) ($filters['status'] ?? 'workable');
        $term = self::like($filters['q'] ?? null);

        $query->where('workspace_id', $workspace->id);

        if ($status !== 'all') {
            if ($status === 'workable') {
                $query->workable($config->workable($workspace));
            } elseif ($status === 'trashed') {
                $query->onlyTrashed();
            } else {
                $query->where('status', $status);
            }
        }

        $query
            ->when(
                ($filters['source'] ?? 'all') !== 'all',
                static fn (Builder $q): Builder => $q->where('source', (string) $filters['source']),
            )
            ->when(
                isset($filters['owner_member_id']) && $filters['owner_member_id'] !== null,
                static fn (Builder $q): Builder => $q->where('owner_member_id', (int) $filters['owner_member_id']),
            )
            ->when(
                ! empty($filters['unassigned']),
                static fn (Builder $q): Builder => $q->whereNull('owner_member_id'),
            )
            ->when(
                isset($filters['industry']) && $filters['industry'] !== '',
                static fn (Builder $q): Builder => $q->where('industry', (string) $filters['industry']),
            )
            ->when(
                isset($filters['country']) && $filters['country'] !== '',
                static fn (Builder $q): Builder => $q->where('country', (string) $filters['country']),
            )
            ->when(
                isset($filters['min_score']),
                static fn (Builder $q): Builder => $q->where('score', '>=', (int) $filters['min_score']),
            )
            ->when(
                isset($filters['min_rating']) && $filters['min_rating'] !== null,
                static fn (Builder $q): Builder => $q->where('rating', '>=', (int) $filters['min_rating']),
            )
            ->when(
                isset($filters['created_from']) && $filters['created_from'] !== '',
                static fn (Builder $q): Builder => $q->where('created_at', '>=', self::day($filters['created_from'])),
            )
            ->when(
                isset($filters['created_to']) && $filters['created_to'] !== '',
                static fn (Builder $q): Builder => $q->where('created_at', '<=', self::day($filters['created_to'], true)),
            )
            ->when($term !== null, static fn (Builder $q): Builder => $q->where(static fn (Builder $inner): Builder => $inner
                ->where('name', 'like', $term)
                ->orWhere('company', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term)
                ->orWhere('number', 'like', $term)));

        return $query;
    }

    /**
     * The selection and its ordering, which is what an export needs.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function apply(
        Builder $query,
        SuiteWorkspace $workspace,
        array $filters,
        LeadConfigService $config,
    ): Builder {
        return self::order(self::scope($query, $workspace, $filters, $config), $filters);
    }

    /**
     * The columns a list may be sorted by. A screen that asks for anything else
     * gets the newest first: an export must not fail because a column was renamed.
     */
    public const SORTABLE = [
        'number',
        'name',
        'company',
        'status',
        'source',
        'rating',
        'score',
        'value',
        'annual_revenue',
        'employees',
        'created_at',
        'converted_at',
    ];

    public static function sortable(string $column): bool
    {
        return in_array($column, self::SORTABLE, true);
    }

    /**
     * A `%` typed into a search box is text, not a wildcard.
     */
    public static function like(mixed $term): ?string
    {
        $term = trim((string) $term);

        return $term === '' ? null : '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
    }

    public static function order(Builder $query, array $filters): Builder
    {
        $column = (string) ($filters['sort'] ?? 'created_at');
        $direction = strtolower((string) ($filters['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        if (! self::sortable($column)) {
            $column = 'created_at';
        }

        return $query->orderBy($column, $direction)->orderBy('id', 'desc');
    }

    private static function day(mixed $value, bool $end = false): string
    {
        $day = Carbon::parse((string) $value);

        return ($end ? $day->endOfDay() : $day->startOfDay())->toDateTimeString();
    }
}
