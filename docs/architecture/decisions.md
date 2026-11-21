# Architecture Decision Log

## ADR-001 — Extend the existing Laravel monolith, not a new service
**Date:** 2026-11-06
**Decision:** The marketplace stays inside the Atutu Laravel app under `app/Modules/Mingalarpar`.
**Why:** Existing auth, wallet, notifications, audit, admin middleware and deployment are reused;
a separate service would duplicate identity and payments.
**Consequence:** `routes/api.php` keeps growing; split by module when it hurts.

## ADR-002 — Keep both `/api` and `/api/v1` prefixes
**Date:** 2026-11-06
**Decision:** Preserve the double registration in `bootstrap/app.php`.
**Why:** Feature tests and legacy clients call `/api/...`; the Flutter client calls `/api/v1/...`.
**Consequence:** Every route is exposed twice; OpenAPI documents the `/api/v1` form.

## ADR-003 — Mingalarpar card remains the entitlement source for market offers
**Date:** 2026-11-06
**Decision:** Do not migrate members to generic `MembershipPlan` rows now. Resolve entitlements
from `MingalarparCard`/`MingalarparTier` through `MarketEligibilityService`.
**Why:** It is already transactional, tested and tied to purchase/renew/expiry flows.
**Consequence:** A future `EntitlementService` interface should abstract both systems.

## ADR-004 — Coupon redemption uses a hashed bearer token plus human code
**Date:** 2026-11-06
**Decision:** Random 48-char token stored as SHA-256; displayed code `MP-XXXX-XXXX`; both resolve
to the same redemption and are validated server-side with row locks.
**Why:** Prevents replay and DB leaks, supports QR and manual entry.
**Consequence:** Validation accepts either `code` (coupon code or ULID reference) or `token`.

## ADR-005 — Savings are derived from verified completion only
**Date:** 2026-11-06
**Decision:** `discount_amount` is computed by `MarketRedemptionService::discountFor()`; clients
may never submit a savings figure.
**Why:** Trust and auditability.
**Consequence:** Voiding a completed redemption removes its ledger row and decrements totals.

## ADR-006 — Additive migrations with SQLite-first tests
**Date:** 2026-11-06
**Decision:** Every schema change is a new additive migration; run tests on SQLite, then verify
MariaDB manually.
**Why:** Production data preservation; the existing suite is SQLite-based.
**Consequence:** MariaDB-only errors must be caught by schema inspection (64-char index names).

## ADR-007 — Member UI stays in the vanilla SPA
**Date:** 2026-11-06
**Decision:** Add marketplace screens as new mini-app views in `public/web/app.js`.
**Why:** Keeps the existing framework, build (none), service worker and design system.
**Consequence:** `app.js` grows; each view must reuse `svcCard`, `miniSection`, `miniState`,
`moduleHero` and the shared CSS tokens.
