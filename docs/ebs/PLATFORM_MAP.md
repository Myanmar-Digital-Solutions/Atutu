# EBS Platform Map — logical entity → physical Atutu table

> **This file is the single source of truth for Enterprise Business Suite (EBS) Phase 1.**
> Every ERD, schema, migration, model and domain document must conform to it.
> If a deliverable contradicts this map, this map wins; fix the deliverable.

Reference prompts: Zoho One product catalogue (https://www.zoho.com/all-products.html), Phase 1 master prompt.

## 0. The one architectural decision, settled

The prompt requires three shared entities: **Organization, User, Application**.
This platform already has all three, under different names:

| EBS entity | Physical table | Module |
| --- | --- | --- |
| **Organization** (the tenant) | `suite_workspaces` | `App\Modules\Suite` |
| **User** (the person) | `users` | `App\Modules\Users` |
| **Application** (the software) | `mini_apps` | `App\Modules\MiniApps` |
| Membership (seat + role) | `suite_members` | `App\Modules\Suite` |
| Money authority | `wallets` / `wallet_transactions` double-entry | `App\Modules\Wallet` |
| Item master | `market_price_items` (referenced by `products.item_id`, `trade_products.item_id`) | `App\Modules\MarketPrices` |
| Shared party master (customers/vendors) | `accounting_parties` (already used by CRM, Desk) | `App\Modules\Accounting` |

**We do not create a second `organizations`/`tenants` table.** A second tenant authority is
the failure mode the master prompt itself warns against ("Avoid duplicate master data across
applications"). `suite_workspaces` *is* the Organization; the EBS vocabulary is an alias:

```
Organization ≡ suite_workspaces    (a.k.a. workspace, tenant)
Organization member ≡ suite_members
Organization setting ≡ suite_settings (workspace_id + app)
```

Anything that stores `workspace_id` is tenant-owned. The tenant id is **never** accepted from
request payloads; it is resolved from the authenticated member seat by
`EnsureSuiteWorkspace` → `WorkspaceService::resolve()` → `SuiteContext` (see TENANT_ARCHITECTURE.md).

## 1. Verdict legend

- **REUSE** — table exists and is used as-is. EBS docs just document it under the EBS name.
- **EXTEND** — table exists; Phase 1 adds nullable columns or indexes via one additive migration.
- **NEW** — genuinely missing; Phase 1 creates it, prefixed `suite_` / `organization_` / matching domain prefix.
- **DESIGN** — belongs to one of the 15 domains; documented in `domains/`, no code in Phase 1.

## 2. Group A — Core Platform

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| tenants | REUSE | `suite_workspaces` | The Organization. |
| organizations | REUSE | `suite_workspaces` | Same row, EBS vocabulary. Group/subsidiary trees via EXTEND column `parent_workspace_id`. |
| organization_settings | REUSE | `suite_settings` | `(workspace_id, app)` unique; platform layer uses app key `platform`. |
| organization_branches | NEW | `organization_branches` | Optional location dimension; records carry nullable `branch_id`. |
| departments | NEW | `organization_departments` | Self-referencing `parent_department_id`; optional `branch_id`. |
| teams | NEW | `organization_teams` | Optional `department_id`, `branch_id`. |
| teams_users | NEW | `organization_team_members` | `(team_id, member_id)` unique; member → `suite_members.id`. |
| users | REUSE | `users` | Phone-first identity; email + password + `is_admin` already present. |
| user_profiles | REUSE | `users` columns | `about`, `date_of_birth`, `gender`, `location`, avatar already live on `users`; no second profile table. |
| user_organization_memberships | REUSE/EXTEND | `suite_members` | EXTEND: nullable `branch_id`, `department_id`, `employee_code`. |
| employee_profiles | NEW | `employee_profiles` | HRMS anchor row per `(workspace_id, user_id)`; unique pair. |
| invitations | NEW | `organization_invitations` | Hashed bearer token (ADR-004 pattern), email/phone target, role, expiry, accepted → row in `suite_members`. |
| user_sessions | REUSE | `sessions` | Laravel session driver. |
| user_devices | REUSE | `devices`, `device_tokens` | Devices module already registers both. |

## 3. Group B — Identity and Permissions

The working baseline is the five-tier seat role on `suite_members`
(`viewer < agent < manager < admin < owner`) plus per-app overrides in `app_roles` JSON,
enforced by `SuiteAccess`. Phase 1 adds a **granular layer on top of that baseline**, not a
parallel system: role tiers are the fast path; explicit grants/denials refine them.

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| roles | REUSE | `suite_members.role` + `SuiteApps` role floors | Five-tier catalogue is code-defined (`SuiteMember::ROLES`); no DB roles table. |
| permissions | NEW | `suite_permissions` | Global catalogue seeded from code: `(app, key, label)` unique. |
| role_permissions | NEW | `suite_role_permissions` | Workspace-scoped grant matrix: `(workspace_id, app, role, permission_id)`. |
| user_permissions | NEW | `suite_user_permissions` | Per-member override: effect `allow`/`deny`; deny beats role grant. |
| module_permissions | NEW | `suite_module_permissions` | Per-workspace capability floor per subject type (`app`, `subject_type`, `action`, `min_role`). |
| field_permissions | NEW | `suite_field_permissions` | Field visibility per subject type + role (`hidden`/`readonly`). |
| teams_users | NEW | `organization_team_members` | See Group A. |
| access_policies | NEW | `suite_access_policies` | Ordered allow/deny rules with JSON conditions, evaluated after grants. |

## 4. Group C — Application Management

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| applications | REUSE | `mini_apps` | Registry: slug, name, module, icon, `capabilities`, `entities`, `links`, `is_active`. |
| application_categories | NEW | `application_categories` | Launcher groups; `mini_apps` gains nullable `application_category_id` (EXTEND). |
| application_modules | NEW | `application_modules` | Feature inventory per app: `(app, key, name, is_core)`. |
| organization_applications | NEW | `organization_applications` | Per-workspace enablement: status `enabled`/`disabled`/`suspended`; the launcher reads this, never the code constant alone. |
| application_settings | REUSE | `suite_settings` | Already per `(workspace_id, app)`. |
| application_favorites | NEW | `application_favorites` | `(workspace_id, user_id, app)` unique. `mini_app_connections` is app↔app wiring, not favorites — different thing, do not merge. |
| application_usage_logs | REUSE | `mini_app_event_logs` | Event-level log with publisher/listener slugs, actor, duration; usage dashboards read it. |

## 5. Group D — Subscription and Billing

Existing plan catalogues own other products: `business_plans` = seller directory perks
(vendor-scoped), `membership_plans` = Mingalarpar consumer tiers. Organization/application
licensing needs its own catalogue; money always settles through the Wallet (ATT) ledger.

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| subscription_plans | NEW | `suite_plans` | Platform EBS plans; `price` in minor units, `currency` 3-letter (display Ks for MMK per the platform money rule). |
| subscription_plan_features | NEW | `suite_plan_features` | `(plan_id, app, key, value)` rows — per-app entitlements (seats, limits). |
| subscriptions | NEW | `suite_subscriptions` | `(workspace_id)` one active; status/trial/period; paid via Wallet `payment_id`. |
| subscription_items | NEW | `suite_subscription_items` | Add-on rows (extra app, extra seats) attached to a subscription. |
| invoices | NEW | `suite_billing_invoices` | Platform → organization billing document. Not the tenant's own Books document (`accounting_documents`), which is the org's internal ledger. |
| invoice_items | NEW | `suite_billing_invoice_items` | Line rows for `suite_billing_invoices`. |
| payment_transactions | REUSE | `payments` + `wallet_transactions` | Wallet ledger is the money authority (user decision); `payments` records the commercial transaction. |
| usage_records | NEW | `usage_records` | Metered counters: `(workspace_id, app, key, period_start, period_end, quantity)` unique-ish. |

## 6. Group E — Shared Business Data

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| contacts / customers / vendors | REUSE | `accounting_parties` | One shared master (`kind` customer/vendor/both), workspace-scoped, already consumed by CRM (`crm_leads.party_id`, `crm_deals.party_id`) and Desk (`desk_tickets.party_id`). The consumer `contacts` table is a private address book and stays consumer-only. |
| addresses | NEW | `party_addresses` | Multi-address per party (billing/shipping/registered). People keep `user_addresses` (REUSE). |
| phone_numbers, email_addresses | NEW | `party_contact_channels` | Typed channel rows (`phone`/`email`/`whatsapp`/`telegram`/`web`); email + phone use the existing `EncryptedEmail`/`EncryptedPhone` casts. |
| products | REUSE | `market_price_items` + `products` / `trade_products` | `market_price_items` is the global item master (user decision); module product tables reference `item_id`. |
| product_categories | REUSE | `market_price_categories` (commodity), `shop_categories`, `trade_categories` (module-local) | Ownership documented, no merging. |
| currencies | REUSE | `currencies`, `exchange_rates` | `suite_workspaces.currency` points at a code here. |
| tax_rates | REUSE | `accounting_tax_rates` | Already workspace-scoped with `applies_to` + default flag. |
| payment_methods | REUSE | `payment_methods` | User-scoped instrument vault. |
| price_lists | NEW | `price_lists`, `price_list_items` | Workspace-scoped price overrides per item/party/currency; feeds Commerce, ERP, Sales quoting. |

## 7. Group F — Communication and Notifications

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| notifications | REUSE | `user_notifications` | Platform notification stream via `NotificationService`. |
| notification_preferences | NEW | `notification_preferences` | `(user_id, channel, type_key, enabled)`; defaults seeded from code. |
| email_templates | NEW | `message_templates` | One table, `kind` email/sms/in-app; workspace-scoped or platform (`workspace_id` null). |
| message_templates | NEW | `message_templates` | Same table as above. |
| communication_logs | REUSE | `crm_activities` | `kind` covers call/email/meeting/task/note; already workspace + subject scoped. |
| announcements | NEW | `announcements` | Workspace or platform-wide (`workspace_id` null), audience + publish window. |
| conversations | REUSE | `conversations`, `conversation_user` | Chat module. |
| conversation_messages | REUSE | `messages`, `message_reactions` | Chat module. |
| attachments | REUSE | `suite_attachments` | Subject-keyed `(workspace_id, subject_type, subject_id)`. |

## 8. Group G — Workflow and Automation

The suite ships a working flat rule engine (`suite_automations` + `suite_automation_runs`,
evaluated on demand, never inside transactions). Phase 1 adds the normalized engine as the
target and an adapter that runs both; a later migration folds flat rules in.

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| workflows | NEW | `workflows` | Header: workspace, app, subject_type, name, version, status, `extends suite_automations` semantics. |
| workflow_triggers / conditions / actions | NEW | `workflow_steps` | One table, `step_type` trigger/condition/action, `position`, `config` JSON. |
| workflow_executions | NEW | `workflow_runs` | Per-subject execution with outcome + idempotency fingerprint. |
| workflow_execution_logs | NEW | `workflow_run_logs` | Step-level trace rows. |
| (legacy) | REUSE | `suite_automations`, `suite_automation_runs` | Kept and executed by its own evaluation engine; normalized workflows share the action vocabulary via `AutomationService::executeAction`; fold-in migration planned, not in Phase 1. |
| approval_requests | NEW | `approvals` | Workspace, app, subject pair, requester member, status, final decision. |
| approval_steps | NEW | `approval_steps` | Ordered approver requirements: specific member or role floor. |
| approval_histories | NEW | `approval_actions` | Every decision/return/comment with actor + timestamps. |
| scheduled_tasks | NEW | `scheduled_tasks` | Workspace-scoped recurring jobs: frequency, next_run_at, last status; dispatched by one platform scheduler command. |
| webhooks | NEW | `webhook_endpoints` | Workspace-scoped outbound subscriptions: url, hashed secret, event list, active flag. Delivery rows land in existing `webhook_deliveries` (EXTEND: nullable `endpoint_id`, `workspace_id`). |
| domain events | REUSE | `outbox_events` | Existing transactional outbox is the cross-module event bus (MODULE_DEPENDENCIES.md). |

## 9. Group H — System Administration

| Prompt entity | Verdict | Physical table / change | Notes |
| --- | --- | --- | --- |
| audit_logs | REUSE | `audit_logs` | Actor, action, subject pair, ip, `request_id` correlation. `activity_logs` in the prompt maps here — no second table. |
| activity_logs | REUSE | `audit_logs` | Same table; `metadata` carries activity payloads. |
| system_settings | REUSE | `settings` | Global `(group, key, value)`. |
| integrations | NEW | `integrations` | Workspace-scoped third-party connections: provider, status, config JSON. |
| integration_credentials | NEW | `integration_credentials` | Encrypted secret material (Laravel `encrypted` casts), one per integration; never logged. |
| api_tokens | REUSE | `personal_access_tokens` | Sanctum; abilities already gated by `EnsureTokenAbility`. |
| api_logs | NEW | `api_logs` | Opt-in structured request log (sampled via config); default stays file-based via `LogApiRequests`. |
| import_jobs | NEW | `import_jobs` | Workspace, subject_type, source file ref, row counts, error report JSON, status. |
| export_jobs | NEW | `export_jobs` | Same shape for exports; delivered through `suite_attachments`. |
| data_retention_policies | NEW | `data_retention_policies` | Platform or workspace scope: subject_type, retain_days, action purge/anonymize, active flag; enforced by one scheduled command. |

## 10. Groups I.1–I.15 — the 15 business domains

**Phase 1 = design only** (per the chosen scope): full table definitions live in
`docs/ebs/domains/*.md` and the ERD set; code lands per-application after the shared
foundation is tested. Existing domain runtimes already in production count as REUSE:

| # | Domain | Existing runtime (REUSE) | Domain design doc |
| --- | --- | --- | --- |
| 1 | Sales & CRM | `crm_pipelines`, `crm_stages`, `crm_leads`, `crm_deals`, `crm_activities` | `domains/01-sales-crm.md` |
| 2 | Marketing | `ad_campaigns`, `ad_daily_metrics`, `ad_viewers`, `promotions`, `coupons`, `discounts` | `domains/02-marketing.md` |
| 3 | Commerce & POS | `products`, `product_variants`, `orders`, `order_items`, `cart_items`, `wishlist_items`, `shop_returns`, POS = design | `domains/03-commerce-pos.md` |
| 4 | Customer Service | `desk_threads`, `desk_tickets`, `help_categories`, `help_articles` | `domains/04-customer-service.md` |
| 5 | Finance | `accounting_*` (accounts, journals, documents, banks, payments, tax), `wallets` (money authority), `savings_*`, `bill_*` | `domains/05-finance.md` |
| 6 | Education | `courses`, `course_*`, `instructor_profiles` | `domains/06-education.md` |
| 7 | ERP | `inventory_transactions`, `warehouse_slots`, `trade_*` (procurement/contracts/shipments), procurement = design | `domains/07-erp.md` |
| 8 | Email/Storage/Collaboration | `conversations`, `messages`, `suite_attachments`, `moments` | `domains/08-collaboration.md` |
| 9 | HRMS | `employee_profiles` (core, NEW Phase 1), `job_*` hiring marketplace, payroll = design | `domains/09-hrms.md` |
| 10 | Legal | design-only (contracts registry over `trade_documents`, e-signature) | `domains/10-legal.md` |
| 11 | IT & Security | `devices`, `device_tokens`, `device_events`, `device_locations`, `media_scans`, Security module | `domains/11-it-security.md` |
| 12 | Business Intelligence | `reports` (design), Analytics module services, `ad_daily_metrics` as metric source | `domains/12-analytics.md` |
| 13 | Project Management | `bookings`? no — projects = design; timesheets anchor on `crm_activities` + `hire_job_sessions` | `domains/13-projects.md` |
| 14 | Developer Platform | `mini_apps`, `mini_app_connections`, `mini_app_intents`, `mini_app_event_logs`, `webhook_deliveries`, `outbox_events`, `idempotency_keys` | `domains/14-developer-platform.md` |
| 15 | IoT | `devices` family + `hazard_bulletins`, `weather` services; telemetry = design | `domains/15-iot.md` |

## 11. Duplication watchlist (do NOT create these)

| Rejected duplicate | Because |
| --- | --- |
| `organizations`, `tenants` | `suite_workspaces` is the tenant authority; a second one forks identity and isolation. |
| `customers`, `vendors` tables | `accounting_parties` with `kind` already serves both and is wired into CRM/Desk. |
| a second item/product master | `market_price_items` + `item_id` links is the settled master-data strategy (user decision). |
| a parallel role/permission system replacing seat tiers | Seat tiers + `app_roles` are tested and enforced; granular tables refine, not replace. |
| a 4th plan catalogue | `business_plans` (directory) and `membership_plans` (consumer) stay scoped; EBS licensing gets `suite_plans` only because org/app licensing is a different product. |
| a parallel money ledger for subscriptions | Wallet double-entry ledger is the money authority (user decision); `suite_billing_invoices` are commercial documents, settlement posts to the ledger. |
| a second attachments/files table | `suite_attachments` is subject-keyed and workspace-scoped. |
| a second notification stream | `user_notifications` + `NotificationService`. |
| a second outbox/webhook delivery layer | `outbox_events` + `webhook_deliveries` exist. |
| `trade_organizations` as tenant | It is the public B2B directory org with verification workflow; tenant identity stays `suite_workspaces` (link via `business_id`). |

## 12. Naming, typing and tenancy standards (binding for all deliverables)

- New platform-layer tables are prefixed `suite_` or `organization_`; domain tables use the domain prefix already in use (`crm_`, `desk_`, `accounting_`, …).
- Internal PK: `$table->id()` (BIGINT UNSIGNED). Externally exposed identifiers: `reference` string/ULID columns, never the PK in URLs.
- Money: BIGINT minor units + `currency` char(3); DECIMAL(…,3) only for rates (`rate_percent`). No FLOAT/DOUBLE anywhere near money.
- Timestamps: `$table->timestamps()`; business dates as `date`/`timestamp` named without `_at` suffix confusion (`issue_date`, `due_date`).
- Every tenant-owned row carries `workspace_id` FK `->constrained('suite_workspaces')->cascadeOnDelete()`, even through join tables (established suite convention).
- Soft deletes only where the domain already uses them (`products.deleted_at`); audit-bearing ledgers are immutable instead (no soft delete).
- Indexes: composite `(workspace_id, …)` first; index names ≤ 64 chars, explicit names on composite indexes.
- Migrations: additive, `Schema::hasTable`/`hasColumn` guarded like existing ones, SQLite-compatible, dated after `2027_03_18`.
- Currency rule (user decision): ATT is the money rail (wallet, payments, fees, ledger, loyalty, awards votes); customer-facing prices are Ks (MMK, 1:1) — `Ks` is a display symbol only, never a stored code.
