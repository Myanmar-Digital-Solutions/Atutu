# MODULE_DEPENDENCIES.md — cross-module rules and flows

> Conforms to `PLATFORM_MAP.md` §8–11. Direction of allowed dependencies and the event
> bus that keeps them decoupled.

## 1. Dependency rules

```
Presentation → API → module Services → module Models → DB
Any module → Suite (context, apps, members, subjects) and Shared (concerns)
Platform modules (Organization, Authorization, Applications, Subscriptions,
Workflow, Integrations, Notifications) → Suite / Shared only
Domain modules → platform modules via services or events, never their tables
```

Hard rules:

1. A domain module may read another domain's data only through that domain's service or a
   shared master (`accounting_parties`, `market_price_items`, `suite_members`,
   `suite_workspaces`).
2. No cross-module Eloquent relationships to another module's tables (no `belongsTo`
   across module namespaces except shared masters).
3. Side effects beyond the module boundary are events (`outbox_events`), webhooks, or
   explicit service calls — never direct table writes into another module's tables.

## 2. The event bus

`outbox_events` is the transactional outbox: services record an event in the same
transaction as their writes; the relay publishes to delivery (webhooks) and to any
listeners. Guarantees: at-least-once delivery, ordered per stream id, crash-safe
(inline drain for sync semantics, durable row for recovery).

Event vocabulary: `subject.verb` past tense (`lead.created`, `deal.won`,
`ticket.closed`, `document.posted`, `subscription.renewed`). Producers register their
events in their module; consumers subscribe via webhook endpoints or jobs.

## 3. Cross-domain flows mapped to Atutu

| Prompt flow | Atutu wiring |
| --- | --- |
| CRM → Finance (customer, deal, order, invoice) | `crm_deals.party_id` → `accounting_parties`; win posts through Books service or `document.created` outbox event; invoice is `accounting_documents` |
| CRM → Marketing (segments, campaigns, leads) | Marketing reads `crm_leads` via CRM service / events; `ad_campaigns` metrics stay in Ads |
| Commerce → Inventory (products, stock, orders, returns) | `products.item_id` → `market_price_items`; stock via `inventory_transactions` ERP service |
| HRMS → Finance (employees, payroll, expenses) | `employee_profiles` is the core anchor (Phase 1); payroll posts salary expenses as journal documents |
| ERP → Inventory (procurement, warehouse, stock) | `trade_*` procurement + `inventory_transactions`; goods receipts post stock movements transactionally |
| Projects → Finance (timesheets, costs, billing) | timesheet facts anchor on `crm_activities` / `hire_job_sessions`; billing through Books documents |
| Customer Service → CRM (profiles, interactions, tickets) | `desk_tickets.party_id` → `accounting_parties`; interactions in `crm_activities` |
| Analytics → all | read-only aggregation over existing metric tables (`ad_daily_metrics`, event logs, outbox consumers) |

Financial and stock-affecting flows use DB transactions and the outbox — never inline
publishes inside a transaction — with idempotent consumers (`idempotency_keys`,
`workflow_runs.fingerprint`).

## 4. Automation vocabulary is shared

All automation (flat rules, workflows, approvals) executes actions through
`AutomationService::executeAction()` — `set`, `assign`, `add_tag`, `remove_tag`,
`log_activity`, `notify`, `approval`. A workflow cannot do what a flat rule cannot; the
guarded action list is the single surface that keeps cross-module effects auditable.

## 5. Scheduled work

One scheduler command per concern: `workflow:dispatch-scheduled-tasks` (workspace
`scheduled_tasks`), Accounting/Ads/… console commands already registered in
`bootstrap/app.php`. Platform-level schedules stay in `routes/console.php`.
