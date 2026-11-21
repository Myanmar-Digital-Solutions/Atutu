# Implementation Roadmap

Status legend: ✅ done · 🟡 partial · ⬜ todo

| Phase | Scope | Status | Notes |
| --- | --- | --- | --- |
| 1 | System audit | ✅ | `docs/architecture/system-audit.md` |
| 2 | Architecture, ERD, API contract, migration strategy | ✅ | `docs/architecture/*`, `docs/openapi.yaml` |
| 3 | Laravel foundation | ✅ | Laravel 12 modular monolith |
| 4 | Auth + member profiles | ✅ | Sanctum, sessions, devices, profile |
| 5 | Membership engine | 🟡 | Cards/tiers live; generic plans separate; add entitlement facade |
| 6 | Merchant platform | 🟡 | Profile/branches/offers/redemptions live; crew + KYB missing |
| 7 | Marketplace | ✅ | Categories, offers, search, filters, nearby |
| 8 | Wallet, favorites, savings | 🟡 | Favorites live; wallet + analytics being completed now |
| 9 | Redemption engine | ✅ | Hashed token, locks, states, void, audit |
| 10 | Admin platform | 🟡 | Market console complete; campaigns/settings expansion todo |
| 11 | Payments + notifications | 🟡 | Wallet settlement + coupon notifications; gateways/reminders todo |
| 12 | Frontend enhancement | 🟡 | Legacy card mini-app shipped; market UI in progress |
| 13 | Full integration | ⬜ | Wire every workflow end-to-end and contract-test |
| 14 | QA | 🟡 | Feature suite green; concurrency/E2E missing |
| 15 | Production readiness | 🟡 | Backups documented; monitoring/Redis todo |

## Immediate sequence

1. **Wallet + recently viewed + savings analytics** (backend, this iteration).
2. **Marketplace member UI** in `public/web` (discover, offer detail, redeem, wallet, favorites).
3. **Merchant crew API/UI + KYB documents**.
4. **Campaigns + scheduled notifications** (offer expiry, membership renewal).
5. **Payment adapters** + subscription renewal.
6. **Hardening**: Redis catalog cache, geospatial nearby, concurrency tests, E2E.

## Exit criteria per phase

- Phase 8: `GET /market/wallet` returns coupons by status; `GET /market/savings` returns monthly,
  category and merchant breakdowns; home exposes recently viewed; tests cover all three.
- Phase 12: A member can discover → view → redeem → display coupon → see it in wallet, entirely
  from the shipped web client, with backend eligibility.
- Phase 6: Staff can be invited, scoped to a merchant, and blocked; KYB documents upload and are
  reviewed by admin.
- Phase 10: Campaign CRUD and merchandising slots control the home feed.
- Phase 11: Offer-expiry and membership-expiry reminders fire idempotently from the scheduler.
