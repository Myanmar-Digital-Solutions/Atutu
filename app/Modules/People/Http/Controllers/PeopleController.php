<?php

namespace App\Modules\People\Http\Controllers;

use App\Modules\Authorization\Support\PermissionResolver;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\EmployeeProfile;
use App\Modules\People\Models\AttendanceRecord;
use App\Modules\People\Models\LeaveRequest;
use App\Modules\People\Models\LeaveType;
use App\Modules\People\Services\AttendanceService;
use App\Modules\People\Services\LeaveService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PeopleController extends Controller
{
    public function dashboard(SuiteContext $context, AttendanceService $attendance, LeaveService $leaves): JsonResponse
    {
        $employee = $this->ownEmployee($context);
        $canView = $this->allowed($context, 'employees.view');
        $canReview = $this->allowed($context, 'leave.review');
        $canViewAttendance = $this->allowed($context, 'attendance.view');
        $tz = $attendance->timezone($context);
        $today = $attendance->today($context);
        $day = $canViewAttendance ? $attendance->day($context, $today) : null;
        $onLeave = $leaves->approvedOn($today);

        return $this->reply([
            'employee' => $employee ? $this->employeePayload($employee) : null,
            'can_view_employees' => $canView,
            'can_manage_employees' => $this->allowed($context, 'employees.manage'),
            'can_review_leave' => $canReview,
            'can_manage_leave_types' => $this->allowed($context, 'leave.types.manage'),
            'can_view_attendance' => $canViewAttendance,
            'can_manage_attendance' => $this->allowed($context, 'attendance.manage'),
            'checked_in' => $employee ? AttendanceRecord::query()->where('employee_profile_id', $employee->id)->whereNull('checked_out_at')->exists() : false,
            'summary' => $canView ? [
                'headcount' => EmployeeProfile::query()->where('status', EmployeeProfile::STATUS_ACTIVE)->count(),
                'on_leave' => $onLeave['count'],
                'on_leave_window' => $onLeave['predicate'],
                'pending_leave' => $canReview ? LeaveRequest::query()->where('status', 'pending')->count() : null,
            ] : null,
            'attendance' => $day ? ['date' => $day['date'], 'settings' => $day['settings'], 'timezone' => $tz, 'counts' => $day['counts']] : null,
            'leave' => $canView ? $this->leaveBreakdown($tz) : null,
            'milestones' => $canView ? $this->milestones($tz) : null,
            'headcount' => $canView ? $this->headcountSplit() : null,
        ]);
    }

    public function employees(Request $request, SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $this->requirePermission($context, 'employees.view');
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', 'nullable', Rule::in([EmployeeProfile::STATUS_ACTIVE, EmployeeProfile::STATUS_ON_LEAVE, EmployeeProfile::STATUS_SUSPENDED, EmployeeProfile::STATUS_OFFBOARDED])],
            'employment_type' => ['sometimes', 'nullable', Rule::in(EmployeeProfile::TYPES)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $audit->log('people.employees.view', subject: $context->workspace(), metadata: ['workspace_id' => $context->id()]);

        $query = EmployeeProfile::query()
            ->with(['user', 'department', 'branch', 'manager.user'])
            ->orderBy('id');

        if (filled($filters['department_id'] ?? null)) {
            $query->where('department_id', (int) $filters['department_id']);
        }
        if (filled($filters['branch_id'] ?? null)) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', $filters['status']);
        }
        if (filled($filters['employment_type'] ?? null)) {
            $query->where('employment_type', $filters['employment_type']);
        }

        if (filled($filters['q'] ?? null)) {
            // Names and emails are encrypted at rest, so the term is matched after
            // decryption. A workspace's roster is a seat-sized list, not a table scan.
            $term = mb_strtolower(trim((string) $filters['q']));
            $page = max(1, (int) ($filters['page'] ?? 1));
            $all = $query->get()->filter(function (EmployeeProfile $employee) use ($term): bool {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $employee->employee_code,
                    $employee->job_title,
                    $employee->local_name,
                    $employee->known_as,
                    $employee->user?->name,
                    $employee->user?->email,
                ])));

                return str_contains($haystack, $term);
            })->values();

            return $this->reply([
                'employees' => $all->slice(($page - 1) * 50, 50)->map(fn ($row) => $this->employeePayload($row))->values(),
                'page' => $page,
                'has_more' => $all->count() > $page * 50,
            ]);
        }

        $rows = $query->simplePaginate(100);

        return $this->reply([
            'employees' => collect($rows->items())->map(fn ($row) => $this->employeePayload($row)),
            'page' => $rows->currentPage(),
            'has_more' => $rows->hasMorePages(),
        ]);
    }

    public function showEmployee(SuiteContext $context, AuditLogger $audit, int $employee): JsonResponse
    {
        $row = EmployeeProfile::query()->with(['user', 'department', 'branch', 'manager.user'])->whereKey($employee)->firstOrFail();

        if ((int) $row->user_id !== (int) $context->member()->user_id) {
            $this->requirePermission($context, 'employees.view');
        }
        $audit->log('people.employee.viewed', subject: $row, metadata: ['workspace_id' => $context->id()]);

        $year = (int) now($context->workspace()->timezone ?: 'UTC')->year;
        $balances = app(LeaveService::class)->balances($context, $row->id, $year);

        $recent = AttendanceRecord::query()
            ->where('employee_profile_id', $row->id)
            ->orderByDesc('checked_in_at')
            ->limit(10)
            ->get();
        $monthAgo = now()->subDays(30);
        $lastMonth = AttendanceRecord::query()
            ->where('employee_profile_id', $row->id)
            ->where('checked_in_at', '>=', $monthAgo)
            ->get();

        return $this->reply([
            'employee' => $this->employeePayload($row),
            'timezone' => $context->workspace()->timezone ?: 'UTC',
            'leave_balances' => $balances['rows'][0]['types'] ?? [],
            'attendance' => [
                'last_30_days' => $lastMonth->count(),
                'hours_last_30_days' => round($lastMonth->sum(fn (AttendanceRecord $record) => $record->checked_out_at ? $record->checked_in_at->diffInMinutes($record->checked_out_at) : 0) / 60, 1),
                'open' => $recent->contains(fn (AttendanceRecord $record) => $record->checked_out_at === null),
                'recent' => $recent->map(fn (AttendanceRecord $record) => $this->attendancePayload($record))->values()->all(),
            ],
        ]);
    }

    public function createEmployee(Request $request, SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $this->requirePermission($context, 'employees.manage');
        $data = $request->validate($this->employeeRules($context));
        unset($data['status']);
        $employee = BusinessSchema::transaction(function () use ($context, $data) {
            $member = SuiteMember::query()->where('workspace_id', $context->id())->whereKey($data['member_id'])->lockForUpdate()->firstOrFail();
            if ($member->status !== SuiteMember::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['member_id' => ['Choose an active workspace member.']]);
            }
            if (EmployeeProfile::query()->where('user_id', $member->user_id)->exists()) {
                throw ValidationException::withMessages(['member_id' => ['This member already has an employee profile.']]);
            }

            return EmployeeProfile::query()->create($data + [
                'user_id' => $member->user_id,
                'status' => EmployeeProfile::STATUS_ACTIVE,
            ]);
        });
        $audit->log('people.employee.created', subject: $employee, metadata: ['workspace_id' => $context->id()]);

        return $this->reply(['employee' => $this->employeePayload($employee->load('user', 'department', 'branch', 'manager.user'))], 201);
    }

    public function updateEmployee(Request $request, SuiteContext $context, AuditLogger $audit, int $employee): JsonResponse
    {
        $this->requirePermission($context, 'employees.manage');
        $row = EmployeeProfile::query()->whereKey($employee)->firstOrFail();
        $data = $request->validate($this->employeeRules($context, $row));

        $this->assertDatesCoherent($row, $data);

        if (($data['status'] ?? null) === EmployeeProfile::STATUS_OFFBOARDED && blank($data['resigned_on'] ?? $row->resigned_on)) {
            $data['resigned_on'] = now($context->workspace()->timezone ?: 'UTC')->toDateString();
        }

        $row->fill($data)->save();
        $audit->log('people.employee.updated', subject: $row, metadata: ['workspace_id' => $context->id(), 'fields' => array_keys($data)]);

        return $this->reply(['employee' => $this->employeePayload($row->load('user', 'department', 'branch', 'manager.user'))]);
    }

    public function options(SuiteContext $context): JsonResponse
    {
        $this->requirePermission($context, 'employees.view');

        return $this->reply([
            'departments' => Department::query()->where('status', Department::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
            'branches' => Branch::query()->where('status', Branch::STATUS_ACTIVE)->orderBy('name')->get(['id', 'name']),
            'members' => SuiteMember::query()->with('user')->where('workspace_id', $context->id())->where('status', SuiteMember::STATUS_ACTIVE)->orderBy('id')->get()
                ->map(fn (SuiteMember $member) => ['id' => $member->id, 'name' => $member->user?->name, 'email' => $member->user?->email]),
        ]);
    }

    public function attendance(Request $request, SuiteContext $context, AuditLogger $audit, AttendanceService $attendance): JsonResponse
    {
        $request->validate([
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $employee = $this->ownEmployee($context);
        $canView = $this->allowed($context, 'attendance.view');
        $audit->log('people.attendance.view', subject: $context->workspace(), metadata: ['workspace_id' => $context->id(), 'team' => $canView]);

        if ($canView) {
            $day = $attendance->day($context, $request->query('date'));

            return $this->reply([
                'mode' => 'team',
                'date' => $day['date'],
                'settings' => $day['settings'],
                'timezone' => $attendance->timezone($context),
                'counts' => $day['counts'],
                'rows' => collect($day['rows'])->map(fn (array $row) => [
                    'employee' => $this->employeePayload($row['employee']),
                    'record_id' => $row['record_id'],
                    'status' => $row['status'],
                    'checked_in_at' => $row['checked_in_at']?->toIso8601String(),
                    'checked_out_at' => $row['checked_out_at']?->toIso8601String(),
                    'late_minutes' => $row['late_minutes'],
                    'worked_minutes' => $row['worked_minutes'],
                    'source' => $row['source'],
                    'note' => $row['note'],
                ]),
            ]);
        }

        $rows = AttendanceRecord::query()
            ->with('employee.user')
            ->where('employee_profile_id', $employee?->id ?? 0)
            ->latest('checked_in_at')
            ->orderByDesc('id')
            ->simplePaginate(100);

        return $this->reply([
            'mode' => 'self',
            'timezone' => $attendance->timezone($context),
            'records' => collect($rows->items())->map(fn ($row) => [
                'id' => $row->id,
                'employee' => $this->employeePayload($row->employee),
                'checked_in_at' => $row->checked_in_at->toIso8601String(),
                'checked_out_at' => $row->checked_out_at?->toIso8601String(),
                'worked_minutes' => $row->checked_out_at ? (int) $row->checked_in_at->diffInMinutes($row->checked_out_at) : null,
                'source' => $row->source,
                'note' => $row->note,
            ]),
            'page' => $rows->currentPage(),
            'has_more' => $rows->hasMorePages(),
        ]);
    }

    public function markAttendance(Request $request, SuiteContext $context, AuditLogger $audit, AttendanceService $attendance): JsonResponse
    {
        $this->requirePermission($context, 'attendance.manage');
        $data = $request->validate([
            'employee_profile_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'checked_in' => ['required', 'date_format:H:i'],
            'checked_out' => ['nullable', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $employee = EmployeeProfile::query()->whereKey($data['employee_profile_id'])->firstOrFail();

        $record = BusinessSchema::transaction(fn () => $attendance->mark($context, $employee, $data));
        $audit->log('people.attendance.marked', subject: $record, metadata: ['workspace_id' => $context->id(), 'employee_profile_id' => $employee->id]);

        return $this->reply(['record' => $this->attendancePayload($record->load('employee.user'))], 201);
    }

    public function updateAttendanceSettings(Request $request, SuiteContext $context, AuditLogger $audit, AttendanceService $attendance): JsonResponse
    {
        $this->requirePermission($context, 'attendance.manage');
        $data = $request->validate([
            'workday_start' => ['required', 'date_format:H:i'],
            'workday_hours' => ['required', 'integer', 'min:1', 'max:24'],
            'late_grace_minutes' => ['required', 'integer', 'min:0', 'max:'.AttendanceService::MAX_GRACE_MINUTES],
        ]);
        $context->putSettings('people', $data);
        $audit->log('people.attendance.settings', subject: $context->workspace(), metadata: ['workspace_id' => $context->id()] + $data);

        return $this->reply(['settings' => $attendance->settings($context)]);
    }

    public function checkIn(SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $employee = $this->activeEmployee($context);
        $record = BusinessSchema::transaction(function () use ($employee) {
            $lockedEmployee = EmployeeProfile::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedEmployee->status === EmployeeProfile::STATUS_ACTIVE, 403, 'An active employee profile is required.');
            if (AttendanceRecord::query()->where('employee_profile_id', $employee->id)->whereNull('checked_out_at')->exists()) {
                throw ValidationException::withMessages(['attendance' => ['You are already checked in.']]);
            }

            return AttendanceRecord::query()->create([
                'employee_profile_id' => $employee->id,
                'checked_in_at' => now(),
                'source' => AttendanceRecord::SOURCE_WEB,
            ]);
        });
        $audit->log('people.attendance.checked_in', subject: $record, metadata: ['workspace_id' => $context->id()]);

        return $this->reply(['id' => $record->id], 201);
    }

    public function checkOut(SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $employee = $this->activeEmployee($context);
        $record = BusinessSchema::transaction(function () use ($employee) {
            $lockedEmployee = EmployeeProfile::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedEmployee->status === EmployeeProfile::STATUS_ACTIVE, 403, 'An active employee profile is required.');
            $record = AttendanceRecord::query()->where('employee_profile_id', $employee->id)->whereNull('checked_out_at')->first();
            if (! $record) {
                throw ValidationException::withMessages(['attendance' => ['You are not checked in.']]);
            }
            $record->checked_out_at = now();
            $record->save();

            return $record;
        });
        $audit->log('people.attendance.checked_out', subject: $record, metadata: ['workspace_id' => $context->id()]);

        return $this->reply(['id' => $record->id]);
    }

    public function leaveTypes(Request $request, SuiteContext $context): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive') && $this->allowed($context, 'leave.types.manage');

        return $this->reply(['types' => LeaveType::query()
            ->when(! $includeInactive, fn ($query) => $query->where('is_active', true))
            ->orderBy('name')
            ->get(['id', 'name', 'paid', 'annual_allowance', 'is_active'])]);
    }

    public function createLeaveType(Request $request, SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $this->requirePermission($context, 'leave.types.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('business.hr_leave_types', 'name')->where('workspace_id', $context->id())],
            'paid' => ['required', 'boolean'],
            'annual_allowance' => ['nullable', 'integer', 'min:0', 'max:366'],
        ]);
        $type = LeaveType::query()->create($data);
        $audit->log('people.leave_type.created', subject: $type, metadata: ['workspace_id' => $context->id()]);

        return $this->reply(['type' => $this->leaveTypePayload($type)], 201);
    }

    public function updateLeaveType(Request $request, SuiteContext $context, AuditLogger $audit, int $type): JsonResponse
    {
        $this->requirePermission($context, 'leave.types.manage');
        $row = LeaveType::query()->whereKey($type)->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('business.hr_leave_types', 'name')->where('workspace_id', $context->id())->ignore($row->id)],
            'paid' => ['sometimes', 'required', 'boolean'],
            'annual_allowance' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:366'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);
        $row->fill($data)->save();
        $audit->log('people.leave_type.updated', subject: $row, metadata: ['workspace_id' => $context->id(), 'fields' => array_keys($data)]);

        return $this->reply(['type' => $this->leaveTypePayload($row)]);
    }

    public function leaves(Request $request, SuiteContext $context, AuditLogger $audit): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $employee = $this->ownEmployee($context);
        $canReview = $this->allowed($context, 'leave.review');
        $query = LeaveRequest::query()->with('employee.user', 'type')->latest('id');
        if (! $canReview) {
            $query->where('employee_profile_id', $employee?->id ?? 0);
        }
        if (filled($request->query('status'))) {
            $query->where('status', $request->query('status'));
        }
        $audit->log('people.leave.view', subject: $context->workspace(), metadata: ['workspace_id' => $context->id(), 'team' => $canReview]);
        $rows = $query->simplePaginate(100);

        return $this->reply(['requests' => collect($rows->items())->map(fn ($row) => $this->leavePayload($row, $context)), 'page' => $rows->currentPage(), 'has_more' => $rows->hasMorePages()]);
    }

    public function leaveBalances(Request $request, SuiteContext $context, LeaveService $leave): JsonResponse
    {
        $request->validate(['year' => ['sometimes', 'nullable', 'integer'], 'employee_id' => ['sometimes', 'nullable', 'integer']]);
        $employee = $this->ownEmployee($context);
        $canReview = $this->allowed($context, 'leave.review');
        $requested = $request->query('employee_id');

        if ($requested !== null && $requested !== '') {
            $id = (int) $requested;
            $isSelf = $employee !== null && (int) $employee->id === $id;
            abort_unless($isSelf || $canReview, 403, 'Your People role does not permit this action.');
            $employeeId = $id;
        } else {
            abort_unless($canReview || $employee !== null, 403, 'An employee profile is required to read leave balances.');
            $employeeId = $canReview ? null : $employee?->id;
        }

        return $this->reply([
            'can_view_team' => $canReview,
            'balances' => $leave->balances($context, $employeeId, filled($request->query('year')) ? (int) $request->query('year') : null),
        ]);
    }

    public function createLeave(Request $request, SuiteContext $context, AuditLogger $audit, LeaveService $leaves): JsonResponse
    {
        $employee = $this->activeEmployee($context);
        $data = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('business.hr_leave_types', 'id')->where('workspace_id', $context->id())->where('is_active', true)],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $from = Carbon::parse($data['from_date'])->startOfDay();
        $to = Carbon::parse($data['to_date'])->startOfDay();
        if ($from->diffInDays($to) > 365) {
            throw ValidationException::withMessages(['to_date' => ['A request cannot span more than 366 days.']]);
        }
        $type = LeaveType::query()->whereKey($data['leave_type_id'])->firstOrFail();

        $leave = BusinessSchema::transaction(function () use ($employee, $data, $leaves, $type, $from, $to) {
            $lockedEmployee = EmployeeProfile::query()->whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedEmployee->status === EmployeeProfile::STATUS_ACTIVE, 403, 'An active employee profile is required.');
            $leaves->assertNoOverlap($lockedEmployee, $from, $to);
            $leaves->assertWithinAllowance($lockedEmployee, $type, $from, $to);

            return LeaveRequest::query()->create($data + ['employee_profile_id' => $employee->id, 'status' => 'pending']);
        });
        $audit->log('people.leave.requested', subject: $leave, metadata: ['workspace_id' => $context->id()]);

        return $this->reply(['request' => $this->leavePayload($leave->load('employee.user', 'type'), $context)], 201);
    }

    public function reviewLeave(Request $request, SuiteContext $context, AuditLogger $audit, LeaveService $leaves, int $leave): JsonResponse
    {
        $this->requirePermission($context, 'leave.review');
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'rejected'])]]);
        $row = BusinessSchema::transaction(function () use ($context, $leave, $data, $leaves) {
            $row = LeaveRequest::query()->with('employee.user', 'type')->whereKey($leave)->lockForUpdate()->firstOrFail();
            abort_if((int) $row->employee->user_id === (int) $context->member()->user_id, 403, 'You cannot review your own request.');
            if ($row->status !== 'pending') {
                throw ValidationException::withMessages(['status' => ['Only pending requests can be reviewed.']]);
            }
            if ($data['status'] === 'approved') {
                $leaves->assertNoOverlap($row->employee, $row->from_date, $row->to_date, ['approved'], $row->id);
            }
            $row->fill(['status' => $data['status'], 'reviewed_by_member_id' => $context->member()->id, 'reviewed_at' => now()])->save();

            return $row;
        });
        $audit->log('people.leave.reviewed', subject: $row, metadata: ['workspace_id' => $context->id(), 'status' => $row->status]);

        return $this->reply(['request' => $this->leavePayload($row, $context)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeRules(SuiteContext $context, ?EmployeeProfile $existing = null): array
    {
        $ignoreUser = $existing?->user_id;

        return [
            'member_id' => array_filter([
                $existing ? 'sometimes' : 'required',
                'integer',
                Rule::exists('suite_members', 'id')->where('workspace_id', $context->id())->where('status', SuiteMember::STATUS_ACTIVE),
            ]),
            'employee_code' => ['nullable', 'string', 'max:40', Rule::unique('business.employee_profiles', 'employee_code')->where('workspace_id', $context->id())->ignore($existing?->id)],
            'job_title' => ['nullable', 'string', 'max:120'],
            'job_grade' => ['nullable', 'string', 'max:40'],
            'local_name' => ['nullable', 'string', 'max:120'],
            'known_as' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'gender' => ['nullable', Rule::in(EmployeeProfile::GENDERS)],
            'home_address' => ['nullable', 'string', 'max:1000'],
            'nationality' => ['nullable', 'string', 'max:64'],
            'department_id' => ['nullable', 'integer', Rule::exists('business.organization_departments', 'id')->where('workspace_id', $context->id())],
            'branch_id' => ['nullable', 'integer', Rule::exists('business.organization_branches', 'id')->where('workspace_id', $context->id())],
            'reports_to_member_id' => ['nullable', 'integer', Rule::exists('suite_members', 'id')->where('workspace_id', $context->id())],
            'employment_type' => [$existing ? 'sometimes' : 'required', Rule::in(EmployeeProfile::TYPES)],
            'hired_at' => ['nullable', 'date_format:Y-m-d'],
            'probation_end_on' => ['nullable', 'date_format:Y-m-d'],
            'contract_start_on' => ['nullable', 'date_format:Y-m-d'],
            'contract_end_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contract_start_on'],
            'resigned_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in([EmployeeProfile::STATUS_ACTIVE, EmployeeProfile::STATUS_ON_LEAVE, EmployeeProfile::STATUS_SUSPENDED, EmployeeProfile::STATUS_OFFBOARDED])],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertDatesCoherent(EmployeeProfile $row, array $data): void
    {
        $hired = $data['hired_at'] ?? $row->hired_at?->toDateString();
        $probation = $data['probation_end_on'] ?? $row->probation_end_on?->toDateString();
        $contractStart = $data['contract_start_on'] ?? $row->contract_start_on?->toDateString();
        $contractEnd = $data['contract_end_on'] ?? $row->contract_end_on?->toDateString();

        if ($hired && $probation && $probation < $hired) {
            throw ValidationException::withMessages(['probation_end_on' => ['Probation cannot end before the joining date.']]);
        }
        if ($contractStart && $contractEnd && $contractEnd < $contractStart) {
            throw ValidationException::withMessages(['contract_end_on' => ['The contract cannot end before it starts.']]);
        }
    }

    private function allowed(SuiteContext $context, string $permission): bool
    {
        return SuiteAccess::allows($context->member(), SuiteApps::PEOPLE, SuiteAccess::ACTION_MANAGE)
            && app(PermissionResolver::class)->permits($context->member(), SuiteApps::PEOPLE, $permission);
    }

    private function requirePermission(SuiteContext $context, string $permission): void
    {
        abort_unless($this->allowed($context, $permission), 403, 'Your People role does not permit this action.');
    }

    private function ownEmployee(SuiteContext $context): ?EmployeeProfile
    {
        return EmployeeProfile::query()->with(['user', 'department', 'branch', 'manager.user'])->where('user_id', $context->member()->user_id)->first();
    }

    private function activeEmployee(SuiteContext $context): EmployeeProfile
    {
        $employee = $this->ownEmployee($context);
        abort_unless($employee && $employee->status === EmployeeProfile::STATUS_ACTIVE, 403, 'An active employee profile is required.');

        return $employee;
    }

    /**
     * @return array<string, mixed>
     */
    private function employeePayload(EmployeeProfile $employee): array
    {
        $today = now();

        return [
            'id' => $employee->id,
            'user_id' => $employee->user_id,
            'name' => $employee->user?->name,
            'email' => $employee->user?->email,
            'avatar_url' => $employee->user?->avatar_url,
            'employee_code' => $employee->employee_code,
            'job_title' => $employee->job_title,
            'job_grade' => $employee->job_grade,
            'local_name' => $employee->local_name,
            'known_as' => $employee->known_as,
            'phone' => $employee->phone ?: $employee->user?->phone,
            'date_of_birth' => $employee->date_of_birth?->toDateString() ?: $employee->user?->date_of_birth?->toDateString(),
            'gender' => $employee->gender ?: $employee->user?->gender,
            'home_address' => $employee->home_address,
            'nationality' => $employee->nationality,
            'department' => $employee->department ? ['id' => $employee->department->id, 'name' => $employee->department->name] : null,
            'branch' => $employee->branch ? ['id' => $employee->branch->id, 'name' => $employee->branch->name] : null,
            'manager' => $employee->manager ? ['id' => $employee->manager->id, 'name' => $employee->manager->user?->name] : null,
            'employment_type' => $employee->employment_type,
            'hired_at' => $employee->hired_at?->toDateString(),
            'probation_end_on' => $employee->probation_end_on?->toDateString(),
            'contract_start_on' => $employee->contract_start_on?->toDateString(),
            'contract_end_on' => $employee->contract_end_on?->toDateString(),
            'resigned_on' => $employee->resigned_on?->toDateString(),
            'status' => $employee->status,
            'age' => $employee->date_of_birth ? (int) floor($employee->date_of_birth->diffInYears($today)) : null,
            'service_years' => $employee->hired_at ? (int) floor($employee->hired_at->diffInYears($today)) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function attendancePayload(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'employee' => $this->employeePayload($record->employee),
            'checked_in_at' => $record->checked_in_at->toIso8601String(),
            'checked_out_at' => $record->checked_out_at?->toIso8601String(),
            'worked_minutes' => $record->checked_out_at ? (int) $record->checked_in_at->diffInMinutes($record->checked_out_at) : null,
            'source' => $record->source,
            'note' => $record->note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function leavePayload(LeaveRequest $row, SuiteContext $context): array
    {
        return [
            'id' => $row->id,
            'employee' => $this->employeePayload($row->employee),
            'type' => $row->type->name,
            'leave_type_id' => $row->leave_type_id,
            'from_date' => $row->from_date->toDateString(),
            'to_date' => $row->to_date->toDateString(),
            'days' => (int) $row->from_date->startOfDay()->diffInDays($row->to_date->startOfDay()) + 1,
            'reason' => $row->reason,
            'status' => $row->status,
            'is_self' => (int) $row->employee->user_id === (int) $context->member()->user_id,
            'reviewed_at' => $row->reviewed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function leaveTypePayload(LeaveType $type): array
    {
        return $type->only(['id', 'name', 'paid', 'annual_allowance', 'is_active']);
    }

    /**
     * @return array<string, mixed>
     */
    private function leaveBreakdown(string $tz): array
    {
        $month = now($tz);
        $start = $month->copy()->startOfMonth()->startOfDay();
        $end = $month->copy()->endOfMonth()->startOfDay();

        $byType = [];
        $rows = LeaveRequest::query()
            ->with('type:id,name')
            ->where('status', 'approved')
            ->whereDate('from_date', '<=', $end->toDateString())
            ->whereDate('to_date', '>=', $start->toDateString())
            ->get(['leave_type_id', 'from_date', 'to_date']);

        foreach ($rows as $row) {
            $from = $row->from_date->copy()->startOfDay()->greaterThan($start) ? $row->from_date->copy()->startOfDay() : $start;
            $to = $row->to_date->copy()->startOfDay()->lessThan($end) ? $row->to_date->copy()->startOfDay() : $end;
            $days = $to->lessThan($from) ? 0 : (int) $from->diffInDays($to) + 1;
            $name = $row->type?->name ?? 'Leave';
            $byType[$name] = ($byType[$name] ?? 0) + $days;
        }
        arsort($byType);

        return [
            'month' => $start->format('Y-m'),
            'by_type' => collect($byType)->map(fn (int $days, string $name) => ['type' => $name, 'days' => $days])->values()->all(),
            'total_days' => array_sum($byType),
        ];
    }

    /**
     * Knowing whose birthday is this week is reading a profile, not running payroll.
     *
     * @return array<string, mixed>
     */
    private function milestones(string $tz): array
    {
        $today = now($tz)->startOfDay();
        $horizon = $today->copy()->addDays(60);
        $employees = EmployeeProfile::query()
            ->with('user')
            ->whereIn('status', [EmployeeProfile::STATUS_ACTIVE, EmployeeProfile::STATUS_ON_LEAVE])
            ->orderBy('id')
            ->get();

        $birthdays = [];
        $anniversaries = [];
        $probation = [];
        $contracts = [];

        foreach ($employees as $employee) {
            if ($employee->date_of_birth) {
                $occurrence = $employee->date_of_birth->copy()->setYear($today->year);
                if ($occurrence->month === $today->month) {
                    $birthdays[] = [
                        'employee' => $this->milestonePerson($employee),
                        'on' => $occurrence->toDateString(),
                        'years' => (int) floor($employee->date_of_birth->diffInYears($occurrence)),
                    ];
                }
            }

            if ($employee->hired_at) {
                $occurrence = $employee->hired_at->copy()->setYear($today->year);
                $years = (int) floor($employee->hired_at->diffInYears($occurrence));
                if ($occurrence->month === $today->month && $years >= 1) {
                    $anniversaries[] = ['employee' => $this->milestonePerson($employee), 'on' => $occurrence->toDateString(), 'years' => $years];
                }
            }

            if ($employee->probation_end_on && $employee->probation_end_on->between($today, $horizon)) {
                $probation[] = ['employee' => $this->milestonePerson($employee), 'on' => $employee->probation_end_on->toDateString()];
            }
            if ($employee->contract_end_on && $employee->contract_end_on->between($today, $horizon)) {
                $contracts[] = ['employee' => $this->milestonePerson($employee), 'on' => $employee->contract_end_on->toDateString()];
            }
        }

        return [
            'birthdays' => $birthdays,
            'anniversaries' => $anniversaries,
            'probation_ending' => $probation,
            'contract_ending' => $contracts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function milestonePerson(EmployeeProfile $employee): array
    {
        return [
            'id' => $employee->id,
            'name' => $employee->user?->name,
            'job_title' => $employee->job_title,
            'avatar_url' => $employee->user?->avatar_url,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function headcountSplit(): array
    {
        $employees = EmployeeProfile::query()
            ->with('department:id,name')
            ->where('status', EmployeeProfile::STATUS_ACTIVE)
            ->get(['id', 'department_id', 'gender']);

        $departments = [];
        $gender = ['male' => 0, 'female' => 0, 'other' => 0, 'unknown' => 0];

        foreach ($employees as $employee) {
            $name = $employee->department?->name ?? 'Unassigned';
            $departments[$name] = ($departments[$name] ?? 0) + 1;
            $key = in_array($employee->gender, EmployeeProfile::GENDERS, true) ? $employee->gender : 'unknown';
            $gender[$key]++;
        }
        arsort($departments);

        return [
            'by_department' => collect($departments)->map(fn (int $count, string $name) => ['department' => $name, 'count' => $count])->values()->all(),
            'by_gender' => $gender,
        ];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
