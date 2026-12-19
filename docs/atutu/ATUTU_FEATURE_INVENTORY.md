# ATUTU_FEATURE_INVENTORY

**Audit date:** 2026-11-06
**Rule:** a feature is only **WORKING** when code, routes, persistence and tests exist and the
primary path was verified. Routes/tables alone are not enough.
**Status codes:** WORKING · INCOMPLETE · ENHANCE · PARTIAL · DESIGN-ONLY · PLANNED · EXTERNAL

> **Update 2026-12-19.** `app/Modules` now holds **84 directories** (70 manifests — 58 launcher
> tiles and 12 nested entry points, 5,004 routes). The 36-module table below is kept as the 2026-11-06 baseline and has not
> been re-audited row by row. For the current per-module inventory (routes, tile, test depth)
> see the appendix of `docs/vision/UNIVERSE_ENHANCEMENT_BACKLOG.md`, which also lists the
> open gaps against the Universe Digital Eco-System vision.

---

## 1. Module inventory (36 modules)

**Updated 2026-11-19.** `app/Modules` now holds 65 directories; the table below is
still the 2026-11-06 audit, and only the three rows added here (Live, Shorts,
Awards) were re-verified against code, routes, persistence and tests on that later
date. Modules that landed after the audit for other owners' work (Suite, Crm, Desk,
HelpCenter, Accounting, Organization, Workflow, GoldPos and others) are theirs to
log — they are not silently promoted to WORKING here.

| Module | Domain group | Status | What exists (verified) | Gap vs target |
| --- | --- | --- | --- | --- |
| **Auth** | Platform / Identity | ENHANCE | Phone OTP request/verify, Sanctum tokens, throttles, audit, device registration | Fixed OTP default, no MFA, no password/email login for members, SMS driver `log` |
| **Users** | Platform / Identity | ENHANCE | Self profile, privacy, blocks, sessions, device tokens, avatar, PII encryption + blind indexes, deactivate/delete | Single profile; no profiles/organizations/staff delegation; no account export |
| **Contacts** | Communication | WORKING | Address-book sync, matching, delete per contact/all | No contact discovery beyond phone match |
| **Chat** | Communication | WORKING | Direct/group conversations, reactions, receipts, typing, edits/deletes/pins, offline sync, special messages | No channels/communities, message search, E2EE, media pipeline |
| **Calls** | Communication | PARTIAL | 1:1 + group call state machine, WebRTC signalling via Reverb, expiry | No TURN (fails behind symmetric NAT), no recording, no E2EE, client-dependent group calls |
| **Devices** | Platform / Analytics | WORKING | Install ledger, events, locations, push tokens, admin consoles | No device trust/attestation |
| **Notifications** | Shared infrastructure | WORKING | In-app feed, read state, deep-link `target`, push + webhook bridge, admin console | No email channel, no scheduled reminders across all domains, no preferences centre |
| **Integrations** | Shared infrastructure | ENHANCE | Health endpoint, SMS (log/Twilio), push (log/FCM), signed webhooks + retries, event bridge | No outbox, no provider contracts, no circuit breakers/metrics |
| **Security** | Platform | ENHANCE | Audit log, request IDs, security headers, force HTTPS, login throttles, PII encryption | No RBAC, MFA, secret manager, retention, malware scan |
| **Settings** | Platform | WORKING | DB-backed settings groups + admin editors + runtime config override | Global only; no per-tenant/per-country/per-app flags |
| **MiniApps** | Platform / Discovery | ENHANCE | 27 registry tiles, areas, businesses directory, promotions, bus routes, nearby | Registry has 8 fields; no lifecycle/version/permissions/countries/analytics/deep links; frontend switch hard-coded |
| **Analytics** | Business / Platform | INCOMPLETE | Admin overview aggregations (DAU, messages, calls, orders, revenue, installs) | No event pipeline, product analytics or per-Mini-App analytics |
| **Reports** | Trust & Safety | WORKING | Polymorphic reports, moderation queue, admin resolution | No automated moderation/classifier |
| **Wallet** | Finance | WORKING | Double-entry ledger, transfers, QR pay, red packets, withdrawals, fees, min-balance reserve, statements | Single currency, no FX, no PSP, system-account reconciliation reports missing |
| **Payments** | Finance | EXTERNAL | Payment methods, payments, mock gateway contract, manual top-up review | Only `mock` driver; needs PSP adapter(s) and provider webhook verification |
| **Bills** | Finance / Daily | EXTERNAL | 11 providers, catalog, quotes, pay, saved accounts, history, wallet settlement | `MockBillerGateway` only; needs biller aggregator contract |
| **Shop** | Commerce | ENHANCE | Catalog, variants, images, inventory, cart, checkout, orders, coupons, discounts, reviews, returns, shipments, vendor onboarding/verification, digital goods, earnings, admin CSV | No multi-warehouse, advanced carrier integration, marketplace settlement reports, recommendations |
| **BusinessAccounts** | Business | WORKING | Plans, add-ons, subscriptions, auto-renew, proration, reminders, broadcasts (segments/schedule), analytics | No CRM, ERP/accounting integrations, business API/developer portal |
| **Memberships** | Commerce / Loyalty | WORKING | Plans, subscriptions, trial, auto-renew, grace, proration, reminders, comped grants, refunds, loyalty points | Duplicate entitlement source with Mingalarpar; no unified entitlement service |
| **Rewards** | Commerce / Loyalty | WORKING | Points/tiers via `loyalty_accounts` + `loyalty_transactions`; rewards endpoints | No redemption catalogue beyond checkout integration |
| **Mingalarpar** | Marketplace | WORKING | Legacy card/tier/partner/redemption + 14-table market layer, member UI, merchant portal, admin console, bill-proof approval, savings ledger | Staff management, KYB docs, campaigns, payout reporting still missing |
| **Marketplace** | Marketplace | WORKING | Classified listings, images, offers, favourites, expiry, admin console | No delivery/payment escrow integration, no moderated categories/recommendations |
| **Trade** | Trade | PARTIAL | v1 spot board + v2 organizations, members, supplier profiles, verification submissions, products/tiers, RFQs, quotes, negotiations, favorites, audit, dashboard, admin | No POs, contracts, escrow, shipments, disputes, tenders, GRN/treasury, settlement; 48 routes undocumented |
| **Taxi** | Mobility | WORKING | Vehicle types, pricing engine, quotes, dispatch, driver flows, meter, track points, fixed routes, saved places, admin | No fleet management, multi-stop, intercity/ticketing |
| **Delivery** | Mobility / Logistics | ENHANCE | Bookings, quotes, courier partners (real businesses), events, public tracking, partner console, admin review | No dispatch algorithm, multi-stop, merchant delivery integration, logistics partner APIs |
| **Weather** | Daily services | WORKING | Live Open-Meteo forecast, Myanmar cities, alerts, labelled sample fallback, cache | No paid provider/SMS alerts; no severe-weather push pipeline |
| **Dictionary** | Knowledge | WORKING | 120 seeded entries, EN/MY search, favourites, quiz | No audio, offline pack, user contributions |
| **MarketPrices** | Daily services | WORKING | 41 commodities in 8 categories, admin quotes + approved crowd reports, history/region stats, nearby shops, member alerts, admin console, CSV | Sample quote history only in local/testing; no SMS/push batch digest; gold unit is tical only |
| **PublicServices** | Daily services | WORKING | Services, offices, documents, steps, admin data | Static catalogue; no appointment/application workflow |
| **Donations** | Social / Finance | WORKING | Campaigns, receipts, recurring plans, milestones, updates, leaderboard, refunds, admin | No PDF/email receipts, no KYC for campaign organizers |
| **Ads** | Business | WORKING | Campaigns, creatives, serve/impression/click, daily metrics, review/pause/resume, admin analytics | Payment is wallet/mock; no real ad network/auction |
| **Jobs** | Knowledge / Business | WORKING | Postings, applications, employer/fee, admin | No ATS, interviews, resume parsing |
| **HireMe** | Business / Services | WORKING | Verified professionals, offers, sessions, per-session invoices, dual confirmation, settlement, disputes, reviews, scheduled jobs | Some admin JSON endpoints still web-only; no e-signature |
| **Learning** | Knowledge | ENHANCE | Courses, sections, lessons, enrollment, progress, reviews, instructor profiles/curriculum | No certificates, exams, live classes, subscriptions for courses |
| **Savings** | Finance | WORKING | Plans (flexible/locked), accounts, deposits/withdrawals, interest accrual, maturity processing | Single currency; no product marketplace/goals sharing |
| **Moments** | Social | WORKING | Posts, media, audience/friends, reminders, reactions, comments, views, admin | Short video and live now exist as their own modules (Shorts, Live); no stories, no cross-post from Moments into Shorts |
| **Live** | Social / Entertainment | WORKING | Fixture model for ten sports (incl. lethwei), derived match state, public running order + per-viewer door, https-only broadcaster embeds (YouTube/Facebook/HLS), free vs members gating, deduped view ledger with salted IP hash, admin console (`/admin/live`), feed importer with host allow-list, Reverb cues, `LiveSportsHubTest` | No auto-scores from a data provider; no multi-camera selection; replay is a link, not a stored file |
| **Shorts** | Social / Content | WORKING | Six feed rails, multipart upload to private storage, flat comments, likes, follows, share into chat, creator pages, admin moderation (`/admin/shorts`: list, creators, media, hide/restore), audience re-check on every media byte (206/Range), view dedupe window, `ShortsFeedTest` | No stitching/effects/editor, no duet; the `tags` column is reserved — publish/update accept one `topic` only; no queue beyond `hidden_at` |
| **Awards** | Social / Engagement | WORKING | Editions → categories → nominees, nomination/vote/result rounds, free allowance as a unique index, ATT-priced boosts via wallet, jury scores, sealed results with reveal modes, hall of fame, supporters board, `/admin/awards`, `AwardsDemoSeedTest` | No external verification of who a nominee is; no physical ticketing link beyond the event broadcast wall |
| **Shared** | Platform kernel | WORKING | API envelope, idempotency key, request logging, phone normalisation | Contract-only module; envelope applied only to `/api/v1` |

**Counts:** 37 modules; WORKING 20; ENHANCE 7; PARTIAL 2; EXTERNAL 2; INCOMPLETE 1
(Analytics); plus `Shared` as kernel. No module is DESIGN-ONLY at the module level; Trade is
PARTIAL at the capability level.

---

## 2. Existing Mini Apps (mandatory preservation list)

The master specification lists 15 existing Mini Apps. Actual implementation:

| # | Mini App (spec) | Registry tile | Backend | Member web screens | Status | Notes |
| ---: | --- | --- | --- | --- | --- | --- |
| 1 | Mingalarpar | `mingalarpar` | Full (legacy + market) | Yes (`mingalarpar*`, `mp-*`) | WORKING | Merchant portal + admin |
| 2 | Shop | `shop` | Full | Yes (`shop*`, `product`, `cart`, `orders`) | WORKING | Music/books are Shop digital categories, not separate apps |
| 3 | Trade | `trade` | v1 + v2 core | Yes (`trade*`) | PARTIAL | POs/contracts/escrow/disputes/tenders absent |
| 4 | Wallet | **No tile** — separate sidebar entry | Full | Yes (`wallet*`, `red-packet*`) | WORKING | Should become a first-class Mini App |
| 5 | Mobile & Bills | `bills` | Full (mock biller) | Yes (`bills*`) | EXTERNAL | Needs real biller |
| 6 | Taxi | `taxi` | Full | Yes (`taxi*`, `taxi-driver`) | WORKING | |
| 7 | Delivery & Logistics | `delivery` | Full | Yes (`delivery*`, `delivery-partner`) | ENHANCE | |
| 8 | Bus Guide | `bus-guide` | Full | Yes (`bus-guide*`) | WORKING | |
| 9 | Natural Disasters & Alerts | `weather` | Open-Meteo + USGS + operator bulletins | Yes (`weather*`) | WORKING | |
| 10 | Myanmar Dictionary | `dictionary` | Full | Yes (`dictionary*`) | WORKING | |
| 11 | Public Services | `public-services` | Full | Yes (`public-service*`) | WORKING | |
| 12 | Donations | `donation` | Full | Yes (`donation*`) | WORKING | |
| 13 | Advertising | `advertise` | Full | Yes (`advertise*`) | WORKING | Wallet-funded |
| 14 | Business Accounts | **No tile** | Full | Screens via vendor/business flows | PARTIAL | Not a discoverable Mini App; needs a launch surface |
| 15 | Membership & Loyalty | `membership`, `rewards` | Full | Yes (`membership`, `rewards`, `coupons`) | WORKING | Two membership concepts |

### Other registry entries (28 total, `MiniAppsSeeder`)

Also seeded: `music`, `books`, `restaurants`, `promotions`, `nearby`, `businesses`,
`locations`, `coupons`, `red-packet`, `jobs`, `marketplace`, `learning`, `hireme`,
`market-prices`.
Some are navigation shortcuts into Shop/discovery rather than independent applications
(`music`, `books`, `restaurants`, `nearby`, `businesses`, `locations`, `promotions`,
`coupons`). This should be made explicit in the target registry with an app `type`
(e.g. `native`, `webview`, `shortcut`).

### Mini App platform capabilities

| Capability | Status | Evidence |
| --- | --- | --- |
| Unique ID/slug/name/description/icon/colour/position/active | WORKING | `mini_apps` columns |
| Categories, owner, module reference, version, launch route | PLANNED | absent |
| Lifecycle (draft → published → suspended → archived) | PLANNED | only `is_active` |
| Permissions / subscription requirements | PLANNED | absent |
| Country/language availability | PLANNED | absent |
| Discovery / search / featured / popular / recent / favourites | PLANNED | only list endpoint |
| Deep links | PLANNED | no URL routing in client |
| Per-app analytics | PLANNED | absent |
| Activation without frontend release | PLANNED | hard-coded switch |

---

## 3. Cross-cutting capabilities

| Capability | Status | Notes |
| --- | --- | --- |
| API versioning | PARTIAL | `/api/v1` exists; legacy `/api` identical and unversioned; no v2 strategy |
| Response envelope | PARTIAL | Applied to `/api/v1` only; legacy responses differ |
| Pagination metadata | WORKING | `meta.has_more`, `request_id`; per-endpoint shapes vary |
| Idempotency | WORKING | 77 route declarations, `idempotency_keys` table |
| Rate limiting | WORKING | ~30 named limiters (api, otp, payments, taxi, trade, redemption…) |
| Request correlation | WORKING | `AssignRequestId`, `X-Request-Id`, `LogApiRequests` |
| Audit logging | PARTIAL | 77 files use `AuditLogger`; no retention/immutable storage |
| Domain events | PARTIAL | Broadcast events for chat/calls/taxi/hire; notification bridge; no generic bus/outbox |
| Webhooks | WORKING (outbound) | Signed, retried, admin page; inbound provider webhooks absent |
| Feature flags | PLANNED | Only global settings toggle services (`market_enabled`, `taxi_enabled` middleware) |
| Localization | PLANNED | No `lang/`, no locale negotiation, inline strings |
| Multi-currency | PLANNED | Single ATT default; 45 currency columns; no FX |
| Search | INCOMPLETE | DB `LIKE`/filters; no search engine, no relevance service |
| Geo | INCOMPLETE | Haversine in PHP for nearby offers/businesses; no spatial index |
| File/media pipeline | INCOMPLETE | Signed URLs + private/public disks; no thumbnailing, transcoding, CDN, AV scan |
| Export/CSV | WORKING | Admin exports across modules |
| Data deletion | PARTIAL | Anonymising account deletion; no export/portability |
| Multi-tenancy | PLANNED | No tenant scoping |
| Observability | PARTIAL | Health endpoint + logs; no APM/metrics/tracing/alerts |
| CI/CD | PLANNED | None |

---

## 4. Test coverage snapshot

| Area | Test files | Baseline |
| --- | --- | --- |
| Auth, security, privacy | `AuthTest`, `SecurityTest`, `PrivacyTest`, `SessionTest`, `BackendHardeningTest` | Green |
| Chat/calls/contacts/sync | `ChatTest`, `CallTest`, `ContactSyncTest`, `SyncTest`, `MessageActionsTest`, `BroadcastTest` | Green |
| Wallet/payments | `WalletLogicTest`, `AtutuPayTest`, `PaymentTest`, `DoubleEntryLedgerTest`, `IdempotencyTest`, `RedPacket*` | Green |
| Shop/commerce | `ShopTest`, `CommerceTest`, `ShopExperienceTest`, `ShopFulfillmentTest`, `ShopPostPurchaseTest`, `VendorShopTest`, `ProductDetailsTest`, `DigitalProductTest` | Green |
| Mingalarpar | `MingalarparTest`, `MingalarparMarketTest`, `AdminMingalarparPanelTest`, merchant portal tests | Green |
| Trade | `TradeTest`, `AdminTradeTest` | Green (v1-heavy) |
| Vertical apps | Taxi, Delivery, Bills, Bus, Dictionary, Public Services, Weather, Market Prices, Donations, Ads, Jobs, Learning, Savings, Moments, HireMe, Marketplace | Green |
| API contract/docs | `ApiV1Test`, `ApiCompletenessTest`, `ApiDocsTest` | **1 failure** (52 undocumented routes) |
| Admin console | `AdminPanelSmokeTest` (covers pages/filters/exports), module-specific admin tests | Green |

No browser/E2E, load, concurrency, chaos, penetration or accessibility suites exist.

---

## 5. Preservation matrix

| Must not break | Where it is exercised |
| --- | --- |
| Existing login + tokens | `AuthTest`, mobile client |
| Chat history, sync, receipts | `ChatTest`, `SyncTest`, `DeliveryReceiptTest` |
| Audio/video signalling | `CallTest`, `BroadcastTest` |
| Wallet balances + ledger | `WalletLogicTest`, `DoubleEntryLedgerTest` |
| Shop products/orders/vendor ops | Shop suite |
| Mingalarpar redemption | Mingalarpar suite |
| Taxi booking/tracking | Taxi suites |
| Delivery tracking | Delivery/courier suites |
| Mini App entry points | `MiniAppsTest`, manual browser checks |
| Notifications + push | `NotificationTest`, `PushHardeningTest` |
| Admin operations | `AdminPanelSmokeTest` and module admin tests |
| Legacy `/api` contract | `ApiCompletenessTest` and the shipped PWA |

Any Phase 1+ change must keep every row in this matrix green.
