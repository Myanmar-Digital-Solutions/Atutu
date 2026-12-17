<?php

namespace App\Modules\GoldPos\Http\Controllers;

use App\Modules\GoldPos\Support\GoldPayload;
use App\Modules\GoldPos\Support\GoldUnits;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The plumbing every Gold POS endpoint shares.
 *
 * The tenant comes from the workspace the middleware resolved, never from the
 * payload, and a lookup is scoped to it before it is keyed — so a hand-edited lot
 * id answers 404 instead of reaching into another shop's drawer.
 *
 * The shop's weight ladder is resolved here too, so no endpoint converts a
 * kyattha by a number the browser guessed.
 */
abstract class GoldPosController extends Controller
{
    /** A price or payment in whole kyat; nothing on a counter is worth more. */
    protected const MAX_MONEY = 1_000_000_000_000;

    protected function authorize(SuiteContext $context, string $action = SuiteAccess::ACTION_READ): SuiteWorkspace
    {
        $context->require(SuiteApps::GOLD_POS, $action);

        return $context->workspace();
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    protected function find(SuiteContext $context, string $model, int $id, string $missing): Model
    {
        $row = $model::query()
            ->where('workspace_id', $context->id())
            ->whereKey($id)
            ->first();

        abort_if($row === null, 404, $missing);

        return $row;
    }

    /**
     * The workspace's own ladder: the published weights with whatever the shop
     * restated in its Gold POS settings.
     *
     * @return array<string, array{name: string, burmese: string, ug: int}>
     */
    protected function units(SuiteContext $context): array
    {
        return GoldUnits::units($context->settings(SuiteApps::GOLD_POS, ['units' => []]));
    }

    /**
     * Which rung of the ladder a request is spoken in. An unknown unit is not an
     * error — it is a client that has not caught up, and the shop's own default
     * answers the question just as honestly.
     */
    protected function unit(Request $request, SuiteContext $context): string
    {
        $validated = $request->validate([
            'unit' => ['nullable', 'string', 'in:'.implode(',', array_keys(GoldUnits::UNITS))],
        ]);

        return (string) ($validated['unit'] ?? GoldUnits::DEFAULT_UNIT);
    }

    /**
     * A report row beside the weight it adds up to, read in the shop's unit.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array{name: string, burmese: string, ug: int}>  $units
     * @return list<array<string, mixed>>
     */
    protected function weigh(array $rows, array $units, string $unit, string $key = 'weight_ug'): array
    {
        return array_map(
            static fn (array $row): array => $row + GoldPayload::weight($units, $unit, (int) ($row[$key] ?? 0)),
            $rows,
        );
    }

    protected function perPage(Request $request, int $default = 100): int
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return (int) ($validated['per_page'] ?? $default);
    }

    /**
     * @param  LengthAwarePaginator<int, Model>  $rows
     * @param  callable(Model): array<string, mixed>  $present
     * @return array<string, mixed>
     */
    protected function page($rows, callable $present, array $meta = []): array
    {
        return [
            'data' => array_map($present, $rows->items()),
            'meta' => array_merge([
                'total' => $rows->total(),
                'page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'has_more' => $rows->hasMorePages(),
            ], $meta),
        ];
    }

    /**
     * A `%` typed into a search box is text, not a wildcard.
     */
    protected function like(?string $term): ?string
    {
        return $term === null
            ? null
            : '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
    }

    /**
     * One day from the query string, today when nothing was asked for.
     */
    protected function day(Request $request, string $key = 'on', ?Carbon $default = null): Carbon
    {
        $validated = $request->validate([$key => ['nullable', 'date']]);
        $value = $validated[$key] ?? null;

        return $value === null || $value === ''
            ? ($default ?? Carbon::today())
            : Carbon::parse((string) $value)->startOfDay();
    }

    /**
     * A window includes both of its days; the default is the running month.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function period(Request $request): array
    {
        $to = $this->nullableDay($request, 'to') ?? Carbon::today();
        $from = $this->nullableDay($request, 'from') ?? $to->copy()->startOfMonth();

        return [$from->startOfDay(), $to->endOfDay()];
    }

    protected function nullableDay(Request $request, string $key): ?Carbon
    {
        $validated = $request->validate([$key => ['nullable', 'date']]);
        $value = $validated[$key] ?? null;

        return $value === null || $value === ''
            ? null
            : Carbon::parse((string) $value)->startOfDay();
    }

    /**
     * Which counter a request speaks about — null means the whole shop.
     */
    protected function branchId(Request $request): ?int
    {
        $validated = $request->validate(['branch_id' => ['nullable', 'integer']]);
        $id = (int) ($validated['branch_id'] ?? 0);

        return $id > 0 ? $id : null;
    }
}
