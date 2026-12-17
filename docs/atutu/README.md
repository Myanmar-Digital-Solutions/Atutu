# ATUTU GLOBAL — Enterprise Transformation Documentation

**Phase:** 1 — Stabilise (complete; Phase 0 audit preserved below)
**Audit date:** 2026-11-06
**Repository:** `C:\xampp\htdocs\Atutu`
**Scope:** Existing Atutu platform (Laravel backend, member web app, admin console, merchant portal, APIs, database, realtime, integrations)

This directory is the entry point for the ATUTU Global enterprise transformation. It records
what the platform **actually is today**, not what the target specification proposes. Every claim
below is backed by source inspection, route listing, database inspection, or a test run performed
on the audit date.

---

## Phase 0 deliverables

| Document | Purpose |
| --- | --- |
| [ATUTU_SYSTEM_AUDIT.md](ATUTU_SYSTEM_AUDIT.md) | As-built architecture, runtime, identity, realtime, frontend, admin, operations, security posture, test baseline, top findings |
| [ATUTU_FEATURE_INVENTORY.md](ATUTU_FEATURE_INVENTORY.md) | Every module and Mini App with an explicit implementation status and evidence |
| [ATUTU_DATABASE_AUDIT.md](ATUTU_DATABASE_AUDIT.md) | Schema inventory, financial ledger integrity, identity data, migration and constraint risks |
| [ATUTU_API_INTEGRATION_MAP.md](ATUTU_API_INTEGRATION_MAP.md) | API surfaces, auth, envelope, versioning, route inventory, domain events, external integrations, OpenAPI gaps |
| [ATUTU_TECHNICAL_DEBT.md](ATUTU_TECHNICAL_DEBT.md) | Ranked, evidence-based debt register with impact and recommended treatment |
| [ATUTU_TARGET_ARCHITECTURE.md](ATUTU_TARGET_ARCHITECTURE.md) | Target enterprise modular-monolith architecture mapped to existing code |
| [ATUTU_TRANSFORMATION_PLAN.md](ATUTU_TRANSFORMATION_PLAN.md) | Gap analysis, phase plan, migration strategy, first implementation tasks, risk register |
| [PROGRESS.md](PROGRESS.md) | Phase status, baseline measurements, decisions and test log |

Documents that the master specification requires later (`ATUTU_API_STANDARDS.md`,
`ATUTU_MINIAPP_PLATFORM.md`, `ATUTU_FINANCIAL_ARCHITECTURE.md`, `ATUTU_GLOBALIZATION.md`,
`ATUTU_SECURITY.md`, `ATUTU_ADMIN_ARCHITECTURE.md`, `ATUTU_TESTING_STRATEGY.md`,
`ATUTU_DEPLOYMENT.md`, `ATUTU_PRODUCTION_READINESS.md`, ADRs) are **Phase 1+ deliverables** and
are intentionally not written yet. Writing them now would present proposed behaviour as current
behaviour, which the transformation rules forbid.

## Copy and terminology

[TERMINOLOGY.md](TERMINOLOGY.md) defines the single vocabulary for user-facing copy
(member app, admin, merchant/partner portals and docs) — Member, Creator, Contribution,
Rewards, Earnings, Business, Voice input, Live vs Realtime, Search and User base — with
the banned variants and the identifier exceptions.

---

## Status vocabulary used in this audit

| Code | Meaning |
| --- | --- |
| **WORKING** | Code, routes, database tables and tests exist and were exercised; no known blocking gap |
| **INCOMPLETE** | Core path exists but a required capability or edge case is missing |
| **ENHANCE** | Implemented and usable, but does not meet the target enterprise requirement |
| **PARTIAL** | Backend exists but a consumer (frontend/admin/mobile) or an integration leg is missing |
| **DESIGN-ONLY** | Documentation/schema exists, no runtime implementation |
| **PLANNED** | Listed in the target specification, no code or schema |
| **EXTERNAL** | Requires a third-party provider or licence before it can be production-ready |

A feature is never labelled **WORKING** merely because a route or a table exists.

---

## Environment snapshot at audit time

| Item | Observed value |
| --- | --- |
| Framework | Laravel 12.70.2 (`composer.json`, `php artisan --version`) |
| PHP | 8.4.27 on `PATH` (winget) and 8.5.12 at `C:\xampp\php\php.exe`; `composer.json` requires `^8.3` and `.github/workflows/ci.yml` pins 8.4. The older "local CLI is 8.2.12" note was stale — see TD-39 for the 8.4/8.5 spread that is left |
| Database | MariaDB via XAMPP — `atutu` has 370 tables and `atutu_business` 101 (471 in the baseline snapshot), and since 2026-11-23 both carry the **complete** migration set (`migrate:status` reports nothing pending). The "187 tables" figure some older pages still carry was the Phase 1 platform half |
| Test database | SQLite `:memory:` (`phpunit.xml`); MariaDB lane in `phpunit.mysql.xml` — it needs two empty scratch schemas, so run `bash scripts/ci/reset-mysql-test-databases.sh` before it and never a bare `artisan test -c phpunit.mysql.xml` |
| Gate runner | `bash scripts/ci/run-all.sh` (`--full`, `--mysql`, `--rebuild`, `--everything`) — the local equivalent of `.github/workflows/ci.yml`, which cannot run here because the repository has no remote. The fast set is four gates: destructive-migration guard, applied-migration immutability (`scripts/ci/check-migration-immutability.php` against `docs/atutu/schema-baseline/applied-migrations.json`, TD-41), OpenAPI contract, Pint |
| Queue / cache (local) | `sync` / `file`; `.env.example` targets Redis |
| Realtime | Laravel Reverb 1.12, proxied at `/app/` |
| API auth | Sanctum bearer tokens, 12-hour expiry |
| Member frontend | Vanilla JS PWA in `public/web/` (`app.js` 24,722 lines / ~1.1 MB) |
| Admin frontend | Laravel Blade, 244 views, 500 web routes |
| External mobile client | Flutter app outside this repository (calls `/api/v1`) |
| Full test suite (Phase 0 baseline) | **817 tests: 816 passed, 1 failed, 7,667 assertions, 683.56 s** |
| Full test suite (Phase 1) | **880 tests: 878 passed, 2 failed, 8,207 assertions, 426.37 s** — both failures pass in isolation and coincided with concurrent edits |
| Contract gate | `ApiDocsTest` PASSING — 0 undocumented routes |

---

## Audit evidence limits (read before relying on this audit)

1. **The Flutter mobile client is not in this repository.** Its screens, navigation and offline
   behaviour could not be audited. Only its API contract usage (`/api/v1`) is known.
2. **The local MariaDB holds a development dataset**, not production data: 28 users, 26 wallets,
   0 orders, 0 Trade RFQs. Presence of tables/rows proves schema compatibility, not production
   data-migration safety.
3. **No browser verification was performed in Phase 0.** Frontend findings come from source
   inspection of `public/web/app.js` and `index.html`. Phase 0 is read-only by design.
4. **No load, concurrency, penetration or disaster-recovery test was run.** The baseline is the
   functional test suite plus static inspection.
5. Existing documents (`README.md`, `STATE.md`, `docs/architecture/*`) were treated as claims to
   verify. Several are stale; see TD-36 in `ATUTU_TECHNICAL_DEBT.md`.

---

## Phase gate

Phase 0 is complete when this audit is reviewed and the transformation plan is approved.
**No Phase 1 code should be merged before that approval.**
