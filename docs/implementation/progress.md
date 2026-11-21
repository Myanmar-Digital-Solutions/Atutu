# Implementation Progress

Updated: 2026-11-06

## Enterprise transformation — Phase 0 audit ✅, Phase 1 stabilise ✅ (2026-11-06)
Supersedes the earlier audit below with a repository-wide, evidence-backed baseline.
Phase 0 delivered `docs/atutu/` — system audit, feature inventory, database audit,
API/integration map, technical debt register, target architecture, transformation plan and
progress log. Key findings: 1,838 routes, 176 tables, 817 tests (1 failing — 52 undocumented
routes); destructive migration in the tree; blind-index key rotation unrecoverable; payments
and SMS mock/log only.

Phase 1 shipped, additively: production boot guards (fixed OTP, mock payment driver, blind-index
mismatch); `2026_12_09_000001` restoring `vendors.business_id` with pivot backfill;
`2026_12_09_000002` adding ledger `currency`, `reverses_transaction_id` and the
`(entry_group, wallet_id, type)` unique; `identity:check-key`, `identity:reindex`,
`data:export`, `ledger:verify`, `schema:baseline`; destructive-migration CI guard; schema
baseline (187 tables) with a passing reproducibility gate; tested backup/restore drill; OpenAPI
gate green; MariaDB test lane and `.github/workflows/ci.yml`. See `docs/atutu/PROGRESS.md`.

**Next:** Phase 2 — Foundation (contract/versioning, tenancy ratification, observability).

## Phase 1 — System audit ✅
Delivered `docs/architecture/{system-audit,current-architecture,target-architecture,migration-strategy,decisions}.md`,
`docs/implementation/implementation-roadmap.md`, `docs/integration/api-integration-inventory.md`.
Key finding: marketplace backend is largely complete; member marketplace UI, wallet aggregation,
savings breakdowns, merchant crew/KYB, campaigns and payment adapters remain.

## Phase 2 — Architecture and contracts ✅ (baseline)
Existing OpenAPI (`docs/openapi.yaml`) covers market endpoints; target architecture recorded in
the ADRs above. New endpoints are added to OpenAPI as they land.

## Phases 3–7, 9 — Backend foundation, auth, marketplace, redemption ✅ (existing)
Completed before this pass; see `STATE.md` for evidence and test counts.

## Wallet Mini App enhancement ✅ (2026-11-06)
Extended the existing wallet (no rebuild) on top of migration
`2026_12_08_000001_enhance_wallet_mini_app` (Ran): wallet status/freeze,
bcrypt transaction PIN, withdrawal fee/net/cancel, transfer fee, and unique
deposit references.
- [x] Dashboard API: available/reserved/pending totals, 6-month statistics, account number, PIN state
- [x] Manual deposits: provider options, receipt upload, history, detail, owner-only receipt, cancel, admin approve/reject (credited exactly once)
- [x] Withdrawals: fee quote, reserve enforcement, hold at request time, cancel refund, admin approve/reject
- [x] Transfers: recipient resolution (username/phone/`ATU-…`), instant settlement with fee ledger group, pending accept/return, frozen-wallet guard
- [x] QR: HMAC pay codes, `atutu://pay/…` payloads, self-detection, rate-limited resolve, QR payment
- [x] Transaction PIN lifecycle (hash only) enforced on withdrawals, transfers and QR payments
- [x] History: reference search, direction/reason/status/date/amount filters, totals, detail, receipt, cross-user 404
- [x] Admin console: wallet controls (freeze/unfreeze with reason), accounts filter, deposit review with receipt, withdrawal decisions, adjustments with reason, transfers/red packets/system accounts/reports
- [x] `public/web` wallet screens: deposit list/detail, withdraw with quote, send/instant, receive QR, scanner, records, history filters/paging, security; assets `20261106-walletpro2`, shell cache `atutu-shell-v27`
- [x] Provider status verified and documented: mock card gateway + manual KBZPay/KBZ Bank only; Wave/AYA/CB/UAB are not integrated
- [x] Feature tests: `WalletMiniAppTest` 11/177; wallet-related suites 54/618
- [x] Live browser check: dashboard, deposit submit/cancel, withdraw empty state, send/instant transfer, receive QR, scan prefill, PIN set/remove, wrong-PIN 422, frozen wallet 422, admin wallet pages
- [x] Full suite: 868 tests / 8,042 assertions, OK

## Phase 8 — Wallet, favorites, savings ✅
- [x] `mingalarpar_market_offer_views` migration + model (`datetime viewed_at`, unique user/offer)
- [x] Record views on offer detail (authenticated members only)
- [x] `GET /mingalarpar/market/recently-viewed`
- [x] Home: `recently_viewed_offers`, `popular_categories`, `recommended_offers`
- [x] `GET /mingalarpar/market/wallet` grouped by coupon status + savings + membership card
- [x] `GET /mingalarpar/market/savings` monthly series, by category, by merchant
- [x] Feature tests for all of the above (`MingalarparMarketTest` 18 tests / 160 assertions)
- [x] OpenAPI + README/STATE updates

## Phase 12 — Frontend marketplace ✅
- [x] Market home inside Mingalarpar mini-app (`mp-discover`)
- [x] Category/offer browsing + search + filters (`mp-offers`, debounce, sort, load more)
- [x] Offer detail with eligibility and redeem (`mp-offer`)
- [x] Coupon display (token QR + code) and cancellation (`mp-wallet`, `mp-coupon`)
- [x] Favourites and savings screens (`mp-favorites`, `mp-savings`), merchant profile (`mp-merchant`)
- [x] Browser verification on the live dev server (login → discover → offer → redeem → wallet → coupon → cancel → savings → favourites → merchant; console clean)

## Bill proof + admin approval ✅
- [x] Migration adding `bill_proof_path`, `bill_submitted_at`, `bill_reviewed_at`, `bill_reviewed_by`, `bill_review_note`
- [x] `pending` redemption status counted toward limits but not toward savings
- [x] Merchant completion requires a receipt photo (multipart `bill_proof`, 5 MB image)
- [x] Admin approve credits savings/offer count; reject restores the coupon to active/expired
- [x] Admin API + console bill review panel, wallet Pending tab, pending badges, notifications and audit events
- [x] Feature tests (`MingalarparMarketTest` 20 tests / 204 assertions, `AdminMingalarparPanelTest` 16 / 136) and OpenAPI/README updates

## Phase 6 / 10 / 11 — follow-ups
- [ ] Merchant crew invite/role/disable endpoints and portal
- [ ] KYB document upload + admin review
- [ ] Campaigns and merchandising slots
- [ ] Offer/membership expiry notifications
- [ ] Payment provider adapters

## Test log

| Date | Command | Result |
| --- | --- | --- |
| 2026-11-05 | `php artisan test --filter MingalarparMarket` | 15 tests / 114 assertions OK |
| 2026-11-05 | full suite | 688 tests / 6,404 assertions OK |
| 2026-11-06 | `php artisan test --filter MingalarparMarket` | 18 tests / 160 assertions OK |
| 2026-11-06 | full suite (`php artisan test --compact`) | 701 tests / 6,506 assertions OK |
| 2026-11-06 | live browser (member web app) | discover/offers/offer/redeem/wallet/coupon/cancel/savings/favourites/merchant verified; no console errors |
| 2026-11-06 | `php artisan test --filter "MingalarparMarketTest\|AdminMingalarparPanelTest"` | 36 tests / 340 assertions OK |
| 2026-11-06 | full suite (`php artisan test`) | 721 tests / 6,790 assertions OK |
| 2026-11-06 | `php artisan test tests/Feature/WalletMiniAppTest.php` | 11 tests / 177 assertions OK |
| 2026-11-06 | `php artisan test` (wallet/payment/red-packet suites) | 54 tests / 618 assertions OK |
| 2026-11-06 | full suite (`php artisan test --compact`) | 868 tests / 8,042 assertions OK |
