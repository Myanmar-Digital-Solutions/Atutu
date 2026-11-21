# Domain 9 — HRMS

> Design doc. Conforms to `PLATFORM_MAP.md` §10. The core anchor
> (`employee_profiles`, org structure) is Phase 1 foundation code.

## 1. Scope

Employee records, hiring marketplace, attendance/leave, payroll (design).

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `employee_profiles` | Per `(workspace_id, user_id)` HRMS anchor — Phase 1 core |
| `job_categories`, `job_listings`, `job_applications`, `job_matches`, `job_reviews` | Hiring marketplace |
| `hire_job_sessions` | Gig work sessions (timesheet fact source for Projects) |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `hr_attendance_records` | Check-in/out facts | `workspace_id`, `employee_profile_id`, `checked_in_at`, `checked_out_at`, `source` |
| `hr_leave_types` | Policy catalogue | `workspace_id`, `name`, `annual_days`, `paid` |
| `hr_leave_requests` | Employee leave with approval subject | `employee_profile_id`, `leave_type_id`, `from_date`, `to_date`, `status` |
| `hr_shifts` | Roster | `workspace_id`, `branch_id`, `starts_at`, `ends_at`, `member_id` |
| `hr_salary_structures` | Pay components per employee (design) | `employee_profile_id`, `components` JSON, `effective_from` |
| `hr_payroll_runs` | Monthly run (design) | `workspace_id`, `period_start`, `period_end`, `status`, approval-gated |
| `hr_payroll_payslips` | Per-employee result (design) | `payroll_run_id`, `employee_profile_id`, `gross`, `deductions`, `net` |

## 4. Rules

- Payroll posting creates Books journal documents (salary expense) — HR never writes
  ledger rows directly; the run is approval-gated (`approvals`) before posting.
- Payroll numbers are minor units; currency is the workspace currency.
- Attendance/leave subjects register in `SuiteSubjects` so workflows (auto-approve short
  leaves, notify admins) work without custom code.
