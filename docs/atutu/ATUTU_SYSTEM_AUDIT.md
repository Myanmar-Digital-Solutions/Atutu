# ATUTU_SYSTEM_AUDIT

**Audit date:** 2026-11-06
**Repository:** `C:\xampp\htdocs\Atutu`
**Method:** source inspection, `php artisan route:list --json`, `php artisan migrate:status`,
MariaDB `information_schema` queries, full test run, documentation cross-check.
**Prepared for:** Phase 0 of the ATUTU Global enterprise transformation.

---

## 1. Executive summary

Atutu today is a **Laravel 12 modular monolith** with a large, working consumer super-app
surface: chat and calls, wallet with a double-entry ledger, shop and vendor marketplace,
business accounts, memberships/loyalty, Mingalarpar (legacy cards + marketplace), taxi,
delivery, bus guide, bills, donations, ads, jobs, HireMe, learning, savings, moments,
marketplace listings, Trade (spot board + a partial Trade v2 runtime), notifications,
webhooks, push, an admin console and a merchant portal.

The platform is **substantially functional**, not a prototype. Evidence:

- 36 modules, 116 controllers, 70 service classes.
- 176 database tables, 379 foreign keys, 102 migrations (all `Ran`).
- 1,838 HTTP routes: 660 `/api/v1`, 660 legacy `/api`, 500 admin, 9 merchant, 9 other.
- 817 automated tests, 7,667 assertions; 816 pass.
- Financial ledger is balanced: 93 entry groups, credits = debits, `SUM(wallets.balance) = 0`.

It is **not yet an enterprise modular monolith** in the target sense. The module folders are
organisational, not contractual. There is no module registry, no role/permission system, no
tenant model, no unified identity/profile model, no Mini App lifecycle or permission model,
no localization, no currency registry/exchange rates, no domain-event outbox, no production
payment provider, no CI/CD and no APM. Several integrations are deliberately local mocks.

The most urgent production blockers are security and payments:

1. **A fixed OTP code (`123456`) is the application default** and SMS delivery defaults to the
   `log` driver. Deployed as-is, any phone number can be logged into.
2. **Payments and bill payments are mock-only**; bank/mobile top-ups are manual admin approvals.
   The production guard blocks the mock payment driver, but the Bills mock is not guarded.
3. **Admin is a single all-powerful boolean** (`users.is_admin`), with no MFA and no roles.

---

## 2. Runtime and repository layout

### 2.1 Stack

| Layer | Observed |
| --- | --- |
| Language / framework | PHP; Laravel 12.70.2 |
| Local PHP | 8.2.12 (CLI, ZTS VC++ 2019) at audit time; `composer.json` requires `^8.3`. Re-measured 2026-11-23: `php` on `PATH` is 8.4.27 and `C:\xampp\php\php.exe` is 8.5.12, so nothing here runs 8.2 any more (TD-39) |
| Database | MariaDB (XAMPP), 176 tables |
| API auth | Laravel Sanctum personal access tokens, 12 h expiry |
| Web auth | Laravel session guard (admin, merchant) |
| Realtime | Laravel Reverb 1.12; channels in `routes/channels.php` |
| Queue | Driver abstraction; local `.env` uses `sync`; `.env.example` uses Redis |
| Cache | Local `file`; `.env.example` uses Redis |
| Storage | Local/private and public disks with signed URLs |
| Member web | Vanilla JS PWA, `public/web/` |
| Admin / merchant | Blade + `public/admin.css` |
| Mobile | External Flutter client (not in repo) |
| API docs | `docs/openapi.yaml` (500 documented paths) + `/docs` route |

### 2.2 Backend module inventory (36 folders)

`Ads, Analytics, Auth, Bills, BusinessAccounts, Calls, Chat, Contacts, Delivery, Devices,
Dictionary, Donations, HireMe, Integrations, Jobs, Learning, Marketplace, Memberships,
Mingalarpar, MiniApps, Moments, Notifications, Payments, PublicServices, Reports, Rewards,
Savings, Security, Settings, Shared, Shop, Taxi, Trade, Users, Wallet, Weather`

Largest modules by PHP file count: Shop 66, Trade 55, Mingalarpar 54, HireMe 45, Taxi 36,
Chat 29, Integrations 23, Wallet 20, MiniApps 20, BusinessAccounts 20.

There is a shared kernel in `app/Modules/Shared` (API controller base, envelope middleware,
idempotency middleware, request logging, phone normalisation) and `app/Modules/Security`
(audit logger, security headers, HTTPS enforcement, request IDs).

### 2.3 Route surfaces

| Surface | Routes | Notes |
| --- | ---: | --- |
| `/api/v1/...` | 660 | Enveloped; documented contract |
| `/api/...` (legacy alias) | 660 | Same controllers, **no envelope**; retained for the shipped client and old clients |
| `/admin/...` | 500 | Blade console, session auth, `EnsureUserIsAdmin` |
| `/merchant/...` | 9 | Mingalarpar merchant portal, session auth |
| Other web | 9 | root redirect, `/docs`, storage, health |

`bootstrap/app.php` registers `routes/api.php` twice: once through `withRouting(api: ...)`
(prefix `/api`) and once through an explicit `Route::prefix('api/v1')` group. The sets are
identical except `/api/v1` itself. This is intentional backward compatibility, but it means
every API change has **two public contracts**.

### 2.4 Registered scheduled work (30 commands)

Every minute: `health:heartbeat`, `calls:expire-stale`, `hire:expire`, `wallet:expire`,
`taxi:sweep`, `mingalarpar:market:maintain`, `business-broadcasts:dispatch`.
Every 5–15 minutes: ads settlement, donations recurring, savings processing, abandoned-order
release, webhook retries, HireMe reminders. Hourly/daily: memberships, business accounts,
Marketplace expiry, HireMe approvals/reconciliation, device location pruning, Sanctum and
queue pruning, model pruning.

### 2.5 Tests

- 105 feature test files plus `tests/Unit`, `tests/Support`.
- Baseline: **816 passed / 1 failed / 817 total**, 7,667 assertions, 683.56 s.
- The only failure was documentation coverage: `ApiDocsTest` reported 52 `/api/v1` routes
  missing from `docs/openapi.yaml` (48 Trade routes, 4 vendor product image/variant routes).
- **Phase 1 update:** the contract gap was reported closed (`ApiDocsTest` green), a MariaDB lane
  exists (`phpunit.mysql.xml`), and `.github/workflows/ci.yml` runs both lanes.
- **2026-11-23 re-check:** that update was ahead of the tree. There was no `ci.yml`, the OpenAPI
  gate was red again on an undocumented route, the lane could not run against both connections
  without rebuilding the live suite schema, and the reproducibility gate could never pass. All
  four are fixed now — with the caveat that the workflow file still cannot execute here (no git
  remote), so `scripts/ci/run-all.sh` is the gate that has actually been observed green. See
  `PROGRESS.md` → "Gate lane record".
- Tests use SQLite `:memory:` and apply all migrations. **SQLite-only testing cannot catch
  MariaDB-specific issues** (index-name limits, generated columns, CHECK constraints, lock
  behaviour), and it cannot detect schema drift in the real database.

---

## 3. Identity, authentication and authorization

### 3.1 What exists

- Phone + OTP registration/login (`AuthController`, `OtpService`, `phone_otps`).
- Sanctum bearer tokens with IP/user-agent metadata, 12-hour expiry, throttled request/verify.
- Session-based admin login (`/admin/login`) and a separate Mingalarpar merchant login
  (`/merchant/login`), both rate-limited.
- PII at rest is genuinely encrypted: `name`, `phone`, `email`, `username`, `about`, `gender`,
  `location`, `website`, `date_of_birth` use custom encrypted casts, with deterministic blind
  indexes (`phone_index`, `username_index`, `email_index`, `name_index`).
- Device/session management, block lists, privacy preferences, account deactivation and
  anonymising deletion.

### 3.2 What does not exist

| Capability | Reality |
| --- | --- |
| Role-based access control | Absent. Authorization is `users.is_admin` (boolean) plus two policies (`CallPolicy`, `ConversationPolicy`) and ad-hoc ownership checks |
| Permissions | No `roles`, `permissions`, `model_has_roles` tables or gates |
| MFA / 2FA | Absent |
| Multi-profile identity | Absent. One `users` row = one identity; business/merchant/organization identities live in separate silos (`businesses`, `vendors`, `trade_organizations`, `mingalarpar_market_merchants`) |
| Tenant model | Absent. No `tenant_id` anywhere |
| Unified KYC/KYB | Absent. Verification is feature-specific (`users.verified_at`, `vendors` verification, `trade_verifications`) |
| Token abilities | Tokens are created with `['mobile']`, but no `abilities:` middleware enforces abilities |
| Account data export | Absent. Deletion exists; export does not |
| Email channel | No Mailables, no transactional email |

### 3.3 Identity coupling

205 PHP files across **all 36 modules** import `App\Modules\Users\Models\User` directly.
That is expected for an identity dependency, but it is a hard class dependency without an
identity contract, which blocks future service extraction and multi-profile support.

---

## 4. Communication and realtime

- Direct/group conversations, reactions, read/delivery receipts, typing indicators, edits,
  deletes, pins, per-conversation settings, offline catch-up (`SyncController`), contacts sync,
  blocking, push preferences.
- Calls: 1:1 and group call state machines, WebRTC signalling over Reverb, call expiry command.
- Reverb channels: conversation, user, taxi ride, taxi driver, HireMe request, HireMe profession.
- 20+ broadcast event classes (`MessageSent`, `MessagesRead`, `CallSignal`, `CallStarted`,
  `TypingUpdated`, `HireOfferUpdated`, …).
- **No end-to-end encryption.** Transport security only; the documentation correctly does not
  claim E2EE.
- **No TURN server configured** (`turn_url = null` in `config/atutu.php`); calls will fail
  between peers behind symmetric NAT. STUN is Google's public server.
- No channels/broadcast communities, no message search, no media-processing pipeline.

---

## 5. Financial core

- `wallets` + `wallet_transactions` implement double entry: two legs per movement, linked by
  `entry_group` and `counterparty_wallet_id`; system wallets (`gateway`, `escrow`,
  `platform_revenue`, `shop_clearing`, `adjustments`, `donations`, `savings_pool`,
  `hire_clearing`, `taxi_clearing`, `bill_clearing`) hold the contra legs.
- Wallet integration exists in 12 modules: Ads, Bills, BusinessAccounts, Donations, HireMe, Jobs,
  Learning, Memberships, Mingalarpar, Savings, Shop, Taxi.
- Integrity verified on the local database: 186 rows, 93 credit + 93 debit, every entry group
  nets to zero, `SUM(wallets.balance) = 0`, no ungrouped rows.
- Money is stored as `BIGINT` amounts with a currency column on many tables (45 currency
  columns). The ledger itself assumes one currency per wallet and integer amounts.
- Idempotency is implemented (`idempotency_keys`, `idempotent` middleware on 77 route
  declarations). Row locking is used in redemption, wallet and settlement paths.
- **No currency registry, no exchange rates, no per-currency decimal precision.** The target
  requirement that currencies may have different minor-unit exponents is not met.
- **No PSP integration.** `PaymentGatewayManager` only resolves `mock`; production boots fail
  if the mock driver is active unless explicitly overridden. Bank/mobile-wallet top-ups are
  manual receipt uploads with admin approval.
- No reconciliation report, chargeback model, settlement reporting or provider webhook
  verification, because there is no provider.

---

## 6. Commerce, marketplace and Trade

- **Shop:** catalog, categories, variants, inventory, cart, checkout, orders, order events,
  coupons, automatic discounts, reviews, wishlist, follows, vendor onboarding/verification,
  seller plans/add-ons are business accounts, vendor orders, shipments, returns/exchanges,
  digital products, payouts/earnings.
- **Business accounts:** plans, add-ons, subscriptions, auto-renew, proration, reminders,
  broadcasts with segments/scheduling, analytics.
- **Memberships/loyalty:** generic plans/subscriptions + loyalty points ledger, lifecycle jobs.
- **Mingalarpar:** legacy card/tier/partner/redemption programme plus a 14-table marketplace
  layer (merchants, branches, hours, offers, coupons, redemption sessions/events, favorites,
  savings, offer views, bill-proof review), member UI, merchant portal and admin console.
- **Marketplace (classifieds):** listings, images, offers, favorites, expiry.
- **Trade:** v1 spot board (listings, inquiries) **and** a v2 runtime covering organizations,
  members/invites, supplier profiles, verification submissions, trade products/tiers,
  RFQs, quotes, negotiations and negotiation offers, favorites, audit events, dashboard.
  Trade v2 **does not** include purchase orders, contracts, escrow integration, shipment
  tracking, disputes, tenders, GRN/treasury or settlement — those remain design/roadmap.
- **Two membership concepts coexist** (`membership_subscriptions` and `mingalarpar_cards/tiers`).
  Entitlement logic is split across `MembershipService`, `MingalarparService`,
  `MarketEligibilityService`; convergence is required.

---

## 7. Mobility, delivery and daily services

- **Taxi:** vehicle types, pricing engine (base/per-km/time), quotes, dispatch offers, driver
  assignment, trip meter, track points, fixed routes, saved places, ride history, sweep job.
- **Delivery:** bookings, quotes, courier partners (real businesses backed by Shop vendors),
  delivery events, public tracking, partner console, admin review.
- **Bus Guide:** live route/fare/hours/stops data, search, variants, admin CSV import/export.
- **Bills:** 11 seeded providers, catalog/quote/pay, saved accounts, wallet settlement. Biller
  gateway is a deterministic **mock** (`ATUTU_BILLER_DRIVER=mock`).
- **Weather:** live Open-Meteo API with a labelled sample fallback; no paid provider/key.
- **Dictionary:** 120 seeded entries, search both languages, favourites, quiz.
- **Public services:** directory, offices, required documents/steps.
- **Donations:** campaigns, receipts, recurring plans, milestones, refunds, leaderboard,
  campaign updates, admin console.
- **Jobs, HireMe, Learning, Savings, Moments, Ads** are substantial working modules (see
  `ATUTU_FEATURE_INVENTORY.md`).

---

## 8. Mini App platform (current state)

`mini_apps` has exactly eight columns: `id, slug, name, description, icon, color, position,
is_active`. The seeder registers 27 entries. The member client renders a **hard-coded switch**
of ~207 view cases in `app.js`; the registry is only a tile list. Consequences:

- No lifecycle beyond `is_active` (no draft/review/published/suspended/deprecated/archived).
- No version, launch route, module reference, category, owner/developer, permissions,
  subscription requirement, country/language availability, feature flags or analytics config.
- Activating a new Mini App requires a frontend release; the registry cannot launch one.
- Wallet, Business Accounts and some domains are not registry entries at all (Wallet is a
  separate sidebar entry).
- Only `GET /api/v1/mini-apps` exists; there is no discovery, search, featured/popular,
  recently used, favourites or recommendation endpoint.

---

## 9. Member frontend

`public/web/` is a build-less PWA:

| Asset | Size |
| --- | --- |
| `app.js` | 24,722 lines, ~1.1 MB, 207 `case` view branches, 309 `api()` call sites (111 distinct literal paths plus templated paths) |
| `styles.css` | 5,194 lines, ~174 KB |
| `index.html` | 407 lines (shell: auth, sidebar, chat, mini-app pane, profile, notifications, call overlay) |
| Service worker | 90 lines, shell cache `atutu-shell-v22` |

- API base is `${BASE_PATH}/api` — the **legacy alias**, not `/api/v1`.
- Navigation is in-memory (`mini.stack`); there is **no `history.pushState`/`popstate` routing**
  and no URL deep links. Notification targets only work inside the running SPA.
- No framework, bundler, module system, TypeScript, or component library.
- No localization: no `lang/` directory, no `__()` usage in Blade, English strings are inline and
  a few newer Mini Apps contain hard-coded Burmese copy.
- Shared contexts (auth/profile/wallet/notifications) exist as global JS state but are not
  exposed as reusable contracts for Mini Apps.
- No browser/E2E tests; verification has historically been manual in the in-app browser.

---

## 10. Admin console and merchant portal

- 500 admin routes, 244 Blade views, 34 page groups (shop, hireme, memberships, mini-apps,
  taxi, mingalarpar, donations, jobs, wallets, ads, business, savings, users, learning, moments,
  loyalty, marketplace, notifications, payments, approvals, calls, devices, OTPs, trades,
  webhooks, locations, reports, conversations, audit, delivery, settings, dashboard, analytics).
- Module settings pages driven by `config/settings.php` and a `settings` table; 62 saved rows
  across 4 groups on the local database.
- Every admin uses the same `EnsureUserIsAdmin` gate; no granular roles, no per-module scoping.
- Merchant portal is Mingalarpar-only (`/merchant`), separate session login.
- No module registry, health dashboard for modules, or queue/integration operations beyond the
  generic health endpoint and webhook deliveries page.

---

## 11. Operations, observability, delivery

**Present**

- `GET /api/v1/health` checks database, cache, queue, storage, broadcast, SMS, push, payments
  and (optionally) scheduler heartbeat, returning 200/503 with details.
- `health:heartbeat` every minute; failed-job count exposed.
- Request correlation IDs (`AssignRequestId`), API request logging, structured audit log
  (`audit_logs`, 546 rows locally) covering 77 files.
- Security headers middleware, optional forced HTTPS, trusted proxies, CORS allow-list.
- Manual SQL backups in `storage/backups/`.

**Absent**

- No CI/CD pipeline (no `.github/`, no Dockerfile, no deployment automation).
- No error tracking/APM (no Sentry/Pulse/Telescope in production).
- No metrics/tracing/alerting; no log aggregation.
- No defined RPO/RTO, disaster-recovery runbook or automated backups.
- No audit-log retention policy.
- No malware scanning; upload validation is per-endpoint.
- No browser, load, concurrency, penetration or accessibility tests.

---

## 12. Security posture (summary)

| Area | State |
| --- | --- |
| PII encryption at rest | Strong (custom encrypted casts + blind indexes); key rotation procedure undocumented |
| Transport | HTTPS middleware available; TLS terminated by Apache/proxy |
| Auth | OTP with rate limits; **fixed OTP default `123456`**, SMS driver `log` |
| MFA | Missing |
| RBAC | Missing (single admin boolean) |
| Admin protection | Login throttled; banned users rejected; no IP allow-list/MFA |
| API tokens | 12 h expiry, hashed at rest by Sanctum; abilities not enforced |
| Idempotency | Payment/order/trade routes covered |
| Uploads | Size/MIME checks on key paths; private disks for identity documents; no AV scan |
| Webhooks | HMAC signature and delivery audit exist; endpoints configured by env |
| Financial controls | Double-entry, locks, audit, mock production guard; no fraud/AML/limits engine |
| Compliance | No KYC/AML provider, sanctions screening, data-residency or consent registry |

---

## 13. What must be preserved (non-negotiable)

1. All `users`, tokens, sessions, conversations, messages, wallets, ledger rows, orders,
   subscriptions, cards, coupons, Trade records and audit logs.
2. The `/api` and `/api/v1` contracts and the Sanctum auth flow used by the Flutter client.
3. The existing Blade admin console and merchant portal (enhance, do not replace).
4. The existing PWA shell, navigation, visual identity and working Mini App screens.
5. Reverb channel names and event payloads used by the mobile client.
6. The double-entry ledger invariants and existing system account codes.
7. The current module folder layout as the starting point for boundary hardening.

---

## 14. Top findings (ranked)

| # | Severity | Finding | Evidence |
| --- | --- | --- | --- |
| 1 | Critical | Fixed OTP code `123456` is enabled by default and SMS uses the `log` driver | `config/atutu.php` `otp.fixed_code`; `config/services.php` `sms.driver` |
| 2 | Critical | No production payment/biller provider; manual top-ups and mock biller | `PaymentGatewayManager`, `MockBillerGateway`, `config/atutu.php` |
| 3 | High | No RBAC or MFA; every admin is omnipotent | `EnsureUserIsAdmin`, `users.is_admin`, no roles tables |
| 4 | High | No unified identity/profile/tenant model; four organization silos | `businesses`, `vendors`, `trade_organizations`, `mingalarpar_market_merchants` |
| 5 | High | Mini App platform is a tile table + hard-coded frontend switch | `mini_apps` schema, `app.js` switch, `MiniAppController` |
| 6 | High | API has two public surfaces with different envelopes; 52 routes undocumented | `bootstrap/app.php`, `ApiDocsTest` failure |
| 7 | High | Frontend is a 24.7k-line single file with no routing, deep links or i18n | `public/web/app.js` |
| 8 | High | Single-currency ledger (`BIGINT`, ATT) with no FX/precision registry | `wallet_transactions`, 45 currency columns |
| 9 | High | No domain-event outbox; webhooks/push dispatched synchronously from notifications | `IntegrationEventBridge`, `WebhookDispatcher`, queue `sync` |
| 10 | Medium | Tests are SQLite-only; docs test fails; no browser/load/concurrency tests | `phpunit.xml`, baseline run |
| 11 | Medium | No CI/CD, APM, alerting or automated backup/DR | repository inspection |
| 12 | Medium | No localization and no search/geo infrastructure (PHP haversine, DB LIKE) | no `lang/`, no Scout/Meilisearch, catalog services |
| 13 | Medium | Two membership systems and split entitlement logic | `MembershipService`, `MingalarparService`, `MarketEligibilityService` |
| 14 | Medium | Calls lack TURN and E2EE; group calls depend on client | `config/atutu.php` `calls.turn_url = null` |
| 15 | Low | Documentation drift (`STATE.md` calls Trade v2 design-only, but runtime exists; migration state changed during audit) | `STATE.md`, `migrate:status` |

Detailed treatment for each finding is in `ATUTU_TECHNICAL_DEBT.md`.

---

## 15. Audit conclusion

The platform is a strong **feature-rich monolith** with unusually good financial bookkeeping,
PII encryption and test coverage for a codebase of this age. It is **not** production-ready for
a global enterprise launch: security defaults, payment integration, identity/RBAC, Mini App
platform, API governance and operations all require Phase 1–7 work.

The correct strategy is additive transformation: harden and contract the existing modules,
introduce platform registries and identity primitives, and only then expand into new domains.
Rebuilding the frontend or the backend would violate the transformation rules and destroy
working functionality.
