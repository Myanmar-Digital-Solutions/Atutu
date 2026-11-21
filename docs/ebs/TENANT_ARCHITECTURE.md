# TENANT_ARCHITECTURE.md — multi-tenancy in Atutu

> Conforms to `PLATFORM_MAP.md`. The Organization ≡ `suite_workspaces`; there is no
> second tenant table. This document describes how tenant identity is resolved,
> enforced on write, enforced on read, and tested.

## 1. The resolution chain (write-side never trusts payloads)

```
HTTP request
  → EnsureSuiteWorkspace middleware ('suite.workspace')
      → WorkspaceService::resolve()          header/token → workspace + member seat
          → SuiteContext::set($workspace, $member)   container-bound, scoped, per request/job
              → controllers/services read  app(SuiteContext::class)
```

Rules:

1. `workspace_id` is **never** accepted from request payloads. A payload that carries it is
   ignored on create and rejected on update for tenant-owned models.
2. The seat (`suite_members` row) is resolved together with the workspace: every tenant
   operation has both a workspace and a member with a role. No context without a seat.
3. `SuiteContext` is registered `scoped` in `AppServiceProvider`; each Octane worker,
   queue job and test gets a clean instance.

## 2. The one trait: `BelongsToWorkspace`

Every tenant-owned model uses `App\Modules\Shared\Models\Concerns\BelongsToWorkspace`:

- **Fillable** — `workspace_id` is merged into `$fillable` at boot, so services may pass it
  explicitly when there is no ambient context (queue workers, seeders, cross-workspace
  admin tooling).
- **Stamp on create** — when a context exists the context **wins**, even over a payload
  value (`$model->workspace_id = $context->id()`). When no context exists an explicit
  `workspace_id` is required; creating a tenant-owned row with neither throws a
  `RuntimeException` instead of silently writing an orphan row.
- **Global scope on read** — when a context exists, every query on the model is
  constrained `where workspace_id = context.id()` before any other condition. A context is
  required for reads to be filtered; platform-level queries (no context) see all rows and
  must therefore be deliberate, queue/console/admin code paths.

Covered by `tests/Feature/CorePlatformIsolationTest.php`:

- stamping inside a context,
- read filtering,
- a per-table matrix (every tenant-owned foundation table),
- payload reassignment attempt (`new Branch(['workspace_id' => B])` under context A lands in A).

## 3. Tenancy layers and where each table sits

| Layer | Tables | Owned by |
| --- | --- | --- |
| Platform (no `workspace_id`) | `users`, `mini_apps`, `application_categories`, `suite_permissions`, `suite_plans`, `settings`, `currencies`, `market_price_items` | Global registries/catalogues |
| Tenant (FK `suite_workspaces`) | everything in Groups A–H except catalogues; all `crm_*`, `desk_*`, `accounting_*`, `wallets`… rows | Isolated per workspace |
| Join tables | also carry `workspace_id` (`organization_team_members`, `suite_role_permissions`, …) — established suite convention, so scope checks never need a join | Tenant |

## 4. Tenancy-aware infrastructure

- **Jobs** — queued jobs receive explicit workspace/member arguments (see
  `DeliverWebhook`, `WorkflowRunner::run($workspace, …)`); they never reconstruct tenant
  state from a single id.
- **API tokens** — Sanctum tokens belong to users; the workspace comes from the request
  (header/workspace-scoped token claim) resolved by `WorkspaceService::resolve()`, not
  from the token alone.
- **Policies** — authorization checks run against the seat from the context
  (`SuiteAccess`, `PermissionResolver`), both of which take the resolved workspace.
- **Settings** — `suite_settings` is keyed `(workspace_id, app)`; the platform layer uses
  app key `platform`.

## 5. Hierarchy (groups / subsidiaries)

`suite_workspaces.parent_workspace_id` (nullable self-FK, added in Phase 1) models holding
structures. A child workspace is a fully isolated tenant — the parent link is for
directory/roll-up reporting only; isolation never widens because of it.

## 6. Isolation tests

`tests/Feature/CorePlatformIsolationTest.php` is the executable contract:

1. context stamping on create,
2. context-filtered reads,
3. matrix over every foundation tenant-owned table (Branch, Department, Team,
   EmployeeProfile, OrganizationApplication, ApplicationFavorite, AccessPolicy,
   RolePermission, UserPermission, ImportJob, ScheduledTask, WebhookEndpoint),
4. payload-reassignment refusal.

Any new tenant-owned table must be added to the matrix in the same PR that adds it.
