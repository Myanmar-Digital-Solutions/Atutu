# ATUTU Transformation Plan

Phase 0 deliverable · Evidence date: 2026-11-06
Status: **PLANNED** — no phase below has started. This plan is the proposal for approval.

Governing rule: **all work is additive.** No phase may delete working functionality, rewrite
the frontend, break an existing API contract, or drop a table, column or row. Where a change
requires restructuring, the plan introduces the new shape alongside the old and retires the old
only after a documented, tested cutover.

---

## 1. Where we are, precisely

| Signal | Value |
| --- | --- |
| Modules | 36 (`app/Modules/*`) |
| Tables | 176, 379 FKs, 0 without a primary key |
| Migrations | 102, all `Ran` |
| Routes | 1,838 — 660 `/api/v1`, 660 legacy `/api`, 500 admin, 9 merchant, 9 other |
| Tests | 817 · 7,667 assertions · 816 pass · 1 fail (`ApiDocsTest`) |
| Test engine | SQLite `:memory:` (runtime is MariaDB) |
| OpenAPI | 500 documented paths; 52 live routes undocumented |
| Wallet ledger | verified zero-sum, 93/93 paired legs, all groups net zero |
| Commerce data | 0 orders, 0 Trade rows — code-complete, unproven |
| Mini apps | 27 registry rows, 8 columns, activation needs a frontend release |

Full evidence: `ATUTU_SYSTEM_AUDIT.md`, `ATUTU_FEATURE_INVENTORY.md`,
`ATUTU_DATABASE_AUDIT.md`, `ATUTU_API_INTEGRATION_MAP.md`, `ATUTU_TECHNICAL_DEBT.md`.

---

## 2. Phase model

Every phase has: **goal**, **scope**, **explicitly out of scope**, **exit criteria** (verifiable),
and **rollback**. A phase does not start until the previous phase's exit criteria are met and
recorded in `docs/atutu/PROGRESS.md`.

```
Phase 0  Audit & plan           ← COMPLETE (awaiting review)
Phase 1  Stabilise              ← no UI change, no contract change
Phase 2  Foundation             ← roles, tenancy, API surface, i18n, module registry
Phase 3  Money & integrations   ← real payment adapter, callbacks, currency
Phase 4  Commerce proof         ← make Shop and Trade work on real data
Phase 5  Member experience      ← PWA modularisation, deep links, discovery
Phase 6  Merchant & enterprise  ← crew, KYB, campaigns, tenant console
Phase 7  Scale & hardening      ← search, cache, partitioning, observability
```

---

## 3. Phase 1 — Stabilise (no visible change)

**Goal:** remove the five S1/S2 risks that make any further work unsafe. Absolutely no feature
work, no API shape change, no UI change.

### Scope

| # | Task | Debt | Acceptance |
| --- | --- | --- | --- |
| 1.1 | OTP production guard | TD-04 | Boot throws when `APP_ENV=production` and `ATUTU_OTP_FIXED_CODE` non-empty; test proves it |
| 1.2 | `business_id` guard migration | TD-01 | New nullable column + backfill from `business_vendor`; historical migration untouched; test on MariaDB |
| 1.3 | Drop-column CI check | TD-01 | A script fails the build on `dropColumn`/`dropForeign` in any new `up()` |
| 1.4 | Blind-index key sentinel | TD-02 | Boot compares a sentinel hash; mismatch refuses to start with a clear message |
| 1.5 | `data:reindex` command | TD-03 | Re-hashes users under a new key; dry-run, batch, resume, tested rollback |
| 1.6 | `data:export` command | TD-03 | JSON export for one user; no PII in logs |
| 1.7 | Schema baseline | TD-37 | `SHOW CREATE TABLE` for all live tables committed under `docs/atutu/schema-baseline/` |
| 1.8 | Reproducibility gate | TD-37 | `migrate:fresh --seed` on scratch MariaDB diffed against baseline; zero drift |
| 1.9 | Backup + restore drill | TD-05 | Scripted dump + restore, verified by row counts and `SUM(wallets.balance)=0` |
| 1.10 | Document 52 routes | TD-07 | `ApiDocsTest` green |
| 1.11 | MySQL test lane | TD-16 | Migrations + ledger suite run against MariaDB in CI |
| 1.12 | CI pipeline | TD-17, TD-18 | SQLite + MariaDB tests, OpenAPI gate, reproducibility, destructive guard, Pint (Phase 1 paths) on every PR; PHPStan deferred until the legacy baseline is clean |
| 1.13 | Docs rewrite | TD-36, TD-45 | `STATE.md` corrected; `docs/atutu/README.md` is the entry point |
| 1.14 | Ledger additive columns | TD-29 | `currency`, `reverses_transaction_id`, unique `(entry_group, wallet_id, type)`; backfill; zero-sum still holds |
| 1.15 | PHP version alignment | TD-39 | **Deferred** — CI uses 8.3; the local XAMPP CLI remains 8.2.12 |

### Out of scope

Any UI, any endpoint addition/removal, any role or tenant work, any provider adapter.

### Exit criteria

- Suite green (818+ tests, 0 failures) on **both** SQLite and MariaDB lanes.
- `migrate:fresh --seed` reproduces the baseline with zero diff.
- Restore drill succeeds and the ledger is zero-sum after restore.
- CI runs on every PR and is required.
- No new `dropColumn`/`dropForeign` can merge.

### Rollback

Every item is additive or a script. The only schema change (1.14) adds nullable columns and an
index. Rollback = restore from the Phase-1 drill backup.

**Risk if skipped:** TD-01 and TD-02 can destroy data or lock out every user. Phase 1 is not
optional.

---

## 4. Phase 2 — Foundation

**Goal:** give the platform the enterprise primitives it lacks — authorization, tenancy,
a single API surface, localization, and a module registry that can activate apps.

### Scope

| # | Task | Debt | Acceptance |
| --- | --- | --- | --- |
| 2.1 | ADR-002 + `/api` deprecated alias | TD-06 | `/api` returns identical payloads to v1 through a shim; `Deprecation`/`Sunset` headers; legacy tests frozen |
| 2.2 | PWA base switchable | TD-06 | `API_BASE` flag moves the PWA to `/api/v1`; per-path compatibility test for the 111 paths |
| 2.3 | Roles & permissions tables | TD-09 | `platform_admin` seeded to all `is_admin` users; dual-read; ADR-004 |
| 2.4 | Admin route permissions | TD-09 | 500 admin routes declare permissions; `is_admin` still honoured |
| 2.5 | Tenancy ADR | TD-10 | ADR-003 ratified: Business Accounts canonical; adapters for merchant/organization/vendor documented |
| 2.6 | Membership adapters | TD-10 | Read-path adapters for `merchant_users`, `trade_organization_members`, `vendors`; no writes moved yet |
| 2.7 | Localization scaffolding | TD-14 | `lang/{en,my}`; API messages extracted; `Accept-Language` honoured; UI dictionary layer started |
| 2.8 | Mini app registry extension | TD-11 | Additive columns; enriched `GET /mini-apps` (backward compatible); `GET /mini-apps/{slug}/launch` |
| 2.9 | PWA registry launch | TD-11 | New app activates without a frontend release; `case` switch becomes fallback |
| 2.10 | Sanctum abilities | TD-23 | `ability:` middleware on mobile routes; token refresh endpoint (TD-24) |
| 2.11 | MFA for admin | TD-26 | TOTP enrolment and challenge for `platform_admin` |

### Out of scope

Moving write paths to the tenant model; payment providers; any commerce change.

### Exit criteria

- `/api` and `/api/v1` return equivalent data for a scripted sample of endpoints.
- An admin with a narrow role can do exactly what that role allows — proven by test.
- A new mini app appears and launches from the registry with **no** frontend deploy.
- API messages render in Burmese and English from the same request.

### Rollback

Roles/permissions are additive and dual-read (`is_admin` still works). `/api` shim is a route
change that can be reverted by config. Registry columns are nullable.

---

## 5. Phase 3 — Money and integrations

**Goal:** make money real and integrations honest.

### Scope

| # | Task | Acceptance |
| --- | --- | --- |
| 3.1 | `PaymentGateway` conformance suite | One shared test every adapter must pass |
| 3.2 | First real provider adapter (sandbox) | Selected by `ATUTU_PAYMENT_DRIVER`; `"mode":"sandbox"` in API; UI banner |
| 3.3 | Inbound webhook route | `POST /api/v1/webhooks/{provider}` — signature verified, `idempotent`, ledger-posting |
| 3.4 | Per-provider contra accounts | Additive ledger accounts; existing `gateway` untouched |
| 3.5 | Reconciliation | `ledger_reconciliations` + admin view; variance surfaced |
| 3.6 | Ledger period close | `ledger_periods` + close command + trial balance |
| 3.7 | Currency registry + FX | `currencies`, `exchange_rates`; money formatter; ATT default preserved |
| 3.8 | Real SMS adapter (sandbox) | `SmsSender` implementation + conformance test + delivery failure retry |
| 3.9 | Email channel | Mail notification channel on Notifications module (TD-25) |
| 3.10 | Outbox | `outbox_events` + relay; existing listeners move behind it (TD-20) |
| 3.11 | Upload hardening | Central validation + malware scan (TD-31) |

### Out of scope

Removing the mock driver (it stays for dev and tests); changing existing wallet balance maths.

### Exit criteria

- A sandbox payment completes end-to-end: request → provider → webhook → two ledger legs →
  visible in wallet — with a reconciliation row matching.
- Trial balance closes to zero for a test period.
- No event is lost when the queue is stopped and restarted (outbox proof).

---

## 6. Phase 4 — Commerce proof

**Goal:** prove that Shop and Trade work on real data, because right now neither has ever
processed an order.

### Scope

| # | Task | Acceptance |
| --- | --- | --- |
| 4.1 | Seeded end-to-end scenarios | Vendors, products, carts, orders, refunds, returns across 3 venders; automated |
| 4.2 | Trade v2 end-to-end | Organization → product → RFQ → quote → negotiation, automated |
| 4.3 | Shop smoke suite | Order lifecycle incl. discount, coupon, refund, stock movement |
| 4.4 | Trade gaps decision | ADR on purchase orders / contracts / escrow / shipments / disputes — build or defer explicitly |
| 4.5 | Commerce analytics | Revenue, AOV, refund rate, stock turnover over seeded data |
| 4.6 | Ledger postings verified | Shop orders post clearing legs; settlement zeroes `shop_clearing` |

### Out of scope

New Trade features not in the ADR; marketplace UI.

### Exit criteria

- Commerce suites run in CI against MariaDB with real rows.
- `shop_clearing` returns to zero after settlement in the seeded scenario.
- Every Trade state transition is event-emitting and audit-logged.

---

## 7. Phase 5 — Member experience

**Goal:** modernise the PWA without replacing it.

### Scope

| # | Task | Acceptance |
| --- | --- | --- |
| 5.1 | ES module split | `app.js` split by view group; behaviour identical (regression checklist per view) |
| 5.2 | History routing | `pushState`/`popstate`; existing 207 views deep-linkable; back button works |
| 5.3 | Discovery upgrade | Registry-driven mini app grid; per-country/language filtering |
| 5.4 | Wallet and savings UX | Unify mini app wallet entry with main wallet screen (one screen, not two) |
| 5.5 | Accessibility pass | Keyboard nav, focus order, contrast on core flows |
| 5.6 | Offline/PWA | Service worker cache strategy per route; offline shell |
| 5.7 | i18n UI rollout | Burmese + English across member flows |

### Out of scope

Any framework migration; any design-language replacement.

### Exit criteria

- Every previously working view still works, verified against a written checklist.
- Direct URL to any view loads correctly; browser back returns to the previous view.
- Lighthouse PWA + accessibility scores recorded as a baseline and improved.

---

## 8. Phase 6 — Merchant and enterprise

**Goal:** close the merchant and tenant gaps that block B2B revenue.

### Scope

| # | Task | Acceptance |
| --- | --- | --- |
| 6.1 | Merchant crew | Invite, role, disable — endpoints + portal (was a Phase 6 follow-up) |
| 6.2 | KYB pipeline | Upload, review queue, status; backfilled into `kyc_*` |
| 6.3 | Offer authoring | Merchants create/edit offers with media and rules (admin approves) |
| 6.4 | Campaigns | Featured collections, scheduled promotions |
| 6.5 | Merchant analytics | Redemptions, savings generated, repeat rate |
| 6.6 | Tenant console | Business-level view over the canonical membership model |
| 6.7 | Invoicing | `invoices` + `invoice_lines` for tenant and Trade billing |

### Exit criteria

- A merchant onboards, passes KYB, publishes an offer, and sees a redemption — without admin
  intervention beyond approval.
- Crew roles are enforced by permission tests.
- A business tenant sees only its own data.

---

## 9. Phase 7 — Scale and hardening

**Goal:** make it operate at enterprise scale.

### Scope

| # | Task | Acceptance |
| --- | --- | --- |
| 7.1 | Search service | Interface + engine; offers, products, jobs, Trade indexed |
| 7.2 | Redis cache | Public catalog cached with tags; private data never cross-user cached |
| 7.3 | Partitioning | `audit_logs`, `wallet_transactions`, `messages`, `device_events` |
| 7.4 | Observability | Sentry, metrics, alerts (ledger imbalance, mock in prod, queue depth) |
| 7.5 | Load testing | Redemption concurrency, wallet transfer concurrency, catalog read |
| 7.6 | Geospatial | Nearby merchants with a spatial index |
| 7.7 | DR | Documented RPO/RTO; restore drill on a schedule |

### Exit criteria

- p95 latency targets met under recorded load.
- Ledger invariants hold under concurrency tests.
- Alerts fire in a drill.

---

## 10. Estimation and sequencing

Relative sizing only; no calendar commitment until Phase 1 is complete and measured.

| Phase | Effort | Blocks | Can run in parallel with |
| --- | --- | --- | --- |
| 1 Stabilise | M–L | everything | — |
| 2 Foundation | L | 3, 5, 6 | 3 (provider adapters) partially |
| 3 Money | L | 4, 6 | 5 (PWA modules) |
| 4 Commerce proof | M | 6 | 5 |
| 5 Member UX | L | — | 3, 4 |
| 6 Merchant/enterprise | L | — | 7 |
| 7 Scale | L | — | 6 |

Critical path: **1 → 2 → 3 → 4 → 6**.

---

## 11. What we will not do

Stated explicitly because the master specification forbids it:

- We will not rebuild the Laravel application.
- We will not replace the vanilla-JS PWA with a framework.
- We will not drop the Blade admin console or merchant portal.
- We will not change `/api/v1` response shapes without a deprecation window.
- We will not drop tables, columns, or user data.
- We will not introduce a second wallet, ledger, auth system or user model.
- We will not present a mock as a production integration.
- We will not claim a phase is complete without a passing test or a browser verification.

---

## 12. Governance per phase

For every phase, before it is marked complete:

1. `docs/atutu/PROGRESS.md` updated with tasks, evidence and test counts.
2. Test log appended with command and result.
3. Any ADR written and indexed in `ATUTU_TARGET_ARCHITECTURE.md` §13.
4. Contract gate (`ApiDocsTest`) green.
5. MySQL lane green.
6. Ledger invariants re-verified.
7. A short rollback note added to the phase record.

---

## 13. Recommended first implementation tasks

If approval is given, Phase 1 starts with these, in this order:

1. **OTP production guard** — one test, closes an auth hole (TD-04).
2. **`business_id` guard migration** — the only known destructive path (TD-01).
3. **Schema baseline dump + `migrate:fresh --seed` reproducibility gate** — establishes truth
   before anything changes (TD-37).
4. **Backup + restore drill** — makes every later step reversible (TD-05).
5. **Blind-index sentinel + `data:reindex`/`data:export`** — removes the login-failure cliff
   (TD-02, TD-03).
6. **Document the 52 routes** — turns the contract gate green again (TD-07).
7. **MySQL test lane + CI** — locks all of the above in (TD-16, TD-17).

Nothing in that list changes a user-visible surface. That is the point: the first work done on
this platform should be the work that makes everything after it safe.

---

## 14. Approval gate

Phase 0 is complete when this plan is reviewed. **Phase 1 does not begin until the plan is
approved.** No code outside `docs/` has been changed during Phase 0.
