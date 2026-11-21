# Target Architecture — Mingalarpar Enterprise 2.0

## Principles

- **Enhance, do not rebuild.** Keep Laravel 12, the module layout, the SPA and both consoles.
- **API-first.** Every member/merchant/admin capability is an HTTP endpoint with validation,
  authorization, envelope and OpenAPI contract.
- **One entitlement authority.** No client decides eligibility, pricing or savings.
- **Additive data evolution.** New tables/columns only; destructive changes require a backup
  and an approved migration.

## Logical layers

```
Presentation   Web SPA (Discover/Categories/Merchants/Offer/Wallet/Savings/Profile)
              Flutter client (external, same API)
              Merchant portal   Admin console
API            /api/v1 (and /api alias) — versioned, enveloped, throttled
Security       Sanctum, policies, tenant scoping, idempotency, audit log, rate limits
Domain         Catalog · Membership/Entitlements · Offers · Redemption · Wallet
              Favorites · Savings · Campaigns · Merchant/Crew · Payments · Notifications
Data           MySQL (InnoDB, FKs, unique constraints, ULIDs for external refs)
Infrastructure Queue, Scheduler, Filesystem/signed URLs, Redis cache (phase 2), Reverb
```

## Domain responsibilities

| Domain | Responsibility | Existing base |
| --- | --- | --- |
| Catalog | categories, merchants, branches, hours, search | `MarketCatalogService` |
| Entitlements | member → card/tier/plan → allowed action | `MarketEligibilityService` |
| Offers | lifecycle, review, media, rules | `MarketOffer`, `MarketAdminService` |
| Redemption | token, session, validate, complete, void | `MarketRedemptionService` |
| Wallet | coupon states, expiry, history | redemptions + coupons (extend) |
| Favorites | saved offers, recently viewed | favorites (extend) |
| Savings | verified ledger, monthly/category/merchant analytics | savings tables (extend) |
| Merchant | profile, crew, KYB, analytics | merchant + merchant_users (extend) |
| Campaigns | featured collections, scheduled promotions | new |
| Payments | provider adapters + wallet settlement | Payments module (extend) |
| Notifications | in-app, email, push, scheduled reminders | Notifications module (extend) |
| Administration | approvals, reporting, settings, audit | admin console (extend) |

## Membership model decision

Keep the **Mingalarpar card/tier** as the entitlement source for marketplace offers because it
already drives eligibility and redemption. Introduce a thin `EntitlementService` interface that
resolves a member's active entitlement (`rank`, `key`, `expires_at`) from either a Mingalarpar
card or a generic `MembershipSubscription`, so the two systems converge without a data migration.

## Non-functional targets

- Every money value: integer minor units (ATT has no decimals) + currency column.
- Every externally exposed record: ULID/UUID.
- Every state change: audit log + domain event + notification where user-relevant.
- Every list endpoint: pagination metadata, bounded `limit`, eager loading (no N+1).
- Redemption concurrency: row locks + unique constraints + idempotency keys.
- Caching: private member data never cached across users; public catalog cacheable with tags.
- Localization: `lang/{en,my}` for API messages and UI dictionaries; ATT/timezone/date formats
  configurable.

## Rollout shape

1. Backend completeness (wallet, analytics, staff, campaigns, notifications).
2. Member UI on the existing SPA.
3. Payment adapters and subscription renewals.
4. Performance (Redis, geospatial search) and QA hardening.
