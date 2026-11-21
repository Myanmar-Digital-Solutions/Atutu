# SECURITY_ARCHITECTURE.md — Atutu EBS

> Conforms to `PLATFORM_MAP.md`. Threat posture: multi-tenant SaaS on shared MySQL,
> phone-first identity, mobile/API-first clients.

## 1. Authentication

- **Identity**: `users` (phone-first; email/password optional), sessions via Laravel
  session driver for web, Sanctum personal access tokens for API.
- **Tokens**: abilities enforced by the `token.ability` middleware alias
  (`EnsureTokenAbility`); mobile routes require the `mobile` ability. Tokens are the only
  bearer material; no JWT.
- **No guest redirects on API**: unauthenticated API calls return 401 (bootstrap
  `redirectGuestsTo` returns null for `api/*`).

## 2. Tenancy as a security boundary

- Tenant resolution: `EnsureSuiteWorkspace` → `WorkspaceService::resolve()` → `SuiteContext`
  (see `TENANT_ARCHITECTURE.md`). Payload `workspace_id` is never trusted; the trait
  `BelongsToWorkspace` overrides payload values with the context on create.
- Global scopes filter every tenant-owned read when a context exists; the isolation test
  matrix (`CorePlatformIsolationTest`) is the executable contract.

## 3. Authorization (layered, not parallel)

1. **Seat tier baseline** — `suite_members.role`: `viewer < agent < manager < admin < owner`
   (code-defined in `SuiteMember::ROLES`; no DB roles table).
2. **Per-app roles** — `app_roles` JSON raises/lowers a seat per app (`SuiteAccess`).
3. **Granular layer (Phase 1)** — `suite_permissions` catalogue (code-seeded,
   `(app, key)` unique), `suite_role_permissions` grants, `suite_user_permissions`
   allow/deny overrides with optional expiry, `suite_module_permissions` floors,
   `suite_field_permissions` visibility, `suite_access_policies` ordered rules.
   Resolution order in `PermissionResolver`: owner → unknown permission denies →
   deny override → allow override → explicit role grant → tier baseline (manager+).
   First explicit grant on a workspace switches it to explicit mode.
4. **Policies** — Laravel policies for module actions; they receive the context seat.

## 4. Secrets and PII

| Material | Handling |
| --- | --- |
| PII (email, phone) | `EncryptedEmail` / `EncryptedPhone` casts; `party_contact_channels.value` uses the `encrypted` cast |
| Integration secrets | `integration_credentials.secret` — Laravel `encrypted` cast; never logged, never returned |
| Invitation tokens | raw 48-char token shown once; only `hash('sha256')` stored (`organization_invitations.token_hash`) — ADR-004 pattern |
| Webhook signing secrets | config endpoints store the secret and deliveries are HMAC-signed; workspace-subscribed endpoints store only `secret_hash` — such deliveries are **unsigned** and identified by `endpoint_id` instead |
| Platform credentials | `.env` only, never in DB; `settings` holds non-secret config |

## 5. Audit and traceability

- `audit_logs` — actor, action, subject pair, ip, `request_id`; `AssignRequestId`
  middleware stamps every request; `LogApiRequests` appends structured API logs
  (opt-in DB sampling via `api_logs`, default file log).
- `workflow_run_logs` / `approval_actions` — step-level traces for automation and
  human decisions with actor + timestamps.
- Immutable ledgers (`wallet_transactions`, posted journals) carry no soft deletes.

## 6. Transport and headers

`SecurityHeaders` + `ForceHttps` append to every response; trusted proxies configurable
(`trustProxies`). Rate limiting: `throttle:api` per IP (`atutu.limits.api`, default 120/min)
and a separate `catalog-read` bucket for public catalogues (240/min).

## 7. Input handling

- Form Requests validate all input; services receive typed DTOs/arrays, never `Request`.
- Mass assignment: tenant-owned models merge only `workspace_id` via the trait; payload
  values are overridden (strict stamp), so even a forged field cannot cross tenants.
- Idempotency: `HandleIdempotencyKey` middleware + `idempotency_keys` table for mutating
  endpoints that need replay safety.
- Validation errors surface through `ApiEnvelope` with stable error codes; abort(403)
  messages are the only human-readable authorization denials.
