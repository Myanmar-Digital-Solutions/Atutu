# ATUTU Target Enterprise Architecture

Phase 0 · Evidence date: 2026-11-06
Status: **DESIGN-ONLY** — this document describes the intended end state. Nothing here is
implemented yet; every element is mapped to the phase that delivers it in
`ATUTU_TRANSFORMATION_PLAN.md`.

---

## 1. Non-negotiables (inherited from the master specification)

1. **Enhance, do not rebuild.** Laravel 12, the 36-module layout, the PWA, the Blade admin
   console and the merchant portal all stay. No framework replacement, no SPA rewrite.
2. **Preserve contracts.** `/api/v1` keeps its envelope, pagination metadata and `request_id`.
   No response shape changes without a deprecation window.
3. **Additive data evolution.** New tables and nullable columns only. No `dropColumn`,
   `dropForeign` or destructive `up()` after this phase (see TD-01).
4. **One entitlement authority.** The server decides eligibility, pricing and savings. No
   client computes money.
5. **Reuse the financial core.** The existing double-entry wallet ledger is the only ledger.
   New domains post *into* it; they do not get their own.
6. **Reuse identity.** One user model, evolving into one identity contract — not a second
   account system.
7. **Never fake an integration.** Unavailable providers get a documented contract plus a
   sandbox adapter, labelled as sandbox in API and UI.
8. **Label status honestly.** WORKING / PARTIAL / INCOMPLETE / DESIGN-ONLY / EXTERNAL in every
   doc and in API where relevant.

---

## 2. Layered view

```
┌──────────────────────────────────────────────────────────────────────────┐
│ PRESENTATION                                                             │
│  Member PWA (vanilla JS, preserved)   Flutter client (external)           │
│  Merchant portal (Blade)              Admin console (Blade)               │
└──────────────────────────────────────────────────────────────────────────┘
                                   │ HTTPS / JSON
┌──────────────────────────────────────────────────────────────────────────┐
│ API EDGE                                                                 │
│  /api/v1 — canonical, enveloped, versioned, throttled, idempotent        │
│  /api    — deprecated alias → compatibility shim → v1 (frozen, sunset)   │
│  /webhooks/{provider} — inbound, signature-verified, idempotent (NEW)    │
└──────────────────────────────────────────────────────────────────────────┘
                                   │
┌──────────────────────────────────────────────────────────────────────────┐
│ CROSS-CUTTING SERVICES                                                   │
│  Identity contract · Authorization (roles/permissions) · Tenancy scoping │
│  Audit log · Outbox + event relay · Notifications (in-app/push/email)    │
│  Feature flags · Localization · Media service · Search service           │
└──────────────────────────────────────────────────────────────────────────┘
                                   │
┌──────────────────────────────────────────────────────────────────────────┐
│ DOMAIN MODULES (36 existing, extended in place)                          │
│  Catalog · Entitlements · Offers · Redemption · Wallet · Savings         │
│  Favorites · Campaigns · Merchant/Crew · Payments · Trade · Taxi         │
│  Delivery · HireMe · Bills · Donations · Jobs · Learning · Ads · Business │
└──────────────────────────────────────────────────────────────────────────┘
                                   │
┌──────────────────────────────────────────────────────────────────────────┐
│ DATA                                                                     │
│  MariaDB InnoDB · FKs · ULIDs for external refs · BIGINT minor units     │
│  Double-entry ledger (single, authoritative) · Redis cache (phase 3)     │
│  Object storage (signed URLs) · Outbox table · Schema baseline           │
└──────────────────────────────────────────────────────────────────────────┘
                                   │
┌──────────────────────────────────────────────────────────────────────────┐
│ INFRASTRUCTURE                                                           │
│  Queue workers · Scheduler (§30 commands) · Reverb WS · CI/CD · APM      │
│  Backups + restore drill · MySQL test lane                               │
└──────────────────────────────────────────────────────────────────────────┘
```

---

## 3. Identity and access (target)

### 3.1 One identity, one contract

Today 205 PHP files import `App\Modules\Users\Models\User` directly. Target:

- `IdentityContract` — read-only interface: `id()`, `displayName()`, `locale()`, `tenantId()`,
  `hasPermission(string)`, `isMemberOf($entity)`.
- `User` implements it. No second user table.
- Module migration is incremental, starting with modules that already have tests.

### 3.2 Authorization

Additive tables (Spatie-compatible shape):

```
roles(id, key, name, scope, tenant_id NULL)
permissions(id, key, name, module)
model_has_roles(role_id, model_type, model_id)
model_has_permissions(permission_id, model_type, model_id)
role_has_permissions(role_id, permission_id)
```

Migration path: `users.is_admin` stays and is dual-read during transition. A new
`platform_admin` role is seeded and granted to every current `is_admin = true` user. Policies
are added per module; `EnsureUserIsAdmin` becomes a thin wrapper over
`permission:platform.access` until all 500 admin routes declare finer permissions.

### 3.3 Tenancy

**Decision (to be ratified by ADR in Phase 2):** `businesses` + `business_members` becomes the
canonical entity-membership model.

- `merchant_users` → adapted view/backfill onto `business_members` (merchant = business of type
  `merchant`).
- `trade_organization_members` → adapted onto `business_members` (organization = business of
  type `trade_org`).
- `vendors.user_id` → vendor gains `business_id` (the shadow column restored by the TD-01 guard).

No `tenants` table is introduced until the three above converge. Then `tenant_id` is added
nullable and backfilled, and scoping is enforced read-path first, write-path second.

### 3.4 Verification

```
kyc_verifications(id, subject_type, subject_id, level, status, provider, verified_at)
kyc_documents(id, verification_id, type, disk, path, status, reviewed_by, review_note)
```

Merchant KYB (`merchant_documents`) is backfilled into this shape rather than duplicated. One
review queue in the admin console.

---

## 4. Financial architecture (target)

### 4.1 Preserve the ledger exactly

The double-entry ledger is the strongest asset in the system (verified zero-sum, 93/93 paired
legs). Target changes are **additive only**:

- `wallet_transactions.currency` (nullable, backfilled `'ATT'`).
- `wallet_transactions.reverses_transaction_id` (nullable self-FK).
- Unique `(entry_group, wallet_id, type)`.
- `ledger_periods(id, starts_on, ends_on, status, closed_by, closed_at)`.
- `ledger_reconciliations(id, period_id, provider, statement_ref, matched_amount, variance)`.

### 4.2 Payments

```
Payments\Contracts\PaymentGateway   (exists)
  ├── MockPaymentGateway            (exists — dev only)
  ├── <Provider>Gateway             (NEW — sandbox first, then live)
  └── conformance test suite        (NEW — one test, all adapters must pass)
```

Rules:

- Adapter selected only by `ATUTU_PAYMENT_DRIVER`; unknown driver throws (already true).
- Inbound provider callbacks go to `POST /api/v1/webhooks/{provider}`, signature-verified,
  `idempotent`, writing to the ledger through the existing service.
- Every settlement posts two ledger legs against `gateway` (or a per-provider contra account
  added additively).
- Sandbox state is surfaced in the API (`"mode": "sandbox"`) and in the UI banner.

### 4.3 Entitlements

One `EntitlementService` resolves a member's active entitlement (`rank`, `key`, `expires_at`)
from either a Mingalarpar card or a `MembershipSubscription`. This is the decision already
recorded in `docs/architecture/target-architecture.md` and it remains correct: it converges two
systems without a data migration.

---

## 5. Module platform (target)

The Mini App registry is the difference between "27 hard-coded screens" and "an extensible
platform". Target schema (additive to `mini_apps`):

```
mini_apps
  + slug (exists) · name · description · icon · color · position · is_active (exists)
  + version                 semver
  + launch_type             'internal_route' | 'web_url' | 'native'
  + launch_target           route key or URL
  + capability_descriptor   JSON  (what the app declares it can do)
  + required_permissions    JSON
  + countries               JSON  (ISO-3166 allow list)
  + languages               JSON  (ISO-639 allow list)
  + min_client_version      string
  + requires_tenant         boolean
mini_app_versions(id, mini_app_id, version, changelog, published_at)
mini_app_settings(mini_app_id, key, value)     -- per-app config, no new table per module
```

Runtime:

- `GET /api/v1/mini-apps` returns the enriched descriptor (backward-compatible: all existing
  keys keep their names and types; new keys are additive).
- `GET /api/v1/mini-apps/{slug}/launch` resolves launch target, checks capability and country,
  and returns what the client needs. **This is what lets an app be activated without a frontend
  release.**
- The PWA's 207-branch `case` switch degrades to a fallback for apps with
  `launch_type = internal_route`.

Governance: a `module_registry` view over `mini_apps` + capability descriptors is the source of
truth for "what exists and what it can do". This is what makes an enterprise module catalogue
possible without a rewrite.

---

## 6. Eventing and integration (target)

Today: domain events fire synchronously, broadcasts are best-effort, webhooks retry from a
scheduled command, and there is no outbox.

Target:

```
Domain action
  └─ writes business row + outbox_events row  (same transaction)
       └─ relay worker (queue)  ──→ broadcast (Reverb)
                                ├─→ webhook delivery (signed, retried)
                                ├─→ notification fan-out (in-app/push/email)
                                └─→ analytics/audit projection
```

`outbox_events(id, event_type, aggregate_type, aggregate_id, payload, available_at, attempts,
processed_at, last_error)`. Delivery is at-least-once; consumers deduplicate by `event_id`
(consistent with the existing webhook `id` dedupe instruction in `README.md`).

This preserves every existing listener — they simply move behind the relay.

---

## 7. API architecture (target)

| Concern | Target |
| --- | --- |
| Canonical surface | `/api/v1` (unchanged envelope) |
| Legacy surface | `/api` — deprecated alias, frozen shape, `Deprecation` + `Sunset` headers |
| Versioning | URL path; `/api/v2` only for a genuine break, with dual-run |
| Contract | `docs/openapi.yaml` + CI gate (`ApiDocsTest`) required green |
| Auth | Sanctum bearer; abilities enforced per route group |
| Errors | Enumerated error codes, same envelope |
| Inbound webhooks | `/api/v1/webhooks/{provider}`, signed, idempotent |
| Pagination | Cursor pagination available additively on high-volume lists |
| Rate limits | Per-user and per-IP on auth; per-tenant on enterprise routes |
| Localization | `Accept-Language` → `lang/{en,my}` |

---

## 8. Frontend architecture (target)

The PWA stays vanilla JS. The target is **modularisation, not a framework**:

1. Split `app.js` into ES modules by view group (`views/market/*`, `views/wallet/*`, …), keeping
   the existing 207 view behaviours.
2. Introduce a small router with `history.pushState` so views become deep-linkable. This is
   additive: existing hash/internal navigation continues to work.
3. Replace the mini-app `case` switch with registry-driven launch, falling back to the switch.
4. Add an i18n dictionary layer (`en`, `my`) — no string rewrite in one pass; extract
   incrementally.
5. Keep `API_BASE` switchable so the client can move from `/api` to `/api/v1` under a flag.
6. Keep the service worker and PWA manifest; bump cache version with each release (existing
   practice: `atutu-shell-v22`).

No bundler is required. Native ES modules are supported by every target browser.

---

## 9. Observability and operations (target)

| Capability | Today | Target |
| --- | --- | --- |
| Error tracking | none | Sentry (or equivalent) on web + queue + scheduler |
| Structured logs | Laravel log | JSON logs with `request_id` correlation (already present) |
| Metrics | none | Ledger sum, order throughput, redemption rate, queue depth |
| Alerts | none | Ledger imbalance = page; mock driver in prod = page |
| Backups | manual note | Scheduled dump + weekly restore drill |
| CI/CD | `.github/workflows/ci.yml` authored 2026-11-23, never executed (no remote) — `scripts/ci/run-all.sh` runs the same gates locally | Tests, Pint, PHPStan (new code), OpenAPI gate, MySQL lane |
| Test engines | SQLite only | SQLite + MariaDB |

Ledger integrity becomes a scheduled invariant check (it is already queryable and already zero):

```sql
SELECT SUM(balance) FROM wallets;                                  -- must be 0
SELECT COUNT(*) FROM wallet_transactions WHERE entry_group IS NULL; -- must be 0
```

---

## 10. Data architecture (target)

- **Money:** BIGINT minor units + explicit `currency` column on every new money table. Existing
  `decimal` columns are inventoried and left alone unless a migration is separately approved.
- **External identifiers:** ULID/UUID for anything exposed beyond the API boundary.
- **Currencies:** `currencies(code, minor_units, symbol)` + `exchange_rates(base, quote, rate,
  effective_at)`.
- **Media:** `media_assets` + `media_variants` to stop 9 modules each storing their own paths.
- **Search:** an interface (`SearchService`) with a DB implementation today and an engine later;
  no route changes when it is swapped.
- **Partitioning:** documented strategy for `audit_logs`, `wallet_transactions`, `messages`,
  `device_events` before any passes ~10M rows.

---

## 11. Security target

| Control | Today | Target |
| --- | --- | --- |
| Admin authorization | one boolean | roles + permissions, least privilege |
| MFA | none | TOTP for admin and merchant finance users |
| Session/token | 12 h bearer, abilities unenforced | abilities enforced, refresh endpoint, revocation UI |
| PII | encrypted + blind index | same, plus key sentinel, reindex command, export |
| Uploads | 22 validated sites | central validation + malware scan |
| Webhooks | outbound signed | inbound signed + idempotent |
| OTP | fixed code in dev, no guard | production guard, per-phone + per-IP throttle |
| Secrets | `.env` | same, with CI secret scanning |
| Rate limits | ~30 named | plus per-tenant budgets |

---

## 12. What does NOT change

Explicitly preserved, to be restated in every phase review:

- Laravel 12, modular monolith, `app/Modules/*`.
- The double-entry wallet ledger and its service API.
- `/api/v1` envelope, pagination metadata, `request_id`.
- Sanctum bearer authentication.
- Reverb realtime and the 5 existing channels.
- The PWA shell, design language, navigation model and the 207 view behaviours.
- The Blade admin console and the merchant portal.
- The 27 seeded mini apps and their slugs.
- All 176 tables (additive changes only).
- The 817-test suite (extended, never replaced).

---

## 13. Architecture decision record index (to be written in Phase 1–2)

| ADR | Decision |
| --- | --- |
| ADR-001 | Keep the modular monolith; no service extraction |
| ADR-002 | `/api` becomes a deprecated alias of `/api/v1` |
| ADR-003 | Business Accounts is the canonical membership/tenant model |
| ADR-004 | Roles/permissions additive alongside `is_admin` |
| ADR-005 | Ledger stays the single money authority; currency added additively |
| ADR-006 | Outbox for all cross-boundary events |
| ADR-007 | Mini app registry drives launch; client switch is fallback |
| ADR-008 | Native ES modules, no frontend framework migration |
| ADR-009 | Sandbox adapters must pass a shared conformance suite |
| ADR-010 | MySQL test lane is mandatory for migrations and ledger |

---

## 14. Conclusion

The target architecture is the current architecture with three things added: **a real
authorization and tenancy model**, **a proper event and integration boundary**, and **a module
registry that can activate apps without a release**. Everything else — the ledger, the API
envelope, the PWA, the consoles, the 176 tables — is preserved.

That is deliberate. The audit found a system whose foundations are sound and whose gaps are
specific. The transformation is therefore a series of additive reinforcements, not a
replacement, and it can be executed while the platform continues to run.
