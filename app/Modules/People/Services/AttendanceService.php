<?php

namespace App\Modules\People\Services;

use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\People\Models\AttendanceRecord;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * One working day, read the way an HR manager reads it.
 *
 * Attendance is stored as instants, but a day is a local thing: a check-in at
 * 00:30 in Yangon belongs to that Yangon day even though the database holds the
 * previous UTC date. Every query here therefore converts the requested day to
 * the workspace's zone before it touches a timestamp.
 *
 * An absent row is never written. It is what "no record and no approval" means
 * once the day has passed, which keeps a mobile check-in and a manual mark in
 * one table instead of three sources of truth.
 */
class AttendanceService
{
    public const DEFAULTS = [
        'workday_start' => '09:00',
        'workday_hours' => 8,
        'late_grace_minutes' => 0,
    ];

    /**
     * The longest grace a policy may set: past this, a "late" mark has stopped
     * meaning anything on the day's sheet.
     */
    public const MAX_GRACE_MINUTES = 120;

    public function __construct(
        private readonly LeaveService $leaves,
    ) {}

    /**
     * The attendance policy the workspace has configured, over the defaults.
     *
     * @return array{workday_start: string, workday_hours: int, late_grace_minutes: int}
     */
    public function settings(SuiteContext $context): array
    {
        $stored = $context->settings('people', self::DEFAULTS);

        return [
            'workday_start' => $this->clock($stored['workday_start'] ?? self::DEFAULTS['workday_start']),
            'workday_hours' => max(1, (int) ($stored['workday_hours'] ?? self::DEFAULTS['workday_hours'])),
            'late_grace_minutes' => max(0, (int) ($stored['late_grace_minutes'] ?? 0)),
        ];
    }

    public function timezone(SuiteContext $context): string
    {
        return $context->workspace()->timezone ?: 'UTC';
    }

    public function today(SuiteContext $context): string
    {
        return now($this->timezone($context))->toDateString();
    }

    /**
     * Every employed person for one local day, with their record and what it means.
     *
     * `window` is the bound the day was cut on and `settings` the rule each row was
     * judged by, both returned with the counts rather than left to be re-derived: a
     * screen and the built-in guide that explains that screen then quote one answer.
     *
     * @return array{date: string, window: array{timezone: string, from: string, to: string}, settings: array<string, mixed>, rows: list<array<string, mixed>>, counts: array<string, int>}
     */
    public function day(SuiteContext $context, ?string $date = null): array
    {
        $tz = $this->timezone($context);
        $day = $this->localDay($date, $tz);
        $settings = $this->settings($context);

        $employees = EmployeeProfile::query()
            ->with(['user', 'department', 'branch'])
            ->where(function ($query) use ($day): void {
                $query->whereIn('status', [EmployeeProfile::STATUS_ACTIVE, EmployeeProfile::STATUS_ON_LEAVE, EmployeeProfile::STATUS_SUSPENDED])
                    ->orWhere(fn ($resigned) => $resigned->whereNotNull('resigned_on')->whereDate('resigned_on', '>=', $day->toDateString()));
            })
            ->where(fn ($query) => $query->whereNull('hired_at')->orWhereDate('hired_at', '<=', $day->toDateString()))
            ->orderBy('id')
            ->get();

        $records = AttendanceRecord::query()
            ->whereBetween('checked_in_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->get()
            ->keyBy('employee_profile_id');

        $onLeave = collect($this->leaves->approvedOn($day->toDateString())['employee_ids'])->flip();

        $today = $this->today($context);
        $rows = $employees->map(function (EmployeeProfile $employee) use ($records, $onLeave, $day, $settings, $today, $tz): array {
            $record = $records->get($employee->id);
            $late = $record ? $this->lateMinutes($record, $day, $settings, $tz) : 0;
            $leave = $onLeave->has($employee->id);

            $status = match (true) {
                $leave => 'on_leave',
                $record !== null => $late > 0 ? 'late' : 'present',
                $day->toDateString() < $today => 'absent',
                default => 'not_in',
            };

            return [
                'employee' => $employee,
                'record_id' => $record?->id,
                'status' => $status,
                'checked_in_at' => $record?->checked_in_at,
                'checked_out_at' => $record?->checked_out_at,
                'late_minutes' => $late,
                'worked_minutes' => $record?->checked_out_at ? (int) $record->checked_in_at->diffInMinutes($record->checked_out_at) : null,
                'source' => $record?->source ?: ($record ? AttendanceRecord::SOURCE_WEB : null),
                'note' => $record?->note,
            ];
        })->values()->all();

        return [
            'date' => $day->toDateString(),
            'window' => [
                'timezone' => $tz,
                'from' => $day->copy()->startOfDay()->utc()->toDateTimeString(),
                'to' => $day->copy()->endOfDay()->utc()->toDateTimeString(),
            ],
            'settings' => $settings,
            'rows' => $rows,
            'counts' => $this->count($rows),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public function count(array $rows): array
    {
        $counts = [
            'total' => count($rows),
            'present' => 0,
            'late' => 0,
            'on_leave' => 0,
            'absent' => 0,
            'not_in' => 0,
            'checked_in' => 0,
        ];

        foreach ($rows as $row) {
            $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
            if ($row['checked_in_at'] !== null && $row['checked_out_at'] === null) {
                $counts['checked_in']++;
            }
        }

        return $counts;
    }

    /**
     * A check-in or correction typed by an HR manager for one local day.
     *
     * A day holds at most one record: a second mark corrects the first rather
     * than stacking a second shift on the same date.
     *
     * @param  array{employee_profile_id: int, date: string, checked_in: string, checked_out?: string|null, note?: string|null}  $data
     */
    public function mark(SuiteContext $context, EmployeeProfile $employee, array $data): AttendanceRecord
    {
        $tz = $this->timezone($context);
        $day = $this->localDay($data['date'], $tz);
        $in = $this->moment($day, $data['checked_in'], $tz);
        $out = filled($data['checked_out'] ?? null) ? $this->moment($day, (string) $data['checked_out'], $tz) : null;

        if ($out !== null && $out->lessThanOrEqualTo($in)) {
            throw ValidationException::withMessages(['checked_out' => ['Check-out must be after check-in.']]);
        }
        if ($in->isFuture()) {
            throw ValidationException::withMessages(['checked_in' => ['Attendance cannot be marked in the future.']]);
        }

        $existing = AttendanceRecord::query()
            ->where('employee_profile_id', $employee->id)
            ->whereBetween('checked_in_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->first();

        $record = $existing ?: new AttendanceRecord(['employee_profile_id' => $employee->id]);
        $record->fill([
            'checked_in_at' => $in->utc(),
            'checked_out_at' => $out?->utc(),
            'source' => AttendanceRecord::SOURCE_MANUAL,
            'note' => $data['note'] ?? null,
        ])->save();

        return $record;
    }

    /**
     * Minutes past the scheduled start, after the configured grace.
     *
     * @param  array{workday_start: string, late_grace_minutes: int}  $settings
     */
    public function lateMinutes(AttendanceRecord $record, Carbon $day, array $settings, string $tz): int
    {
        $scheduled = Carbon::parse($day->toDateString().' '.$settings['workday_start'], $tz)
            ->addMinutes((int) $settings['late_grace_minutes']);
        $actual = $record->checked_in_at->copy()->setTimezone($tz);

        return $actual->greaterThan($scheduled) ? (int) $scheduled->diffInMinutes($actual) : 0;
    }

    public function localDay(?string $date, string $tz): Carbon
    {
        if (! $date) {
            return now($tz)->startOfDay();
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw ValidationException::withMessages(['date' => ['Use a date like 2026-11-20.']]);
        }

        return Carbon::parse($date, $tz)->startOfDay();
    }

    private function moment(Carbon $day, string $time, string $tz): Carbon
    {
        if (! preg_match('/^\d{2}:\d{2}$/', $time)) {
            throw ValidationException::withMessages(['checked_in' => ['Use a time like 09:00.']]);
        }

        return Carbon::parse($day->toDateString().' '.$time, $tz);
    }

    private function clock(mixed $value): string
    {
        return is_string($value) && preg_match('/^\d{2}:\d{2}$/', $value) ? $value : self::DEFAULTS['workday_start'];
    }
}
