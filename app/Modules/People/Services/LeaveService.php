<?php

namespace App\Modules\People\Services;

use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\People\Models\LeaveRequest;
use App\Modules\People\Models\LeaveType;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Leave is counted in days, not timestamps.
 *
 * A request owns the days it covers and nothing else, so a week that straddles
 * New Year is split between two allowances rather than charged to the year the
 * request was typed in. The same split is used when a balance is read and when a
 * new request is checked, which is what stops the screen and the refusal from
 * disagreeing.
 */
class LeaveService
{
    public const DEFAULT_YEAR = null;

    /**
     * @return array{year: int, types: list<array<string, mixed>>, rows: list<array<string, mixed>>}
     */
    public function balances(SuiteContext $context, ?int $employeeId, ?int $year = null): array
    {
        $year = $this->year($year);
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->startOfDay();

        $types = LeaveType::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'paid', 'annual_allowance']);

        $employees = EmployeeProfile::query()
            ->with('user')
            ->when($employeeId !== null, fn ($query) => $query->whereKey($employeeId))
            ->when($employeeId === null, fn ($query) => $query->whereIn('status', [
                EmployeeProfile::STATUS_ACTIVE,
                EmployeeProfile::STATUS_ON_LEAVE,
                EmployeeProfile::STATUS_SUSPENDED,
            ]))
            ->orderBy('id')
            ->get();

        $requests = LeaveRequest::query()
            ->whereIn('status', ['approved', 'pending'])
            ->whereDate('from_date', '<=', $end->toDateString())
            ->whereDate('to_date', '>=', $start->toDateString())
            ->get(['id', 'employee_profile_id', 'leave_type_id', 'from_date', 'to_date', 'status'])
            ->groupBy('employee_profile_id');

        $rows = $employees->map(function (EmployeeProfile $employee) use ($types, $requests, $start, $end): array {
            $own = $requests->get($employee->id) ?: collect();

            return [
                'employee' => $employee,
                'types' => $types->map(function (LeaveType $type) use ($own, $start, $end): array {
                    $ofType = $own->where('leave_type_id', $type->id);
                    $taken = $this->sumDays($ofType->where('status', 'approved'), $start, $end);
                    $pending = $this->sumDays($ofType->where('status', 'pending'), $start, $end);
                    $allowance = $type->annual_allowance;

                    return [
                        'id' => $type->id,
                        'name' => $type->name,
                        'paid' => $type->paid,
                        'allowance' => $allowance,
                        'taken' => $taken,
                        'pending' => $pending,
                        'remaining' => $allowance === null ? null : $allowance - $taken,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return [
            'year' => $year,
            'types' => $types->map(fn (LeaveType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'paid' => $type->paid,
                'allowance' => $type->annual_allowance,
            ])->values()->all(),
            'rows' => $rows,
        ];
    }

    public function days(Carbon $from, Carbon $to): int
    {
        return (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
    }

    /**
     * The day-counting rule in one sentence, for anything that has to explain the
     * figure rather than merely show it. Written here so the answer cannot drift
     * from the arithmetic above.
     */
    public static function countingRule(): string
    {
        return 'A request owns every calendar day from its first date to its last, weekends included. Days are charged to the year each day falls in, so a leave that straddles 31 December splits between two allowances instead of landing on one.';
    }

    /**
     * How `balances()` arrives at a remaining figure.
     */
    public static function balanceRule(): string
    {
        return 'Remaining is the annual allowance minus the days already approved, and pending requests count too — otherwise two approvers could each grant the same week. A type with no allowance is unlimited, so it reports no remaining figure.';
    }

    /**
     * Who is covered by an approved request on one date, and the sentence saying so.
     *
     * This is the only place the rule is written. The People dashboard reads its
     * `on leave` figure here, the attendance sheet decides `on leave` rather than
     * `absent` from the same rows, and the built-in guide quotes `predicate` instead
     * of describing the count in its own words — so a number on a screen and the
     * explanation of it are one query, not two that happen to agree today.
     *
     * @return array{count: int, employee_ids: list<int>, predicate: string}
     */
    public function approvedOn(string $date): array
    {
        $employeeIds = LeaveRequest::query()
            ->where('status', 'approved')
            ->whereDate('from_date', '<=', $date)
            ->whereDate('to_date', '>=', $date)
            ->distinct()
            ->pluck('employee_profile_id')
            ->values()
            ->all();

        return [
            'count' => count($employeeIds),
            'employee_ids' => $employeeIds,
            'predicate' => sprintf(
                'Approved leave requests whose span covers %s — from_date on or before that day, to_date on or after it — counted once per employee.',
                $date,
            ),
        ];
    }

    /**
     * Refuse a request that would take a capped type past its annual allowance.
     *
     * Pending requests count against the allowance as well: two people may not
     * promise the same days to two approvers and have both approvals succeed.
     */
    public function assertWithinAllowance(EmployeeProfile $employee, LeaveType $type, Carbon $from, Carbon $to, ?int $ignoreId = null): void
    {
        $allowance = $type->annual_allowance;

        if ($allowance === null) {
            return;
        }

        foreach ($this->years($from, $to) as $year => $window) {
            $requested = $this->clippedDays($from, $to, $window['start'], $window['end']);
            $used = $this->usedDays($employee->id, $type->id, $window['start'], $window['end'], $ignoreId);
            $remaining = $allowance - $used;

            if ($requested > $remaining) {
                throw ValidationException::withMessages([
                    'leave_type_id' => [sprintf(
                        '%s allows %d day(s) in %d; %d remain after existing approved and pending requests.',
                        $type->name,
                        $allowance,
                        $year,
                        max(0, $remaining),
                    )],
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $statuses
     */
    public function assertNoOverlap(EmployeeProfile $employee, Carbon $from, Carbon $to, array $statuses = ['pending', 'approved'], ?int $ignoreId = null): void
    {
        $overlap = LeaveRequest::query()
            ->where('employee_profile_id', $employee->id)
            ->whereIn('status', $statuses)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->whereDate('from_date', '<=', $to->toDateString())
            ->whereDate('to_date', '>=', $from->toDateString())
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages(['from_date' => ['This overlaps an existing '.implode(' or ', $statuses).' request.']]);
        }
    }

    public function usedDays(int $employeeId, int $typeId, Carbon $start, Carbon $end, ?int $ignoreId = null): int
    {
        $rows = LeaveRequest::query()
            ->where('employee_profile_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->whereIn('status', ['approved', 'pending'])
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->whereDate('from_date', '<=', $end->toDateString())
            ->whereDate('to_date', '>=', $start->toDateString())
            ->get(['from_date', 'to_date']);

        return $this->sumDays($rows, $start, $end);
    }

    public function year(?int $year = null): int
    {
        $year ??= (int) now()->year;

        if ($year < 2000 || $year > 2100) {
            throw ValidationException::withMessages(['year' => ['Choose a year between 2000 and 2100.']]);
        }

        return $year;
    }

    /**
     * @param  iterable<int, LeaveRequest>  $requests
     */
    private function sumDays(iterable $requests, Carbon $start, Carbon $end): int
    {
        $total = 0;

        foreach ($requests as $request) {
            $total += $this->clippedDays($request->from_date, $request->to_date, $start, $end);
        }

        return $total;
    }

    private function clippedDays(Carbon $from, Carbon $to, Carbon $start, Carbon $end): int
    {
        $first = $from->copy()->startOfDay()->greaterThan($start) ? $from->copy()->startOfDay() : $start->copy()->startOfDay();
        $last = $to->copy()->startOfDay()->lessThan($end) ? $to->copy()->startOfDay() : $end->copy()->startOfDay();

        return $last->lessThan($first) ? 0 : $this->days($first, $last);
    }

    /**
     * @return array<int, array{start: Carbon, end: Carbon}>
     */
    private function years(Carbon $from, Carbon $to): array
    {
        $years = [];

        for ($year = (int) $from->year; $year <= (int) $to->year; $year++) {
            $years[$year] = [
                'start' => Carbon::create($year, 1, 1)->startOfDay(),
                'end' => Carbon::create($year, 12, 31)->startOfDay(),
            ];
        }

        return $years;
    }
}
