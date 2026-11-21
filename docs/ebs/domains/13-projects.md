# Domain 13 — Project Management

> Design doc. Design-only in Phase 1 (timesheet facts already exist).

## 1. Scope

Projects, tasks, timesheets, project billing.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `crm_activities` (kind task) | Lightweight task/interaction facts |
| `hire_job_sessions` | Gig-work session facts (hours worked) |
| `bookings` | Booking surface (distinct concern — do not merge) |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `projects` | Project headers | `workspace_id`, `name`, `status`, `member_id` (manager), `starts_on`, `ends_on`, `budget` |
| `project_members` | Team per project | `project_id`, `member_id`, `role` |
| `project_tasks` | Task tree | `project_id`, `parent_id` (self), `title`, `assignee_member_id`, `status`, `due_at`, `priority` |
| `project_timesheets` | Time entries | `workspace_id`, `project_id`, `task_id` (nullable), `member_id`, `spent_on` (date), `minutes`, `source` (manual|hire_job_session) |
| `project_milestones` | Checkpoints | `project_id`, `name`, `due_at`, `completed_at` |
| `project_billings` | Invoice bridges | `project_id`, `document_id` (Books), `period_start`, `period_end`, `amount` |

## 4. Rules

- Timesheet rows may import from `hire_job_sessions` (source field provenance) — one
  import, never dual-maintained hours.
- Billing posts Books documents through `project_billings`; a period can be billed once
  (unique `(project_id, period_start, period_end)`).
- Task completion may trigger workflows (`task` subject registration).
