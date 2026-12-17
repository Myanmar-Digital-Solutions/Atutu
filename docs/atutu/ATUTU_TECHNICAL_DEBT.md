# ATUTU Technical Debt Register

Phase 0 · Evidence date: 2026-11-06
Scope: structural, security, operational and product debt found during the full repository
audit. Each item is ranked, evidenced and given an additive remediation path.

Status vocabulary: **WORKING** · **PARTIAL** · **INCOMPLETE** · **ENHANCE** · **DESIGN-ONLY** ·
**PLANNED** · **EXTERNAL** (see `README.md`).

---

## 0. How to read this register

Each entry: **ID · severity · evidence · impact · remediation · cost · phase**.
Severity is blast radius × likelihood, not effort:

- **S1** — data loss, security breach, or unrecoverable failure possible today.
- **S2** — blocks the enterprise target or silently produces wrong results.
- **S3** — slows delivery, obscures truth, or will become S2 at scale.
- **S4** — cosmetic/maintainability.

Cost is a rough band: **S** (< 1 day) · **M** (1–3 days) · **L** (1–2 weeks) · **XL** (multi-week).

---

## 1. Baseline health

| Signal | Value |
| --- | --- |
| Test suite | 817 tests · 7,667 assertions · 816 pass · **1 fail** |
| Duration | 683.56 s (~11.4 min) |
| Failing test | `ApiDocsTest` — 52 undocumented routes |
| Test DB | SQLite `:memory:` (runtime is MariaDB) |
| Static analysis | none in CI (no PHPStan/Psalm/Pint gate observed) |
| CI/CD | **absent** — no pipeline config found |
| Lint/format gate | none enforced |
| APM / error tracking | none (no Sentry, no Telescope in production config) |

The suite is genuinely large and exercises real logic. Its weaknesses are that it runs on the
wrong engine and it is the *only* gate.

---

## 2. S1 — Critical

### TD-01 · Destructive `up()` migration already in the tree

**Severity S1 · Cost M · Phase 1**

`2026_11_30_000003_create_business_vendor_table.php` drops `vendors.business_id` inside `up()`.
On any database holding that column's data, `php artisan migrate` discards it silently. SQLite
tests do not catch this (`dropForeign` is a no-op there).

**Remediation:** never edit the historical migration. Ship a new guard migration that
re-introduces `business_id` as nullable, backfills from `business_vendor`, and keeps the
pivot authoritative until a verified cutover. Add a CI check that flags `dropColumn` /
`dropForeign` in `up()`.

### TD-02 · Blind-index key is an unrecoverable single point of failure

**Severity S1 · Cost M · Phase 1**

`users.phone_index`, `username_index`, `email_index`, `name_index` are deterministic hashes
from an environment secret. Rotating `APP_KEY` or the salt makes every existing row unfindable
with no error — login fails for all users and there is no re-index migration.

**Remediation:** document the key as immutable; add a startup check that compares a stored
sentinel hash against the current key and refuses to boot on mismatch; add a re-index command
that re-hashes from decrypted values under a new key, with a tested rollback.

### TD-03 · Blind-indexed identity with no recovery path

**Severity S1 · Cost M · Phase 1**

Related to TD-02: because PII is encrypted with custom casts and only the deterministic index is
queryable, there is no mechanism to recover a user whose index row was written under a
different key, and no export path (`AccountController` has delete only, no export).

**Remediation:** ship `data:export` (user-scoped JSON) and `data:reindex` commands before any
key-adjacent change.

### TD-04 · Development OTP `123456` has no production guard

**Severity S1 · Cost S · Phase 1**

`config/atutu.php` → `'fixed_code' => env('ATUTU_OTP_FIXED_CODE', '123456')`. The payment mock
has a fail-fast production guard in `AppServiceProvider`; the OTP path does not.

**Remediation:** add an equivalent guard: `APP_ENV=production` + non-empty `fixed_code` →
throw at boot. One test.

### TD-05 · No tested backup or restore

**Severity S1 (operational) · Cost M · Phase 1**

`README.md` says "back up the database" but there is no schedule, no test, no restore drill.
Any destructive migration is unrecoverable.

**Remediation:** scripted `mysqldump` + restore rehearsal onto a scratch schema, run weekly,
with the restore verified by a row-count and ledger-sum comparison.

---

## 3. S2 — Blocks the enterprise target

### TD-06 · Dual API surfaces with divergent response shapes

**Severity S2 · Cost L · Phase 1–2**

`routes/api.php` is registered twice (`/api` raw, `/api/v1` enveloped). The PWA calls the raw
surface. See `ATUTU_API_INTEGRATION_MAP.md` §1.

**Remediation:** make `/api` a deprecated alias delegating to the v1 handler via a
compatibility shim; migrate the PWA behind a runtime flag; contract-test both.

### TD-07 · OpenAPI gate failing — 52 undocumented live routes — **RESOLVED in Phase 1**

**Severity S2 · Cost M · Phase 1**

Trade v2 (48 routes) and vendor product media/variant (4 routes) were absent from
`docs/openapi.yaml`; later wave payment routes and trade reviews went missing too. The gate
was red, which meant it no longer signalled new regressions.

**Resolution:** all routes are documented, including `/payments/wave/callback`,
`/wallet/topups/wave`, `/trade/suppliers/{organization}/reviews`,
`/trade/orders/{order}/reviews` and `/trade/reviews/{review}/reply`. `ApiDocsTest` is green
(4 tests, 19 assertions) and runs in CI.

**Remaining:** route churn is still manual — a pre-commit check would catch it earlier. The
prediction came true on 2026-11-23: `POST /api/v1/prices/scan` (the Prices AI scanner) shipped
undocumented and the gate was red again until it was described in `docs/openapi.yaml`.

### TD-08 · Payments and biller are mock-only with no inbound webhooks

**Severity S2 · Cost L · Phase 3**

`PaymentGatewayManager` resolves only `'mock'`. No `POST /webhooks/{provider}` route exists, so
settlement is manual (`wallet_topup_reviews`).

**Remediation:** implement at least one real `PaymentGateway` behind `ATUTU_PAYMENT_DRIVER`
with sandbox credentials, a conformance test, and an `idempotent` provider callback route.
Label everything sandbox until credentials are provisioned.

### TD-09 · No roles or permissions — `is_admin` boolean only

**Severity S2 · Cost L · Phase 2**

`EnsureUserIsAdmin` checks a single boolean. All 500 admin routes share one privilege level.
No policy layer beyond two policies.

**Remediation:** additive `roles` / `permissions` / `model_has_roles` tables (Spatie-compatible
shape), ADR documenting the migration from `is_admin`, and a dual-read period where both are
consulted.

### TD-10 · Four incompatible membership models, no tenant concept

**Severity S2 · Cost XL · Phase 2–3**

`merchant_users`, `business_members`/`business_roles`/`business_invites`,
`trade_organization_members`, and `vendors.user_id` each model "a user belongs to an entity"
differently. No `tenant_id` anywhere.

**Remediation:** ADR choosing `businesses`/`business_members` as the canonical model; adapters
for the other three; no fifth model. Tenant scoping added read-path first.

### TD-11 · Mini App registry cannot activate an app

**Severity S2 · Cost L · Phase 2**

`mini_apps` has 8 columns (id, slug, name, description, icon, color, position, is_active). The
member UI routes each app through a hard-coded `case` switch in `app.js` (207 branches). A new
app needs a frontend release.

**Remediation:** extend the registry additively (version, launch URL/route, capability
descriptor, countries, languages, permissions) and add a generic launch route; the `case`
switch becomes a fallback, not the mechanism.

### TD-12 · Communication and marketplace modules import `User` directly

**Severity S2 · Cost XL · Phase 3+**

205 PHP files across modules import `App\Modules\Users\Models\User` directly. There is no
shared identity contract. Any user-model change is a 205-file ripple.

**Remediation:** introduce a read-only `IdentityContract` interface with `User` as the only
implementation; migrate module-by-module, starting with the modules that already have tests.

### TD-13 · Multi-currency represented by 45 free-text columns

**Severity S2 · Cost L · Phase 3**

45 currency columns default `'ATT'`, no currency registry, no FX table, and
`wallet_transactions` has no currency column at all.

**Remediation:** additive `currencies` + `exchange_rates`; add `currency` to
`wallet_transactions`; normalise new work to BIGINT minor units; do not rewrite existing
`decimal` columns without a migration plan.

### TD-14 · No localization

**Severity S2 · Cost M · Phase 2**

No `lang/` directory, no `__()` in Blade, inline English and some hard-coded Burmese in
`app.js`. The platform cannot ship a second locale, which blocks the global target.

**Remediation:** add `lang/{en,my}` and a translation helper; extract API messages first (they
are few), then UI dictionaries. No UI rewrite required.

---

## 4. S3 — Slows delivery, will become S2 at scale

| ID | Debt | Evidence | Remediation | Cost |
| --- | --- | --- | --- | --- |
| TD-15 | Monolithic 1.1 MB `app.js` | 24,722 lines, 309 API calls, 207 view branches, no modules | Introduce ES modules per view group; no framework change | L |
| TD-16 | SQLite-only test lane — closed on the engine half | `phpunit.mysql.xml` runs against both scratch schemas (`scripts/ci/reset-mysql-test-databases.sh`) and measured 61 → **0** MySQL-only defects on 2026-11-23 (2,625 passed / 5 failed / 2 skipped in 1,990 s). The five left fail identically on SQLite: Harvest, Go cockpit and income-catalogue work other agents had mid-flight, not engine divergence | Apply the 5 pending migrations to live `atutu`; the three feature owners settle their own assertions | S |
| TD-17 | No CI/CD — workflow authored, unobservable | `.github/workflows/ci.yml` (Pint, schema, contract, SQLite, MariaDB) exists as of 2026-11-23; the repo has no git remote so no run has ever executed | Push to a host and confirm the five jobs; until then `scripts/ci/run-all.sh` is the gate | S |
| TD-18 | No static analysis | none observed | PHPStan level 5+ incremental on new code | M |
| TD-19 | 11-minute test suite | 683 s | Parallel test runner; split integration vs unit | S |
| TD-20 | Fire-and-forget events | no outbox table; broadcasts/webhooks best-effort | `outbox_events` + relay worker | L |
| TD-21 | No search index | ad-hoc LIKE queries across modules | `search_documents` or Meilisearch behind an interface | L |
| TD-22 | Settings sprawl | `settings` + 4 `*_settings` tables | Single typed settings service with audit | M |
| TD-23 | ~~Sanctum abilities unenforced~~ | ~~`['mobile']` created, never checked~~ | Resolved 2026-11-11: `token.ability` middleware on both API surfaces | S |
| TD-24 | ~~Sanctum 12 h expiry, no rotation UX~~ | ~~`config/sanctum.php`~~ | Resolved 2026-11-11: `/auth/refresh` + paired-token rotation; PWA auto-refresh | S |
| TD-25 | No email channel | notifications in-app + push only | Mail channel on Notifications module | M |
| TD-26 | No MFA | no tables, no flow | TOTP for admin first | M |
| TD-27 | No APM/Sentry | none | Sentry + structured log shipping | S |
| TD-28 | ~~No rate limiting on auth OTP request~~ | ~~limiter exists but OTP request is lenient~~ | Resolved 2026-11-11: per-IP minute + per-identity window limiters | S |
| TD-29 | Ledger lacks reversal lineage | no `reverses_transaction_id` | Additive column + service support | M |
| TD-30 | Ledger lacks period close | no `ledger_periods` | Additive table + close command | L |
| TD-31 | No upload malware scan | 22 upload validation sites, no AV | ClamAV scan job on media disk | M |
| TD-32 | No TURN / E2EE | `turn_url => null` | TURN relay + documented E2EE gap | M |
| TD-33 | Commerce and Trade never exercised with data | 0 orders, 0 Trade rows | Seeded end-to-end scenario + smoke test | M |
| TD-34 | Merchant portal is 9 routes | no crew, KYB, campaigns, offer editing | Phase 6/10/11 follow-ups | L |
| TD-35 | `adjustments` contra account at −853M | migration seed | Document as seed, never present unlabelled | S |
| TD-36 | Stale docs | `STATE.md` says Trade v2 design-only (runtime exists); old audit says 1,344 routes; its Phase 1 block claimed an 187-table baseline, a green reproducibility gate and a `ci.yml` that was not in the tree — corrected 2026-11-23 | Rewrite STATE.md against this audit | S |
| TD-37 | Reproducibility gate real; live schema now current | The gate could never pass: `schema:baseline` dumped the default connection only, so the suite tables were absent from the snapshot (471 tables now, 370 + 101). Rebuild compares clean after the 2026-11-23 regeneration from a scratch database. The same day the 5 pending migrations plus the `award_votes` rescope below (6 in all) were applied to live `atutu` + `atutu_business` after full `mysqldump` backups, so production now matches the reviewed migration set. `schema:baseline --check` **against live** still reports 62 index *names* that differ (`…_index` on a fresh build, `…_foreign` where the FK auto-created the backing index years ago) plus 3 redundant indexes live carries — same columns, same coverage. Compare a scratch rebuild, not a long-lived database | Decide whether to rename the 62 indexes for cosmetics (each rename is an `ALTER TABLE` on a live table) or record the naming rule and leave them | S |
| TD-38 | No deprecation policy | OpenAPI has none | Add policy + `Deprecation`/`Sunset` headers | S |
| TD-39 | PHP version mismatch — resolved on the CLI | `composer.json` requires `^8.3`. The shell `php` is 8.4.27 (winget), `C:\xampp\php\php.exe` 8.5.12, and `.github/workflows/ci.yml` pins 8.4. Nothing runs 8.2 any more, so the old "local 8.2.12" note was stale. What is left is the spread between the Apache runtime (8.5) and CI (8.4) | Pin the XAMPP Apache module to the same 8.4 CI exercises, or raise CI to 8.5 and record which one is authoritative | S |
| TD-40 | Orphan tables with no writer | `app_banners`, `app_slots`, `trade_units`, `trade_incoterms`, `trade_currencies`, `market_settings` | Confirm writer or label DESIGN-ONLY | S |
| TD-41 | Migrations were edited after they had run — gate now blocks it | `migrations` stores a file *name*, so an edited migration is never replayed and the database quietly keeps the old shape. Found while bringing live up to date 2026-11-23: `award_votes_idempotency_unique` was still `(idempotency_key)` although `2027_03_09_000002` had declared `(user_id, idempotency_key)` for weeks — a second member reusing a client-invented key took a duplicate-key error on a vote the code says is legal. `2027_05_10_000001_rescope_award_vote_idempotency_unique_to_member.php` rebuilt it on live (174 rows intact), and `scripts/ci/check-migration-immutability.php` + `docs/atutu/schema-baseline/applied-migrations.json` now fail CI when a recorded migration's statements change; adding a new migration is always allowed, `--record` re-baselines deliberately | Anyone tempted to re-edit `2027_03_09_000002`: write the follow-up migration instead. Nothing forces the gate on hosts that ignore `ci.yml`, so the manifest hash is the only memory that an applied file changed | S |

---

## 5. S4 — Maintainability

| ID | Debt | Remediation |
| --- | --- | --- |
| TD-41 | 176 tables, 36 modules, naming drift (`market_*` vs `mingalarpar` vs `trade_*`) | Naming convention ADR for new tables only |
| TD-42 | Mixed date/soft-delete conventions | Per-table register in schema baseline |
| TD-43 | Error `code` strings not enumerated | Central error-code enum |
| TD-44 | Admin console has 244 flat Blade views | Shared partials, no rewrite |
| TD-45 | No developer onboarding doc aligned to reality | Rewrite `STATE.md` + `docs/atutu/README.md` as entry point |

---

## 6. Debt that is actually an asset — preserve

This audit is deliberately not only a defect list. The following are strong and must not be
touched except additively:

- **Double-entry wallet ledger** — verified zero-sum, 93/93 paired legs, all entry groups net
  zero, no ungrouped rows. This is rare and correct.
- **Idempotency middleware** — 77 route declarations.
- **Request tracing** — `request_id` on every `/api/v1` response and in logs.
- **~30 named rate limiters**.
- **Fail-fast production guard for mock payments**.
- **379 foreign keys, 0 tables without a primary key**.
- **817-test suite with real assertions** (7,667) even if on the wrong engine.
- **`ApiDocsTest` coverage gate** — it is failing correctly; the failure is the contract's
  debt, not the gate's.
- **Audit logging on the money paths** (wallet, redemption, bill review).

---

## 7. Prioritised backlog

Ordered by severity × unblocking value. This is the input to
`ATUTU_TRANSFORMATION_PLAN.md`.

### Now (Phase 1 — stabilise, additive only)

1. TD-04 OTP production guard · S
2. TD-01 business_id guard migration + drop-column CI check · M
3. TD-02/TD-03 blind-index sentinel + `data:reindex` + `data:export` · M
4. TD-37 `migrate:fresh --seed` reproducibility gate + schema baseline dump · M
5. TD-05 backup + restore rehearsal · M
6. TD-07 document 52 routes, green OpenAPI gate · M
7. TD-16 MySQL migration/ledger test lane · M
8. TD-17/TD-18 CI: tests + Pint + OpenAPI + MySQL lane · M
9. TD-36/TD-45 rewrite onboarding docs · S

### Next (Phase 2 — foundation)

10. TD-06 `/api` deprecated alias + PWA migration flag · L
11. TD-09 roles/permissions · L
12. TD-10 tenancy ADR + Business Accounts canonical model · XL (ADR first)
13. TD-14 localization scaffolding · M
14. TD-11 mini app registry extension + generic launch · L
15. TD-23 ability enforcement · S — done 2026-11-11

### Then (Phase 3+ — capability)

16. TD-08 real payment adapter + inbound webhooks · L
17. TD-13 currency registry · L
18. TD-12 identity contract · XL
19. TD-20 outbox · L
20. TD-33 seeded end-to-end commerce/Trade scenarios · M
21. TD-21 search · L
22. TD-34 merchant portal completion · L

---

## 8. Conclusion

The debt is **concentrated, not diffuse**. Nine S1/S2 items account for nearly all of the real
risk, and every one has an additive fix. Nothing found in this audit requires deleting a
working feature or replacing the framework.

The correct sequencing is: **guard the destructive migration, make the blind-index key safe,
prove schema reproducibility, restore the OpenAPI contract gate, and build the CI lane** — then
foundation (roles, tenancy, API surface, localization) — then capability (payments, currency,
outbox, search). Phase 1 is entirely stabilisation and can be shipped without touching a single
UI screen.
