# Domain 6 — Education (Learning)

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Course delivery, enrollment and progress for organizations teaching content.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `courses` | Course headers |
| `course_*` family | Lessons, enrollments, progress rows |
| `instructor_profiles` | Instructor capability records |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `learning_cohorts` | Scheduled class groups | `workspace_id`, `course_id`, `name`, `starts_on`, `ends_on`, `member_id` (lead instructor) |
| `learning_cohort_enrollments` | Cohort seats | `cohort_id`, `user_id`, `status`, `progress_percent` |
| `learning_sessions` | Live class schedule | `cohort_id`, `starts_at`, `ends_at`, `topic` |
| `learning_assignments` | Graded work | `course_id`, `title`, `max_score`, `due_at` |
| `learning_submissions` | Learner submissions | `assignment_id`, `user_id`, `score`, `attachment_id`, `status` |
| `learning_certificates` | Completion artifacts | `workspace_id`, `user_id`, `course_id`, `issued_at`, `reference` |

## 4. Rules

- Enrollment fees settle through the Wallet; certificates reference immutable completion
  facts (ADR-005 spirit: derived from verified completion only).
- Instructors map to `suite_members` seats; course management permissions ride the
  standard tier baseline (manager+).
