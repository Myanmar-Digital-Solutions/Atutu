# Atutu Trade v2 — Design Package

**Status:** implemented in `app/Modules/Trade` across phases 1–4. This package remains the design reference; `../openapi.yaml` is the live API contract and Admin → Trade hosts the operating console.

Atutu Trade is an Alibaba-class, multi-mode trading platform built on the existing Laravel backend. It serves four transaction modes from one identity, catalog, order, payment, document and audit layer:

| Mode | Counterparties | Core flow |
|---|---|---|
**B2C** | business → consumer | browse → buy now → pay → ship → confirm |
**B2B** | business → business | RFQ → quote → contract → Trade Assurance escrow → produce → ship → accept → release |
**G2B** | government → business | tender → sealed bid → evaluation → award → contract/PO → delivery → treasury payment |
**G2G** | government → government | framework agreement → draw-down order → delivery → treasury payment |

The current module (`trade_listings` + `trade_inquiries`) remains live as the **spot board** and is extended backward-compatibly.

---

## Package contents

| File | What it covers |
|---|---|
| [00-architecture.md](00-architecture.md) | scope mapping, domain model, organization/KYB, money & escrow, commission, government procurement, security, rollout |
| [01-schema.sql](01-schema.sql) | production DDL for 30 new tables + additive changes to `trade_listings` / `trade_inquiries` |
| [02-api-state-machine.md](02-api-state-machine.md) | endpoint catalogue, state machines, permissions, payload examples, error codes, jobs |
| [03-mobile-ux.md](03-mobile-ux.md) | navigation, buyer/supplier/agency/admin journeys, screen inventory, status mapping |
| [../openapi.yaml](../openapi.yaml) | to be extended during phase 1 implementation |

---

## Key design decisions

1. **Extend, don't duplicate.** Organizations sit on top of `users`; suppliers may link to an existing Shop `Vendor` or MiniApps `Business`. Orders, payments, chat, notifications and the wallet ledger are reused.
2. **Database-enforced invariants.** An RFQ can have exactly one accepted quote (`accepted_rfq_id` generated unique column); a quote produces exactly one order (`quote_id` unique); one escrow hold per order; one open dispute per order; one bid per supplier per tender.
3. **Escrow is a state machine over the ledger.** Money moves only through `WalletService`; a new `trade_clearing` system account plus `trade_escrow_fund/release/refund/commission` reasons track every movement. Gateway-funded holds follow the existing shop convention and are reconciled nightly.
4. **Commission is snapshotted.** `commission_bps` is fixed on the order; partial releases take commission proportionally, and the final release absorbs rounding.
5. **Government mode is auditable by construction.** Sealed bids are omitted from API responses until opening; every government transition writes a hash-chained `trade_audit_events` row in the same transaction; dual approval is policy-driven.
6. **Modes differ by policy, not forks.** `TradeModePolicy` resolves escrow, approval thresholds, commission and document requirements from `config/atutu.php` and the organization.
7. **No destructive financial deletes.** Cancellation and disputes change status/timestamps; documents and audit rows are append-only.

---

## Implementation plan

### Phase 1 — Identity, catalog, RFQ, quotes

**Deliverables**

- Laravel migration for: `trade_organizations`, `trade_organization_members`, `trade_verifications`, `trade_supplier_profiles`, `trade_products`, `trade_product_tiers`, `trade_rfqs`, `trade_rfq_items`, `trade_rfq_invites`, `trade_quotes`, `trade_quote_items`, `trade_audit_events`, plus the additive `trade_listings` / `trade_inquiries` changes.
- Models, policies, resources; `OrganizationService`, `VerificationService`, `CatalogService`, `RfqService`, `QuoteService`.
- APIs: organizations, members, verification, supplier directory, products/tiers, RFQs, quotes; chat cards; notifications; admin verification queue.
- `AuthorizationService`/policy checks for the role matrix.

**Exit criteria**

- Verified supplier publishes a tiered product; unverified supplier cannot.
- Buyer posts an RFQ, invites suppliers, receives quotes, accepts one.
- Exactly one accepted quote and one order under concurrent accept requests.
- Role/ownership tests pass for every endpoint.
- Existing `TradeTest` / `AdminTradeTest` still pass.

### Phase 2 — Orders, escrow, logistics, contracts, disputes

**Deliverables**

- Migration for: `trade_orders`, `trade_order_items`, `trade_order_milestones`, `trade_escrow_holds`, `trade_escrow_entries`, `trade_shipments`, `trade_documents`, `trade_contracts`, `trade_disputes`, `trade_dispute_evidence`, `trade_reviews`.
- `WalletService`: `trade_clearing` account + reasons; `EscrowService`, `OrderService`, `ShipmentService`, `ContractService`, `DisputeService`, `ReviewService`.
- Admin: escrow console, dispute arbitration, reconciliation command.
- Realtime events + notification targets.

**Exit criteria**

- Wallet funding debits the buyer and credits `trade_clearing`; release pays the seller net of commission; commission reaches platform revenue.
- Partial releases reconcile to the order commission exactly.
- Dispute freezes escrow; release/refund/split resolutions post correct ledger entries.
- Cancellation before shipment refunds the buyer.
- Ledger/tests prove `trade_clearing` nets correctly for closed orders.

### Phase 3 — G2B tenders and G2G agreements

**Deliverables**

- Migration for: `trade_tenders`, `trade_tender_lots`, `trade_tender_bids`, `trade_tender_bid_items`, `trade_tender_evaluations`, `trade_tender_clarifications`, `trade_g2g_agreements`.
- `TenderService`, `BidService`, `EvaluationService`, `G2gAgreementService`, government approval policy, audit chain verification, GRN + treasury payment recording.
- Agency/admin screens: tender + G2G console and audit trail viewer under Admin → Trade.
- Scheduled maintenance: `trade:close-tenders`, `trade:open-tenders`, `trade:expire-agreements` and `trade:verify-audit`.

**Exit criteria**

- Sealed bids cannot be read before opening (API + tests).
- Committee scoring, conflict declaration and weighted ranking work.
- Award creates exactly one contract and one `g2b` PO with the required approvals.
- G2G draw-down cannot exceed the remaining ceiling under concurrency.
- Audit chain verifies end-to-end.

### Phase 4 — Scale and polish

**Deliverables**

- Migration for: `trade_risk_flags`, `trade_sanctions_entries`, `trade_screening_results`, `trade_sample_requests`, `trade_inspection_providers`, `trade_inspections`, `trade_fx_rates`, `trade_signature_requests`.
- `TradeSearchService` + `TradeRecommendationService` (grouped search, suggestions, preferred-category rails).
- `RiskService` + `SanctionsService` (order risk signals, screening review, sanctions lists).
- `SampleService` + `InspectionService` (informational workflows — no wallet movement, order totals untouched).
- `FxService` (reference rates, inverse fallback, spread guard) and `ESignatureService` (provider hook that settles through `ContractService::sign`).
- APIs: `/trade/search`, `/trade/search/suggestions`, `/trade/recommendations`, `/trade/samples/*`, `/trade/inspections/*`, `/trade/inspection-providers`, `/trade/fx/rates`, `/trade/fx/convert`, `/trade/contracts/{contract}/esign`, `/trade/esign/{signature}`, `/trade/esign/callback` (HMAC-protected webhook).
- Admin → Trade: Risk, Sanctions, Quality and FX & e-sign tabs.

**Exit criteria**

- Search ordering favors title/category matches; recommendations exclude the viewer's own organizations.
- Confirmed sanctions hits raise a critical risk flag; order risk signals de-duplicate open flags.
- Samples and inspections never post to the wallet or change order totals.
- FX conversion falls back to the inverse pair and rejects stale/missing pairs with `fx_rate_missing`.
- A signed e-signature callback activates a contract only through the normal signing service; unsigned or badly-signed callbacks are rejected.

Feature flags: `trades.enabled_modes` gates each mode so B2C/B2B can launch before government functionality is certified.

### Phase 5 — Analytics and reporting

**Deliverables**

- `TradeAnalyticsService` — cohort analytics over a date window: buyer funnel (RFQ → quote → award), seller funnel (invite → quote → win), order completion, GMV and commission grouped by currency, daily series and top counterparties/categories.
- `GET /api/v1/trade/analytics` scoped to an organization the caller actively belongs to.
- Admin → Trade → **Analytics** tab with date window, funnel conversion, daily charts, top sellers, mode mix and a streamed orders CSV export (audited).
- Window limits: `trades.analytics.default_window_days` (30) and `trades.analytics.max_window_days` (365).

**Exit criteria**

- Every figure counts rows created inside the window, so later status changes never rewrite the cohort.
- Value columns stay per currency; no implicit FX conversion.
- Non-members cannot read another organization's analytics; invalid or oversized windows return 422.
- Admin CSV exports the same window and writes an audit log entry.

---

### Phase 6 — Supplier directory and business verification

**Deliverables**

- Supplier directory filters: `certification`, `incoterm` (Incoterms 2020), `min_rating`, `has_products`, plus `sort=relevance|rating|orders|newest|products`; `q` now also matches city.
- `GET /api/v1/trade/meta` exposes `supplier_incoterms` and `supplier_sorts` for directory UI controls.
- Supplier cards expose `verification_expires_at`, `renewal_due`, `profile_completeness`, `profile_missing`, top-level `certifications` and `incoterms`. Completeness scores only buyer-visible fields, so private KYB data is never leaked or penalised.
- `trade:expire-verifications` (daily 02:45) reminds organizations inside `trades.verification.reminder_days` (30) and downgrades approvals whose `verification_expires_at` has passed. Reminders are idempotent per `reminder_cooldown_days` (7) via the audit chain.
- Expiry marks the approved `trade_verifications` rows `expired`, keeps a pending renewal visible as organization status `pending`, notifies active members, and audits both the organization and the verification.
- Admin → Trade → **Verifications** adds expiring/expired stats, an "Expiring verifications" panel and a "Run reminder & expiry sweep" action (audited as `admin.trade_verification_sweep`).

**Exit criteria**

- Only currently verified organizations appear by default; lapsed approvals drop out without deleting any rows.
- A pending renewal is never overwritten by the expiry sweep and can be approved through the existing queue.
- Expired or rejected organizations can resubmit through the existing verification endpoint.
- Directory filters combine safely and invalid incoterms return 422.

---

## Applying the schema (when implementation starts)

The SQL file is a design artifact, not a Laravel migration. To land it:

1. Back up the `atutu` database.
2. Create `database/migrations/2026_11_21_000001_create_trade_v2_tables.php` from `01-schema.sql`, following existing migration conventions (use schema builder or `DB::statement` for generated columns/checks).
3. Run `php artisan migrate:status` then `php artisan migrate` on a staging copy first.
4. Verify generated columns and foreign keys:

```sql
SELECT COLUMN_NAME, EXTRA
FROM information_schema.columns
WHERE table_schema = 'atutu'
  AND table_name IN ('trade_quotes', 'trade_disputes')
  AND EXTRA LIKE '%GENERATED%';
```

5. Seed/create the `trade_clearing` system wallet lazily via `WalletService::system()`.
6. Add the new reasons and message types as listed at the end of `01-schema.sql`.

The DDL in this package has been syntax-checked against the local XAMPP MariaDB in a throwaway database (39 tables including stubs, 112 foreign keys, both generated columns present). No project database was modified.

---

## Configuration

All knobs live under `config/atutu.php` → `trades` (see architecture §16): commission bps per mode, approval/contract thresholds, escrow auto-release/auto-accept windows, RFQ limits, tender rules, G2G limits, document limits.

---

## Open decisions

1. Confirm B2B/B2C commission rates and government overrides.
2. Decide gateway escrow model: authorize/capture vs. merchant account + manual release.
3. Confirm e-signature legal requirement for government contracts.
4. Confirm treasury integration scope for G2B/G2G payments.
5. Confirm escrow licensing position before enabling wallet-funded B2B escrow in production.
6. Confirm supported foreign currencies and FX source.

---

## Testing checklist

- [ ] Unit: commission/rounding, FX, tier pricing, state guards, role matrix.
- [ ] Feature: every endpoint happy path, forbidden role, invalid transition, idempotent replay.
- [ ] Race: concurrent quote accept, funding, release, G2G draw-down.
- [ ] Ledger: per-order clearing reconciliation; gateway float fixture.
- [ ] Government: sealed-bid leakage, audit hash chain, dual approval.
- [ ] Regression: existing trade tests, full suite, admin smoke.
- [ ] UX: verification/contract/approval gates, wallet shortfall, frozen escrow, expired quote, deep links.
