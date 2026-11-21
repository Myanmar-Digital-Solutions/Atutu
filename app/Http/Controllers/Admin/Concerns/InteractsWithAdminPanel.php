<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Modules\Shared\Support\Csv;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait InteractsWithAdminPanel
{
    protected function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function dateRange(Request $request): array
    {
        $from = $this->parseDate($request->query('from'));
        $to = $this->parseDate($request->query('to'));

        if ($from !== null && $to !== null && $from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from?->startOfDay(), $to?->endOfDay()];
    }

    protected function applyDateRange(Builder $query, Request $request, string $column = 'created_at'): Builder
    {
        [$from, $to] = $this->dateRange($request);

        return $query
            ->when($from !== null, fn (Builder $query) => $query->where($column, '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->where($column, '<=', $to));
    }

    /**
     * @param  array<string, string>  $allowed  requested key => SQL column
     * @return array{0: string, 1: string, 2: string}
     */
    protected function resolveSort(Request $request, array $allowed, string $default): array
    {
        $key = (string) $request->query('sort', $default);

        if (! isset($allowed[$key])) {
            $key = $default;
        }

        $direction = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        return [$key, $allowed[$key], $direction];
    }

    /**
     * @param  null|Closure(\Illuminate\Database\Query\Builder): void  $constrain
     * @return list<array{label: string, value: int}>
     */
    protected function dailySeries(
        Request $request,
        string $table,
        string $column = 'created_at',
        string $aggregate = 'COUNT(*)',
        int $defaultDays = 14,
        ?Closure $constrain = null,
    ): array {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? Carbon::now()->subDays(max(1, $defaultDays) - 1)->startOfDay();
        $to = $to ?? Carbon::now()->endOfDay();

        if ($from->diffInDays($to) > 60) {
            $from = $to->copy()->subDays(60)->startOfDay();
        }

        $query = DB::table($table)->whereBetween($column, [$from, $to]);

        if ($constrain !== null) {
            $constrain($query);
        }

        $rows = $query
            ->selectRaw("DATE({$column}) as day, {$aggregate} as total")
            ->groupBy('day')
            ->pluck('total', 'day');

        $series = [];

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $series[] = [
                'label' => $day->format('M j'),
                'value' => (int) ($rows[$key] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @param  iterable<int, list<string|int|float|null>>  $rows
     */
    protected function csvDownload(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($header, $rows): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, array_map($this->sanitizeCsvCell(...), $header));

            foreach ($rows as $row) {
                fputcsv($handle, array_map($this->sanitizeCsvCell(...), $row));
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Neutralize spreadsheet formula injection: string cells beginning with
     * a formula trigger (=, +, -, @, tab, CR) are prefixed with a single
     * quote. Genuine numeric types pass through untouched.
     */
    protected function sanitizeCsvCell(mixed $cell): mixed
    {
        return Csv::cell($cell);
    }

    protected function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<int>
     */
    protected function selectedIds(Request $request, string $key = 'ids'): array
    {
        return collect((array) $request->input($key, []))
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->take(200)
            ->values()
            ->all();
    }
}
