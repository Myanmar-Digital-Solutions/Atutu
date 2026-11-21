# ARCHITECTURE.md — Atutu Enterprise Business Suite (Phase 1)

> Conforms to `PLATFORM_MAP.md`. Laravel 12 / PHP 8.3 / MySQL 8 modular monolith,
> API-first (Vue SPA + Telegram mini apps as clients). Reference catalogue:
> Zoho One. ADRs: `docs/architecture/decisions.md` (ADR-001: extend the existing
> monolith, not a new service).

## 1. Layers

| Layer | Where it lives | Notes |
| --- | --- | --- |
| Presentation | Inertia/Vue pages, vanilla member SPA (ADR-007), Telegram mini apps | No business logic |
| API | `routes/api.php` under `/api` and `/api/v1` (ADR-002), `ApiEnvelope` response wrapper | Versioned REST, Sanctum bearer tokens |
| Application | `app/Modules/*/Services`, `Actions` | Use cases; controllers stay thin |
| Domain | `app/Modules/*/Models`, `Enums`, `Support` | Eloquent models + domain vocabulary |
| Infrastructure | `app/Modules/Integrations`, `Payments`, `Wallet`, queue, outbox | External side effects |
| Database | MySQL 8, additive guarded migrations (ADR-006) | Tenant isolation via `workspace_id` |

## 2. Module map

Each business domain is a module under `app/Modules/` (see `LARAVEL_STRUCTURE.md` for the
in-module layout). Shared platform services are modules too:

- **Suite** — the platform core: `SuiteWorkspace` (the tenant), `SuiteMember` (seat + role),
  `SuiteContext`, `SuiteApps` (app registry constants), `SuiteAccess`, automation engine,
  filter grammar, subjects registry.
- **Organization** — branches, departments, teams, employee profiles, invitations.
- **Authorization** — granular permission catalogue + resolver on top of seat tiers.
- **Applications** — launcher registry: categories, modules, per-workspace enablement,
  favorites.
- **Subscriptions** — `suite_plans` catalogue, subscriptions, billing invoices, usage meters.
- **Workflow** — normalized workflow engine (steps/runs/logs), multi-step approvals,
  scheduled tasks, webhook endpoints.
- **Integrations** — third-party connections, credentials, API/import/export jobs,
  the webhook dispatcher + deliveries, the transactional outbox (`Outbox`).
- **Shared** — cross-cutting concerns (`BelongsToWorkspace`, attachments, helpers).

## 3. Request lifecycle (API)

```
AssignRequestId → ResolveMarket → throttle:api → auth:sanctum → token.ability
  → suite.workspace (EnsureSuiteWorkspace) → controller → Service/Action
  → Eloquent (BelongsToWorkspace scopes) → ApiEnvelope response
  → LogApiRequests → SecurityHeaders
```

Cross-module side effects go through the **outbox** (`outbox_events`): a committing
service records the event; the relay (`WebhookDispatcher::relay()` /
`workflow:dispatch-scheduled-tasks` for schedules) publishes it — inline for synchronous
semantics, durable rows for recovery. Never publish inside a DB transaction.

## 4. The 15 business domains

Phase 1 delivers the shared foundation (Groups A–H) plus design docs for the domains.
Domains already running in production (CRM, Desk, HelpCenter, Accounting, GoldPos, …)
keep their modules and tables; the remaining domains are specified in
`docs/ebs/domains/01…15-*.md` and implemented one at a time **after** the foundation,
CRM-style patterns first. Domain docs are the contract; `PLATFORM_MAP.md` §10 lists the
existing runtime per domain.

## 5. Automation surfaces (one vocabulary)

Three automation entry points share one guarded action vocabulary executed by
`AutomationService` (`set`, `assign`, `add_tag`, `remove_tag`, `log_activity`, `notify`,
`approval`):

1. Flat rules — `suite_automations` (existing, kept),
2. Normalized workflows — `workflows` → `WorkflowRunner` (steps: trigger/condition/action;
   per-record `once` fingerprint; idempotent runs),
3. Scheduled tasks — `scheduled_tasks` dispatched by a single platform scheduler command.

Approvals are a workflow action and a first-class service (`ApprovalService`): step
chains, role floors or named approvers, requester can never approve their own request.

## 6. Money and master data (settled decisions)

- **Wallet (ATT) ledger is the money authority** — subscriptions, fees, settlements post
  there; commercial documents (`suite_billing_invoices`, `accounting_documents`) are not
  ledgers.
- **`market_price_items` is the item master**; module product tables reference `item_id`.
- **`accounting_parties` is the shared party master** (customers/vendors); CRM and Desk
  already reference `party_id`.
- Prices display as Ks (MMK, 1:1); ATT is the rail. See `PLATFORM_MAP.md` §12.

## 7. Environments

- Dev: XAMPP (Apache/MySQL), `php artisan serve`/Vite for SPA work.
- Tests: SQLite `:memory:`, additive-guarded migrations run clean (ADR-006).
- Redis for cache/queues in production; `sync` queue acceptable in dev because outbox
  rows make delivery recoverable.
