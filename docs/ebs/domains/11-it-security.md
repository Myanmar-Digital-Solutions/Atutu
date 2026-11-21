# Domain 11 — IT & Security

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Device fleet, security posture, scan results and admin tooling.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `devices`, `device_tokens`, `device_events`, `device_locations` | Device registry + lifecycle events + location history |
| `media_scans` | Media scan results |
| Security module services | Auth hardening, session controls |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `it_assets` | Asset inventory beyond phones | `workspace_id`, `kind`, `name`, `serial`, `assigned_member_id`, `status`, `purchase_date` |
| `it_asset_assignments` | Assignment history | `asset_id`, `member_id`, `assigned_at`, `returned_at` |
| `it_access_reviews` | Periodic permission audit | `workspace_id`, `scope` (app|workspace), `reviewed_by_member_id`, `findings` JSON |
| `security_incidents` | Reported incidents | `workspace_id`, `severity`, `title`, `status`, `detected_at`, `resolved_at` |
| `security_policy_documents` | Policy versions | `workspace_id`, `title`, `body`, `version`, `effective_at` |

## 4. Rules

- Device lifecycle stays event-sourced via `device_events`; `it_assets` links to devices
  where a hardware mapping exists but never merges the tables.
- Incident timelines reuse `audit_logs` correlation via `request_id`.
