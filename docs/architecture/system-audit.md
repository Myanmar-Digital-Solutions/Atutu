# Mingalarpar Enterprise 2.0 — System Audit

Date: 2026-11-06
Scope: existing `C:\xampp\htdocs\Atutu` codebase (Atutu super-app) and its Mingalarpar modules.
Method: source inspection, route inventory, migration history, test suite, live MariaDB schema.

## 1. Executive summary

Atutu is a **Laravel 12 modular monolith** (PHP 8.2.12) serving a large mobile super-app plus
web consoles. Mingalarpar is one module family inside it:

1. **Legacy card programme** (`MingalarparCard`, `MingalarparTier`, `MingalarparOffer`,
   `MingalarparPartner`, `MingalarparRedemption`) — paid membership cards with signed,
   short-lived QR tokens and partner-side redemption.
2. **Marketplace layer** (`mingalarpar_market_*`, 14 tables) — merchants, branches, hours,
   categories, offers, coupons, redemption sessions/events, favorites and savings — added
   2026-11-05, fully migrated and seeded on local MariaDB.

The marketplace **backend** already implements most of the Enterprise 2.0 functional core:
catalog, search, eligibility, coupon issuance, merchant validation, savings ledger, admin and
merchant consoles. The largest remaining product gap is the **member-facing marketplace
experience** in the shipped client, plus several analytics/staff/campaign gaps listed in §6.

## 2. Stack and runtime

| Area | Finding |
| --- | --- |
| Framework | Laravel 12.70.2 (`composer.json`), PHP 8.2.12 |
| Database | MariaDB on XAMPP; tests use SQLite `:memory:` |
| Auth (API) | Laravel Sanctum bearer tokens |
| Auth (web consoles) | Session guard, separate admin and merchant logins |
| Frontend (web) | Vanilla JS SPA `public/web/` (~16k lines), Blade admin console, Blade merchant portal |
| Frontend (mobile) | External Flutter client (not in this repo) calling `/api/v1` |
| Realtime | Laravel Reverb/Pusher protocol, proxied at `/app/` |
| Queue / scheduler | Laravel queue + scheduler; module commands registered in `bootstrap/app.php` |
| API prefix | Registered twice: `/api/...` (legacy/test contract) and `/api/v1/...` (`bootstrap/app.php:60`) |
| Route count | 1,344 routes across 32 modules |

## 3. Module inventory (32)

Ads, Analytics, Auth, BusinessAccounts, Calls, Chat, Contacts, Devices, Donations, HireMe,
Integrations, Jobs, Learning, Marketplace, Memberships, Mingalarpar, MiniApps, Moments,
Notifications, Payments, Reports, Rewards, Savings, Security, Settings, Shared, Shop, Taxi,
Trade, Users, Wallet.

Shared infrastructure: `ApiEnvelope` (uniform JSON envelope), `HandleIdempotencyKey`
(`idempotent` middleware), `LogApiRequests`, `AssignRequestId`, `SecurityHeaders`, `ForceHttps`,
`AuditLogger`, `NotificationService`, `NotificationTarget`.

## 4. Mingalarpar — what exists

### 4.1 Data model (all migrated)

`mingalarpar_market_categories` (parent/child, icon, image, position, featured, active),
`..._merchants` (public ULID, owner, status, verification, soft deletes),
`..._merchant_users` (staff roles), `..._locations` (coords, township, city, primary, soft deletes),
`..._hours`, `..._offers` (discount types, caps, min spend, limits, tier gate, window, review,
featured, counters), `..._offer_locations`, `..._offer_media`, `..._redemptions` (ULID reference,
sequence, status, bill/discount/final amounts, hashed token, expiry), `..._coupons` (code, status),
`..._redemption_events` (timeline), `..._favorites`, `..._savings`, `..._savings_transactions`.

### 4.2 API surface

Public: `/api/v1/mingalarpar/market/{home,categories,categories/{slug},offers,offers/{slug},
merchants,merchants/{slug},search,search/suggestions}`. Optional bearer token personalises
`is_favorite` and nearby results.

Member (auth): `offers/{id}/eligibility`, `offers/{id}/redeem`, `redemptions`,
`redemptions/{reference}`, `.../cancel`, `favorites`, `savings`, plus legacy card endpoints.

Merchant (auth): profile, locations + hours, offers CRUD + submit, redemptions list,
`redemptions/validate`, `.../{reference}/complete`, `.../void`, `stats`.

Admin (admin): stats, categories CRUD, merchants list/detail/approve/reject/suspend/reactivate,
offers list/detail/review/feature, redemptions list.

### 4.3 Redemption engine

`MarketRedemptionService` performs `SELECT ... FOR UPDATE` on the offer and redemption rows,
evaluates eligibility server-side, issues a ULID reference, a unique `MP-XXXX-XXXX` code and a
48-char random token stored only as SHA-256. Validate and complete are separate operations,
status transitions are explicit (`active → validated → completed|expired|cancelled|voided`),
savings are computed from offer rules (percent/fixed/BOGO/free item/package/custom, capped by
`max_discount`, floored by `min_spend`) and written to a ledger. Duplicate completion returns
422. `mingalarpar:market:maintain` runs every minute to publish/expire offers and expire coupons.

### 4.4 Consoles

- Admin: `/admin/mingalarpar` with Overview, Cards, Categories, Merchants, Offers, Redemptions,
  detail pages, filtering and CSV export.
- Merchant: `/merchant` session portal (login, dashboard KPIs, offers, new offer form with
  image upload, submit for review, redemptions).
- Tests: `MingalarparMarketTest` (15), `MingalarparTest`, `AdminMingalarparPanelTest`,
  `MerchantPortalTest`, `MerchantOfferPortalTest`; full suite ~688 tests / 6.4k assertions.

## 5. Frontend audit

The shipped member web client (`public/web/app.js`) contains a legacy Mingalarpar mini-app
(card purchase, QR display, partner list, redemptions). It **does not call any
`/mingalarpar/market/*` endpoint**. There is no discover feed, offer detail, coupon wallet,
favorites or savings screen for the marketplace in either shipped client. The Flutter client is
outside this repository, so its state cannot be verified here.

## 6. Gap analysis vs Enterprise 2.0 requirements

| Requirement | Status | Notes |
| --- | --- | --- |
| Existing functionality preserved | ✅ | Additive market tables and routes |
| Laravel backend operational | ✅ | Laravel 12, tested |
| Real DB categories/offers/search | ✅ | Server-side filters, pagination |
| Merchant profiles + branches + hours | ✅ | Hours written via location payload |
| Membership-gated offers | ✅ | Card + tier rank evaluation |
| Secure coupon generation/validation | ✅ | Hashed token, single-use, row locks |
| Duplicate redemption prevention | ✅ | Status checks + unique sequence |
| Admin dashboard + approvals | ✅ | `/admin/mingalarpar` |
| Merchant tenant isolation | ✅ | `merchantFor()` ownership checks |
| Member marketplace UI | ❌ | Missing in shipped clients |
| Home: recommended / recently viewed / personalized | ❌ | Home has featured/new/trending/expiring/nearby only |
| Wallet aggregation (coupon states) | ❌ | Only redemption list with status filter |
| Savings by month / category / merchant drilldown | ⚠️ | Lifetime, month total and top-5 merchants only |
| Merchant staff management | ⚠️ | `merchant_users` table + ownership check, no API/UI |
| Merchant KYB documents | ❌ | `merchant_documents` not implemented |
| Campaigns / merchandising | ❌ | No campaigns module |
| Payment provider adapters | ⚠️ | Wallet-funded only; no gateway adapter |
| Notifications automation | ⚠️ | Coupon issued/used/expired; no offer-expiry or membership-expiry alerts |
| Localization (my/en) | ❌ | Inline English strings |
| Redis caching / scalable nearby | ❌ | In-PHP haversine over all offers |
| Concurrency test coverage | ⚠️ | Row locks present, no parallel-request test |
| OpenAPI for market | ✅ | `docs/openapi.yaml` |
| Frontend↔backend contract tests | ❌ | No browser/E2E tests |

## 7. Risks

1. **Two membership concepts** (generic `MembershipPlan`/`MembershipSubscription` and
   Mingalarpar `MingalarparTier`/`MingalarparCard`) can drift; entitlements must stay behind one
   service.
2. **SQLite-only tests** can hide MariaDB-specific issues (index name limits, generated columns);
   real schema must be verified separately.
3. **Nearby search** loads all available offers into PHP; fine for seed data, not for scale.
4. **Frontend divergence**: a marketplace API without a shipped UI produces no member value.
5. **No gateway integration** means paid tiers cannot be sold outside wallet balance.

## 8. Recommended next actions

1. Phase 8 completion: recently viewed, wallet aggregation, savings analytics (this iteration).
2. Phase 12: marketplace member UI in `public/web` (discover, detail, redeem, wallet).
3. Phase 6/9: merchant staff API + UI, KYB documents.
4. Phase 10/11: campaigns, offer/membership expiry notifications, payment adapters.
5. Add concurrency and contract tests; verify MariaDB schema after each migration.
