# Domain 12 — Business Intelligence & Analytics

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Centralized reporting over all applications. Analytics reads; it never writes into
business tables.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `ad_daily_metrics` | Metric fact source for campaign performance |
| `mini_app_event_logs` | Usage events (app, publisher/listener, actor, duration) |
| Analytics module services | Existing aggregation endpoints |
| `audit_logs` | Activity trail usable for adoption metrics |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `reports` | Saved report definitions | `workspace_id`, `name`, `subject_type`, `filters` (FilterGrammar JSON), `visualization`, `created_by_member_id`, `is_shared` |
| `report_snapshots` | Materialized result cache | `report_id`, `computed_at`, `payload` JSON |
| `dashboard_boards` | Dashboard layout | `workspace_id`, `name`, `widgets` JSON |
| `bi_metric_definitions` | Named KPI formulas | `workspace_id` (null = platform), `key`, `formula` JSON, `unit` |

## 4. Rules

- Reports execute through registered `SuiteSubjects` + `FilterGrammar` only — no
  arbitrary SQL from definitions (injection boundary).
- Snapshots are caches, always recomputable; business truth remains in the source tables.
- Cross-module aggregation happens in read-only services; MODULE_DEPENDENCIES.md forbids
  Analytics writing outside its own tables.
