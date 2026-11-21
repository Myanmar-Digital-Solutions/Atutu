# DATABASE_DESIGN.md — Atutu EBS foundation

> Conforms to `PLATFORM_MAP.md` (entity verdicts, duplication watchlist). This document
> covers engineering standards and the Phase 1 (Groups A–H) table inventory. Domain
> tables (Group I) are specified in `domains/` and their ERDs in `erd/`.

## 1. Typing standards

| Concern | Standard |
| --- | --- |
| Internal PK | `$table->id()` — BIGINT UNSIGNED |
| External identifiers | `reference`/token string or ULID columns; PKs never appear in URLs |
| Money | BIGINT **minor units** + `currency char(3)`; display Ks (MMK 1:1); ATT is the rail |
| Rates | DECIMAL with explicit scale (e.g. `rate_percent`); never FLOAT/DOUBLE near money |
| Dates | `date` for business dates (`issue_date`, `due_date`), `timestamp` for events (`*_at`) |
| Flexible config | JSON only where shape varies (`config`, `filters`, `metadata`, `app_roles`) |
| Long text | `text` for bodies/reports |
| PII | encrypted casts on write/read (see `SECURITY_ARCHITECTURE.md` §4) |

## 2. Tenancy and keys

- Every tenant-owned table: `workspace_id` FK → `suite_workspaces` `cascadeOnDelete`,
  including join tables (suite convention, keeps scope checks join-free).
- Composite indexes start with `workspace_id`; explicit index names ≤ 64 chars
  (`suite_plan_features_plan_app_key_index` style).
- Unique constraints encode business identity
  (`suite_permissions` `(app, key)`, `application_favorites` `(workspace_id, user_id, app)`,
  `usage_records` `(workspace_id, app, key, period_start)`,
  `organization_team_members` `(team_id, member_id)`).
- Soft deletes only where the domain already uses them; audit-bearing ledgers are
  immutable instead.

## 3. Migration conventions (ADR-006)

- Additive; `Schema::hasTable()` / `Schema::hasColumn()` guarded so the full set runs
  clean on fresh MySQL and on the SQLite test database.
- Dated after the existing head (`2027_03_19_000001…` for Phase 1).
- SQLite-compatible column/index subset only.
- Seeders are idempotent (upsert / firstOrCreate).

## 4. Group A — Core Platform (implemented Phase 1)

| Table | Source | Notes |
| --- | --- | --- |
| `suite_workspaces` | REUSE + EXTEND | + `legal_name`, `organization_code` (unique), `parent_workspace_id` self-FK |
| `suite_settings` | REUSE | `(workspace_id, app)` |
| `organization_branches` | NEW | nullable `branch_id` dimension for records |
| `organization_departments` | NEW | self-FK `parent_department_id` |
| `organization_teams` / `organization_team_members` | NEW | members → `suite_members.id` |
| `employee_profiles` | NEW | HRMS anchor, unique `(workspace_id, user_id)` |
| `suite_members` | REUSE + EXTEND | + `branch_id`, `department_id`, `employee_code` |
| `organization_invitations` | NEW | SHA-256 `token_hash`, expiry, role ≠ owner |

## 5. Group B — Identity and Permissions (implemented)

`suite_permissions` (catalogue, unique `(app, key)`), `suite_role_permissions`
(workspace grant matrix), `suite_user_permissions` (allow/deny + expiry),
`suite_module_permissions` (per-subject-type role floors), `suite_field_permissions`
(hidden/readonly per role), `suite_access_policies` (ordered JSON-condition rules).
Resolution semantics: `SECURITY_ARCHITECTURE.md` §3; catalogue in
`app/Modules/Authorization/Support/PermissionCatalog.php`, seeded by
`PermissionCatalogSeeder`.

## 6. Group C — Application Management (implemented)

`application_categories`, `mini_apps` + `application_category_id` (EXTEND),
`application_modules` (`(app, key, name, is_core)`), `organization_applications`
(enablement: `enabled`/`disabled`/`suspended`; registry is default-open until the first
row exists — then explicit mode), `application_favorites` (unique triple).

## 7. Group D — Subscription and Billing (implemented)

`suite_plans` (price minor units + currency), `suite_plan_features` (`(plan_id, app, key,
value/value_numeric)` — any feature row for an app implies the app is covered),
`suite_subscriptions` (one active per workspace; `payment_id` → Wallet-settled payment),
`suite_subscription_items` (add-ons), `suite_billing_invoices` +
`suite_billing_invoice_items` (commercial documents; not a ledger), `usage_records`
(metered counters, unique `(workspace_id, app, key, period_start)`).

## 8. Group E — Shared Business Data (implemented where NEW)

`accounting_parties` REUSE (customers/vendors master), `party_addresses` NEW,
`party_contact_channels` NEW (encrypted values), price lists NEW
(`price_lists`, `price_list_items` → `market_price_items`), everything else REUSE per
`PLATFORM_MAP.md` §6.

## 9. Group F — Communication (implemented where NEW)

`notification_preferences`, `message_templates` (kind email/sms/in-app; platform rows
have null `workspace_id`), `announcements`; streams/attachments/conversations REUSE.

## 10. Group G — Workflow and Automation (implemented)

`workflows`, `workflow_steps` (trigger/condition/action, `config` JSON),
`workflow_runs` (fingerprint idempotency), `workflow_run_logs`,
`approvals` + `approval_steps` + `approval_actions` (current_step_id indexed, no FK to
avoid circular delete), `scheduled_tasks`, `webhook_endpoints` (hashed secret),
`webhook_deliveries` + `endpoint_id`/`workspace_id` (EXTEND).
Flat rules (`suite_automations`) remain active; `WorkflowRunner` executes both shapes.

## 11. Group H — System Administration (implemented)

`integrations`, `integration_credentials` (encrypted), `api_logs` (opt-in sampling),
`import_jobs`, `export_jobs`, `data_retention_policies`; audit/system settings/tokens REUSE.

## 12. ERDs and DDL

- `erd/*.mmd` — Mermaid ER diagrams (18 files, one per prompt ERD requirement).
- `DATABASE_SCHEMA.sql` — MySQL 8 DDL mirroring the migrations for review environments.
