# LARAVEL_STRUCTURE.md — code layout for the EBS

> Conforms to `PLATFORM_MAP.md`. A modular monolith: every business domain and every
> shared platform service is a module under `app/Modules/`.

## 1. Module anatomy

```
app/Modules/<Name>/
  Models/           Eloquent models (tenant-owned ones use BelongsToWorkspace)
  Enums/            string-backed enums
  Support/          catalogues, resolvers, grammar (stateless helpers)
  Services/         use cases (transactions live here, not in controllers)
  Actions/          single-purpose operations
  Events/           outbox event names + payloads
  Jobs/             queued work (explicit workspace arguments)
  Policies/         authorization per model
  Http/Controllers/ thin controllers (ApiEnvelope responses)
  Http/Requests/    Form Requests (validation boundary)
  Console/Commands/ registered explicitly in bootstrap/app.php
  Database/Migrations/  guarded, additive, dated after 2027_03_18
  Database/Seeders/
  Tests/            module-scoped tests when not in tests/Feature
```

Not every module needs every folder — create folders when the first real file arrives.

## 2. Platform modules (Phase 1)

| Module | Owns |
| --- | --- |
| `Suite` | `SuiteWorkspace` (tenant), `SuiteMember` (seat), `SuiteContext`, `SuiteApps`, `SuiteAccess`, `AutomationService`, `FilterGrammar`, `SuiteSubjects`, `SuiteSetting` |
| `Shared` | `BelongsToWorkspace` concern, cross-cutting helpers, `suite_attachments` |
| `Organization` | branches, departments, teams, employee profiles, invitations (`InvitationService`) |
| `Authorization` | permission catalogue + `PermissionResolver`, `PermissionService`, granular tables |
| `Applications` | `ApplicationRegistry`, categories/modules/enablement/favorites |
| `Subscriptions` | `EntitlementService`, plans/features/subscriptions/usage |
| `Workflow` | `WorkflowRunner`, `ApprovalService`, scheduled tasks command, webhook endpoints |
| `Integrations` | `WebhookDispatcher` + deliveries, outbox (`Outbox`), integrations/credentials, import/export jobs, `ApiLog` |
| `Notifications` | preferences, `message_templates`, announcements (`NotificationService` stays in its existing home) |

## 3. Domain modules (15)

Existing runtimes keep their modules (`Crm`, `Desk`, `HelpCenter`, `Accounting`,
`GoldPos`, `Ads`, `Devices`, `Chat`, `Marketplace`, `Trade`-related, …). New domains get
one module each named after the domain (`Sales` patterns live in `Crm`; ERP in the trade
modules; Analytics in `Analytics`; Developer Platform in `MiniApps` + `Integrations`).
`PLATFORM_MAP.md` §10 is the per-domain index; domain docs in `docs/ebs/domains/` are
the build contracts.

## 4. Registration points (checklist for a new module)

1. `bootstrap/app.php` → add `app/Modules/<Name>/Console/Commands` when it has commands.
2. Routes → mount under `api/v1` in `routes/api.php` with `suite.workspace` middleware.
3. Migrations → guarded + additive; run the full suite (SQLite) after.
4. Tenant-owned models → `BelongsToWorkspace` + add the model to the isolation matrix in
   `tests/Feature/CorePlatformIsolationTest.php`.
5. Permissions → add entries to `PermissionCatalog` (code) so the seeder publishes them.
6. Automation → expose subjects via `SuiteSubjects`, never direct table writes.
7. Seeders → idempotent; register in `DatabaseSeeder` only when platform-level.

## 5. Conventions

- Controllers thin; transactions in services; queue jobs receive explicit workspace ids.
- Naming: tables snake_plural, models singular StudlyCase, enums string-backed, services
  `*Service`, actions `*Action`, jobs imperative (`DeliverWebhook`).
- Config: `config/atutu.php` for platform knobs (limits, outbox, suite settings);
  `services.php` for third parties.
- Tests: feature tests in `tests/Feature/` mirroring the module; SQLite `:memory:` so
  the whole suite stays fast and additive migrations stay honest.
