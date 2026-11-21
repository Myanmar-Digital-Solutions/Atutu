# Atutu Trade v2 — Architecture, Money Flow & Rollout

**Status:** design specification, ready to implement.
**Companion files:** [schema](01-schema.sql) · [API + state machines](02-api-state-machine.md) · [mobile UX](03-mobile-ux.md) · [index](README.md)

---

## 1. Scope and how it maps to this codebase

The current Trade module is a free classified board:

- `trade_listings` — an offer (`intent = offer`) or a want-to-buy post (`intent = want`) tagged `b2b`, `b2c` or `marketplace`
- `trade_inquiries` — one contact message per buyer per listing
- contact happens off-platform (phone/e-mail); there is no organization identity, catalog, quotation, order, escrow, logistics, contract, tender or dispute layer.

The target product is an Alibaba-class multi-mode trade platform that serves four transaction modes in one domain:

| Mode | Who trades | Typical flow |
|---|---|---|
| **B2C** | business → consumer | browse → buy now → pay → ship → confirm | 
| **B2B** | business → business | browse / RFQ → quote → negotiate → contract → escrow → produce → ship → accept → release |
| **G2B** | government → business | tender → sealed bid → evaluation → award → contract → purchase order → delivery → payment |
| **G2G** | government → government | framework agreement → draw-down order → delivery → treasury payment |

All four share one identity layer (organizations), one catalog (products), one order/payment/escrow engine, one document store, one audit trail, and one notification/chat surface. Only negotiation and approval rules differ.

### 1.1 Mapping requested concepts onto existing tables

| Requested concept | Implemented as | Why |
|---|---|---|
| Company / agency account | `trade_organizations` + `trade_organization_members` | The app has `users`, `businesses` (directory) and `vendors` (shop) but no legal-entity account with roles |
| KYB / badge | `trade_verifications` | Verification is a reviewed, expiring process, not a boolean |
| Supplier storefront | `trade_supplier_profiles` | Capabilities, certifications, ports and payment terms belong to the supplier org, not to each product |
| Product / SKU | `trade_products` + `trade_product_tiers` | MOQ, tier pricing, incoterms, HS code and lead time do not fit `shop_products` |
| RFQ | `trade_rfqs` + `trade_rfq_items` + `trade_rfq_invites` | Multi-line sourcing request with invited suppliers |
| Quotation | `trade_quotes` + `trade_quote_items` | Revisable, expiring offer; one accepted quote per RFQ enforced by DB |
| Sales order | `trade_orders` + `trade_order_items` + `trade_order_milestones` | One lifecycle for B2C/B2B/G2B/G2G |
| Trade Assurance | `trade_escrow_holds` + `trade_escrow_entries` | Escrow is a state machine around existing wallet ledger rows |
| Contract | `trade_contracts` | Signed agreement separate from the order it governs |
| Logistics | `trade_shipments` + `trade_documents` | Multi-modal shipment, B/L, CO, packing list, inspection |
| Tender | `trade_tenders` + lots + bids + evaluations + clarifications | Public procurement with sealed bids and committee scoring |
| G2G framework | `trade_g2g_agreements` | Ceiling-based agreement that draw-down orders consume |
| Dispute | `trade_disputes` + `trade_dispute_evidence` | Freezes escrow; arbitration is an admin workflow |
| Review | `trade_reviews` | Dimensional ratings aggregate on the organization |
| Audit | `trade_audit_events` | Append-only hash-chained log for government and financial actions |

### 1.2 Existing modules reused unchanged

- **Auth / Users** — Sanctum auth, `User::displayName()`.
- **Wallet** — double-entry `wallets` / `wallet_transactions`. New system account `trade_clearing`, new reasons listed in §5.
- **Payments** — gateway-agnostic `payments` with morph subject; new `subject` = escrow hold.
- **Chat** — one `conversation` per RFQ / order / tender clarification; special message cards via `messages.type` (`trade_quote`, `trade_order`, `trade_bid`, `trade_contract`; all ≤ 16 chars).
- **Notifications** — `NotificationService::notify()` with `target` deep links; mapping extended in `NotificationTarget`.
- **BusinessAccounts** — seller plans/add-ons can gate listing limits later; not part of the core flow.
- **MiniApps `Business` / Shop `Vendor`** — optional one-to-one links from an organization so a shop owner or directory business does not re-enter identity data.

### 1.3 Existing files this design touches during implementation

- `app/Modules/Trade/` — new models, services, controllers, resources, policies, events.
- `routes/api.php` — `/api/v1/trade/*` (existing listing routes stay).
- `routes/web.php` — admin verification, escrow, dispute, tender oversight.
- `config/atutu.php` → `trades` — new knobs (§16).
- `app/Modules/Wallet/Services/WalletService.php` — `trade_clearing` account + reasons.
- `app/Modules/Notifications/Support/NotificationTarget.php` — trade screens.
- `database/migrations` — one additive migration after `2026_11_11_000001_create_trade_tables.php`.
- `docs/openapi.yaml` — contract for every new endpoint.
- `README.md` module section — Trade v2 entry.

### 1.4 Backward compatibility

The existing board stays live and becomes the **spot board**:

- `trade_listings` gains nullable `organization_id`, `trade_product_id`, `allow_rfq`, `visibility`, `terms`.
- A published listing can be promoted to a `trade_products` row; the listing keeps redirecting to the storefront.
- Existing inquiry endpoints, admin screens and `TradeTest` keep passing unchanged. New inquiry statuses are additive (`converted`), never repurposed.
- Existing listing values (`b2b`, `b2c`, `marketplace`) remain valid; new `trade_type` values `g2b`, `g2g` are added for government notices.

---

## 2. Domain model

### 2.1 Commerce core (B2C + B2B)

```mermaid
erDiagram
    users ||--o{ trade_organization_members : "belongs to"
    trade_organizations ||--o{ trade_organization_members : "has"
    trade_organizations ||--o{ trade_verifications : "submits"
    trade_organizations ||--o| trade_supplier_profiles : "supplier profile"
    trade_organizations ||--o{ trade_products : "sells"
    trade_products ||--o{ trade_product_tiers : "volume price"
    trade_organizations ||--o{ trade_rfqs : "buyer posts"
    trade_rfqs ||--o{ trade_rfq_items : "lines"
    trade_rfqs ||--o{ trade_rfq_invites : "invites"
    trade_rfqs ||--o{ trade_quotes : "receives"
    trade_quotes ||--o{ trade_quote_items : "lines"
    trade_quotes ||--o| trade_orders : "accepted into"
    trade_organizations ||--o{ trade_orders : "buyer / seller"
    trade_orders ||--o{ trade_order_items : "lines"
    trade_orders ||--o{ trade_order_milestones : "schedule"
    trade_orders ||--o| trade_escrow_holds : "escrow"
    trade_escrow_holds ||--o{ trade_escrow_entries : "movements"
    trade_orders ||--o{ trade_shipments : "logistics"
    trade_orders ||--o{ trade_documents : "paperwork"
    trade_contracts ||--o{ trade_orders : "governs"
    trade_orders ||--o| trade_disputes : "at most one open"
    trade_orders ||--o{ trade_reviews : "rated"
```

Key database guarantees (details in [01-schema.sql](01-schema.sql)):

- `trade_quotes.accepted_rfq_id` is a stored generated column with a unique index: an RFQ can never have two accepted quotes, even under a race.
- `trade_orders.quote_id` is unique and nullable: an accepted quote produces exactly one order.
- `trade_escrow_holds.order_id` is unique: one escrow account per order.
- `trade_reviews (order_id, reviewer_user_id)` is unique.
- Financial and government rows are never hard-deleted; cancellation sets status + timestamps.

### 2.2 Government procurement (G2B + G2G)

```mermaid
erDiagram
    trade_organizations ||--o{ trade_tenders : "agency publishes"
    trade_tenders ||--o{ trade_tender_lots : "lots"
    trade_tenders ||--o{ trade_tender_bids : "receives"
    trade_tender_bids ||--o{ trade_tender_bid_items : "priced lots"
    trade_tender_bids ||--o{ trade_tender_evaluations : "scored by committee"
    trade_tenders ||--o{ trade_tender_clarifications : "Q&A"
    trade_tenders ||--o| trade_contracts : "award creates"
    trade_tenders ||--o| trade_orders : "award creates PO"
    trade_organizations ||--o{ trade_g2g_agreements : "counterparties"
    trade_g2g_agreements ||--o{ trade_orders : "draw-down"
```

Government rules encoded in the schema:

- A tender has `agency_org_id`; only a member of that org with `procurement_officer` or `approver` role can publish/award.
- Bids are `sealed` until `trade_tenders.opening_at`; API hides amounts and bid counts until the opening action stamps `opened_at` on all bids.
- One bid per `(tender, supplier_org)`.
- Every state-changing government action writes a `trade_audit_events` row in the same transaction; entries are hash-chained (`previous_hash` → `hash`) so tampering is detectable.
- G2G orders require a counterparty agreement with enough remaining `ceiling_amount - consumed_amount`.

### 2.3 Organization identity

`trade_organizations.kind`:

| kind | Used by | Verification requirement |
|---|---|---|
| `company` | B2B, B2C seller, G2B bidder | business registration + tax ID (KYB) |
| `government` | G2B buyer, G2G both sides | agency code + approver attestation |
| `ngo` | B2B/B2C optional | registration certificate |
| `individual` | B2C buyer only | phone + NRC (identity) |

Verification ladder (`trade_organizations.verification_status` + `tier`):

1. `unverified` → can browse, chat, save drafts.
2. `pending` → submitted documents; cannot publish products, quote, bid or fund an order.
3. `verified` → can trade. Badge "Verified" in directory.
4. `gold` → verified + trade history threshold + audit (config). Priority ranking.
5. `government` → only via internal admin provisioning; explicit agency code and approver list.

Verification expires (`verification_expires_at`); expiry job downgrades to `unverified` and pauses products. Suspension (`status = suspended`) blocks every transition except cancel/refund.

### 2.4 Roles

Organization membership roles:

| Role | Products | RFQ | Quotes | Orders | Finance | Members | Verification |
|---|---|---|---|---|---|---|---|
| `owner` | all | all | all | all | all | all | submit |
| `admin` | all | all | all | all | all | all | submit |
| `sales` | own products | view | create/revise | fulfil | view | – | – |
| `procurement` | – | create/award | view | approve PO | – | – | – |
| `finance` | – | – | view | view | fund/release view | – | – |
| `approver` | – | – | – | approve | view | – | – |
| `viewer` | view | view | view | view | – | – | – |

Government adds two capability flags on membership: `committee_member` (may score bids) and `auditor` (read-only access to audit log and all tenders of the agency). B2C buyers act as individuals; they need no membership.

---

## 3. Mode matrix

| Dimension | B2C | B2B | G2B | G2G |
|---|---|---|---|---|
| Discovery | product catalog, search | product catalog + RFQ | published tenders | framework agreements |
| Price | listed price/tier | tiered + negotiated quote | bid price per lot | agreed schedule in agreement |
| Negotiation | none / chat | RFQ → quote revisions | sealed bid + clarifications | amendment to agreement |
| Contract | optional receipt | sales contract (digital signature) | award contract | framework agreement + contract |
| Approval | none | buyer finance/approver if org policy | procurement officer + approver (+ committee for above threshold) | both agencies' approvers |
| Payment | wallet / gateway / manual | escrow (wallet / gateway / manual transfer) | treasury transfer, recorded with payment advice | treasury transfer |
| Escrow | optional (auto-release) | yes ("Trade Assurance") | optional/no | no |
| Commission | `trade.b2c_commission_bps` | `trade.commission_bps` | `trade.gov_commission_bps` (default 0) | 0 |
| Documents | receipt | proforma, contract, invoice, packing list, B/L, CO, inspection | tender docs, bid bond, award, contract, GRN | agreement, release order, GRN |
| Audit | standard | standard | hash-chained, mandatory | hash-chained, mandatory |

Commission, escrow defaults and approval thresholds are configuration, not code branches: `TradeModePolicy` resolves them from `config/atutu.php` per mode and the order currency.

---

## 4. Money model

### 4.1 Invariants

1. All money movements go through `WalletService`; no module writes `wallets.balance` directly.
2. Amounts are `BIGINT` in the **minor unit of the listed currency** (`currency_exponent`; ATT = 0, USD = 2). Settlement into the ATT ledger uses `fx_rate` (DECIMAL(18,8)) and a stored `settlement_amount`.
3. Financial rows are immutable once posted; corrections are new entries.
4. Commission is snapshotted on the order (`commission_bps`, `commission_amount`) at contract/order creation, so later config changes never rewrite history.
5. `trade_clearing` must reconcile daily: wallet-funded float + gateway receivable + treasury memo = 0 against released/refunded totals.

### 4.2 New ledger account and reasons

```
WalletService::ACCOUNT_TRADE_CLEARING = 'trade_clearing'
```

| Reason | Direction | Counterparty | When |
|---|---|---|---|
| `trade_escrow_fund` | debit buyer wallet → credit `trade_clearing` | buyer wallet | wallet-funded escrow |
| `trade_escrow_release` | debit `trade_clearing` → credit seller wallet | seller wallet | milestone/order release |
| `trade_escrow_refund` | debit `trade_clearing` → credit buyer wallet | buyer wallet | cancel/refund/dispute award |
| `trade_commission` | `trade_clearing` → `platform_revenue` | system | on each release |
| `trade_fee` | buyer wallet → `platform_revenue` | buyer | optional service fees (inspection, featured) |
| `trade_fee_refund` | `platform_revenue` → buyer wallet | system | fee reversal |

Gateway-funded escrow follows the existing shop convention: the charge is recorded in `payments`; the money is held by the gateway/merchant account, so `trade_clearing` carries the corresponding negative float until release. A nightly `trade:reconcile-clearing` compares gateway settlement reports and manual bank advices to ledger totals.

### 4.3 Escrow lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending
    pending --> funded: fund (wallet/gateway/manual approved)
    funded --> partially_released: release milestone
    partially_released --> partially_released: release milestone
    partially_released --> released: final release
    funded --> released: single release (B2C)
    funded --> frozen: dispute opened / admin freeze
    partially_released --> frozen: dispute opened
    frozen --> released: resolved in seller's favour
    frozen --> refunded: resolved in buyer's favour
    frozen --> partially_released: split resolution
    funded --> refunded: cancel before shipment
    released --> [*]
    refunded --> [*]
```

`trade_escrow_holds` stores the aggregate; `trade_escrow_entries` stores each fund/release/refund/commission movement with its wallet transaction id. An order can only move to `completed` when the hold is `released` (or `refunded` for cancellation).

Release rules:

- **B2C**: delivery confirmed (or `auto_confirm_days` after carrier delivery) → auto-release.
- **B2B**: release per milestone; the final 10–20% hold is released after acceptance (`accepted_at`) or auto-accept.
- **G2B/G2G**: escrow disabled by default; delivery is acknowledged with a Goods Received Note (GRN) and payment is a treasury transfer recorded as a `trade_documents` row + `payment_status = paid_external`.

### 4.4 Commission

```
settlement_amount = round(total * fx_rate)
commission_amount = intdiv(settlement_amount * commission_bps, 10000)
seller_amount     = release_amount - commission_on_release
```

`commission_on_release` is computed proportionally for partial releases so rounding never creates or destroys a unit: the last release absorbs the remainder.

Commission is charged on goods value (subtotal − discounts), not on shipping/insurance/inspection fees that pass through at cost. Government modes default to 0 bps but remain configurable per agency (`trade_organizations.commission_bps_override`).

### 4.5 Approval policy

An order requires internal approval (`status = pending_approval`) when any of:

- buyer org policy `require_order_approval = true`,
- G2B/G2G mode (always),
- amount ≥ `trade.approval_threshold` (config; per-currency map).

Approval must come from a different user than the creator (`approver` or `owner` role). Government orders require **two** approvals when amount ≥ `trade.gov_dual_approval_threshold` (procurement officer + approver). Approvals are stored in `trade_audit_events` with actor, role and IP.

---

## 5. B2B Trade Assurance flow

1. **Supplier onboarding** — org created, KYB submitted, admin verifies, supplier profile and products published.
2. **Discovery** — buyer searches catalog or posts an RFQ (public or invited).
3. **Quotation** — supplier sends quote (price, incoterm, lead time, validity, payment terms). Either side can revise; revision creates a new quote row (`supersedes_quote_id`) so history is intact.
4. **Acceptance** — buyer accepts a quote in one transaction: lock RFQ, reject other quotes, mark quote `accepted`, create contract draft + order, open conversation.
5. **Contract** — both parties sign (typed name + OTP/step-up auth; hash stored). Optional for below-threshold B2B, mandatory for G2B/G2G and orders above `trade.contract_threshold`.
6. **Funding** — buyer funds the deposit or full amount into escrow. Wallet, gateway or manual bank transfer (receipt + finance approval).
7. **Production** — supplier updates milestones (`deposit`, `production`, `inspection`, `shipping`).
8. **Inspection** — optional third-party inspection; report uploaded; buyer approves or disputes.
9. **Shipment** — supplier books carrier, uploads B/L/AWB, sets ETD/ETA; buyer tracks.
10. **Delivery & acceptance** — carrier marks delivered; buyer inspects and accepts (or auto-accept after `trade.auto_accept_days`).
11. **Release** — escrow releases final amount; commission is moved to platform revenue; invoice/receipt generated.
12. **Review** — both parties rate quality, communication, shipping, service.

Every step emits a notification with a deep link and a realtime event.

---

## 6. B2C flow

- Product detail → quantity (tier pricing applies) → checkout sheet.
- Buyer can be an individual; seller must be a verified company (`company` org or `Vendor`-backed org).
- Payment: wallet or gateway; manual transfer with receipt is allowed above config threshold only.
- Escrow is optional (`trade.b2c.escrow`), default **on** with auto-release after delivery + `auto_confirm_days`.
- Shipping: reuse the shop carrier model where possible; trade shipments row is created for tracking.
- Returns/refunds: a B2C dispute is auto-escalated to a return request with the same `trade_disputes` table (`reason_code = not_as_described | damaged`).

---

## 7. G2B procurement flow

1. **Agency setup** — admin provisions `government` org, agency code, approver list, thresholds.
2. **Tender drafting** — procurement officer creates tender + lots + eligibility + bid-bond rules.
3. **Publication** — approver signs off; tender becomes public; audit row `tender.published`.
4. **Clarifications** — suppliers ask questions; answers are published to all bidders.
5. **Bidding** — suppliers submit sealed bids before `submission_deadline_at`; bids can be withdrawn (with reason) before deadline.
6. **Opening** — at `opening_at` (or manual by officer ≥ opening time), bids are unsealed; audit row `tender.opened` with bid hash list.
7. **Evaluation** — committee members score technical/financial criteria; system computes weighted total; conflicts of interest declared.
8. **Award** — approver awards to the highest-scoring compliant bid; contract + draft purchase order created atomically; audit row `tender.awarded`.
9. **Contract & PO** — both parties sign; PO follows the B2B order lifecycle with `mode = g2b` and escrow off.
10. **Delivery** — GRN uploaded by the agency; payment executed by treasury outside the platform; finance records the transfer reference, amount and date.
11. **Close** — contract completed; audit report export available.

Failure paths: no compliant bid → `failed` with reason; cancellation → `cancelled` with reason and bidder notifications.

---

## 8. G2G flow

- A framework agreement (`trade_g2g_agreements`) is created between two government orgs, with a ceiling, validity and price schedule.
- Draw-down orders reference the agreement, consume `ceiling_amount`, and cannot exceed the remaining balance (checked under `lockForUpdate`).
- No platform commission and no escrow; every order needs both agencies' approvals.
- Documents: agreement, release order, delivery note, GRN, treasury payment advice.
- Amendment creates a new agreement version; the previous one is `superseded` (status `terminated` + link) so history is auditable.

---

## 9. Documents, logistics and inspection

### 9.1 Document store

All files are private-disk objects with:

- `checksum_sha256`, `mime`, `size_bytes`
- `visibility`: `parties | buyer | seller | committee | admin`
- signed, expiring URLs only; no public bucket
- immutability flag on signed contracts and government awards (new versions, never overwrite)

Document types: `proforma_invoice`, `commercial_invoice`, `packing_list`, `bill_of_lading`, `air_waybill`, `certificate_of_origin`, `inspection_report`, `test_report`, `contract`, `bid_bond`, `award_letter`, `grn`, `payment_advice`, `receipt`, `other`.

### 9.2 Shipment

- Modes: `sea`, `air`, `land`, `rail`, `courier`.
- Fields: carrier, booking no., container no., port of loading/discharge, ETD/ETA, actual dates, status, exception note.
- Multiple partial shipments per order are allowed (`trade_shipments` is 1:N).
- Carrier webhook (or admin update) transitions shipment → order status when every line is shipped/delivered.

### 9.3 Inspection

Optional `inspection` milestone with provider, scope, result (`pass | fail | conditional`) and report document. A failed inspection forces the order into `disputed` unless the buyer waives it.

---

## 10. Chat, notifications and realtime

### 10.1 Chat

- One conversation per RFQ, order, tender clarification thread; participants are org members with the matching role, added/removed with membership.
- Special message cards (existing `SpecialMessageService` pattern):
  - `trade_quote` → quote card (price, incoterm, validity, Accept / Counter)
  - `trade_order` → order card (status, total, escrow, next action)
  - `trade_bid` → sealed bid confirmation (amounts hidden until opening)
  - `trade_contract` → contract card (sign / view)
- Card payloads carry the canonical id; clients always re-fetch the row for fresh state.

### 10.2 Notifications

New types and `target.screen` values (extend `NotificationTarget`):

| Type prefix | Screen | Params |
|---|---|---|
| `trade.rfq_*` | `trade_rfq` | `rfq_id`, `status` |
| `trade.quote_*` | `trade_quote` | `quote_id`, `rfq_id`, `status` |
| `trade.order_*` | `trade_order` | `order_id`, `status` |
| `trade.escrow_*` | `trade_order` | `order_id`, `escrow_status` |
| `trade.tender_*` | `trade_tender` | `tender_id`, `bid_id`, `status` |
| `trade.dispute_*` | `trade_dispute` | `dispute_id`, `order_id`, `status` |
| `trade.verification_*` | `trade_verification` | `organization_id`, `status` |
| `trade.contract_*` | `trade_contract` | `contract_id`, `order_id`, `status` |

### 10.3 Realtime

Broadcast on private channels: `organization.{id}`, `trade.order.{id}`, `trade.rfq.{id}`, `trade.tender.{id}`. Events: `TradeRfqUpdated`, `TradeQuoteUpdated`, `TradeOrderUpdated`, `TradeEscrowUpdated`, `TradeTenderUpdated`, `TradeDisputeUpdated`, `TradeVerificationUpdated`. Payloads carry status + version only; clients refetch.

---

## 11. Admin and moderation

| Queue | Capabilities |
|---|---|
| Verification | review KYB documents, approve/reject, set tier, suspend org, expire |
| Catalog | feature/pause products, category management, duplicate flags |
| Escrow | ledger view per order, reconcile clearing, manual release/refund with reason, freeze |
| Disputes | evidence review, propose settlement, resolve release/refund/split, SLA timers |
| Tenders | oversight read-only, force-close, audit export; committee composition is agency-managed |
| Reviews | hide abusive reviews, reply moderation |
| Reports | GMV by mode/currency, commission, take rate, escrow float, tender cycle time, dispute rate |

Every admin action writes `trade_audit_events` with actor, before/after status and reason. Destructive delete is not offered for anything financial.

---

## 12. Security and compliance

- **Authorization** — policies check org membership + role + mode; no endpoint trusts a client-supplied org id.
- **Sealed bids** — bids are encrypted at rest? No: rows exist but API scopes exclude amount fields until `opened_at`; committee-only scoring after opening; all access logged.
- **Step-up auth** — signing a contract, releasing escrow and approving a government award require a recent password/OTP confirmation.
- **Idempotency** — every money-moving POST accepts `Idempotency-Key`; responses are replayed for 24 h.
- **Concurrency** — transitions lock order/hold rows (`lockForUpdate`), unique indexes back-stop races.
- **Audit** — hash chain (`previous_hash`, `hash`), append-only; daily anchor row; export CSV/PDF for audits.
- **Data retention** — financial and government documents 10 years; chat 2 years; PII deletion honors user deletion by anonymizing, never by removing financial references.
- **Sanctions/AML hooks** — org country + verification fields are exposed for a future screening integration; no external calls in phase 1.

---

## 13. Non-functional targets

| Concern | Target |
|---|---|
| API latency (p95) | catalog search < 300 ms; order/RFQ reads < 250 ms |
| Search | DB indexes for phase 1; OpenSearch adapter behind a service if catalog > 100k SKUs |
| Files | 25 MB per document; virus scan hook on upload |
| Availability | money paths transactional; retries safe via idempotency |
| Observability | structured logs with `order_number` / `rfq_id`, audit metrics, escrow reconciliation alert |
| Localization | API returns codes; Burmese/English strings resolved by clients; documents store their own language |

---

## 14. Rollout phases

### Phase 1 — Identity, catalog, RFQ, quotes (foundation)

- Migration for orgs, members, verifications, supplier profiles, products, tiers, RFQs, items, invites, quotes, quote items, audit events.
- Services: `OrganizationService`, `VerificationService`, `CatalogService`, `RfqService`, `QuoteService`.
- APIs: orgs, verification, products, RFQs, quotes; chat cards; notifications.
- Admin: verification queue, catalog moderation.
- Acceptance: verified supplier publishes tiered product; buyer posts RFQ; supplier quotes; buyer accepts; order draft is created exactly once; tests cover races and permissions.

### Phase 2 — Orders, escrow, logistics, disputes (money)

- Migration for orders, items, milestones, escrow holds/entries, shipments, documents, contracts, disputes, reviews.
- `OrderService`, `EscrowService`, `ShipmentService`, `ContractService`, `DisputeService`, `ReviewService`.
- Wallet reasons + `trade_clearing` account + reconciliation command.
- Admin: escrow console, dispute arbitration.
- Acceptance: wallet/gateway/manual funding; partial release with proportional commission; dispute freezes and split resolution; refund returns funds; ledger reconciles; full test suite green.

### Phase 3 — G2B tenders and G2G agreements

- Migration for tenders, lots, bids, bid items, evaluations, clarifications, G2G agreements.
- `TenderService`, `BidService`, `EvaluationService`, `G2gAgreementService`, government approval policy.
- Audit hash chain, GRN + treasury payment recording, reports/export.
- Admin/agency: tender oversight, audit export.
- Acceptance: sealed bids hidden until opening; committee scoring; award produces one contract + one PO; dual approval enforced; audit chain verifies.

### Phase 4 — Scale and polish

- `TradeSearchService` + `TradeRecommendationService`, `SampleService`, `InspectionService`, `RiskService` + `SanctionsService`, `FxService`, `ESignatureService`; admin Risk/Sanctions/Quality/FX consoles. Samples and inspections stay informational and never post to the wallet.

### Phase 5 — Analytics and reporting

- `TradeAnalyticsService` computes windowed cohort funnels (RFQ → quote → order), per-currency GMV and commission, daily series and top counterparties; `GET /trade/analytics` is organization-scoped and the admin Analytics tab exports orders as CSV.
- Admin: analytics console with date window, charts and conversion bars; exports are audited.

### Phase 6 — Supplier directory and business verification

- Supplier directory adds certification/incoterm/rating/product filters and sort modes; supplier cards expose verification expiry, renewal-due and buyer-visible profile completeness.
- `VerificationService::sweep()` powers `trade:expire-verifications`: idempotent pre-expiry reminders (audit-backed cooldown), approval downgrade to `expired`, pending renewals preserved, member notifications on each transition.
- Admin verifications console surfaces expiring/expired counts, an expiring panel and a manual sweep action; every state change stays on the existing audit hash chain.

Each phase ships behind config flags (`trade.enabled_modes`) so B2C/B2B can launch before government features are certified.

---

## 15. Testing strategy

- **Unit** — commission math incl. rounding on partial releases, FX conversion, tier pricing, state transition guards, permission matrix.
- **Feature** — every endpoint happy path + forbidden role + invalid transition + idempotent replay.
- **Race** — concurrent quote acceptance, concurrent funding, concurrent release; assert unique constraints hold.
- **Ledger** — clearing nets to zero per closed order (wallet-funded), gateway float reconciliation fixture.
- **Government** — sealed bid leakage tests (supplier cannot see amounts/count), audit hash-chain verification, dual approval.
- **Regression** — existing `TradeTest`, `AdminTradeTest`, full suite, admin smoke.

---

## 16. Configuration knobs (`config/atutu.php` → `trades`)

```php
'trades' => [
    'currency' => env('ATUTU_CURRENCY', 'ATT'),
    'enabled_modes' => ['b2c', 'b2b'],          // g2b/g2g added per rollout
    'list_limit' => 30,                          // existing
    'default_expiry_days' => 30,                 // existing
    'max_expiry_days' => 180,                    // existing

    'commission_bps' => 300,                     // B2B 3%
    'b2c_commission_bps' => 500,                 // B2C 5%
    'gov_commission_bps' => 0,
    'commission_credit_limit' => 0,              // no negative commission debt in v2

    'contract_threshold' => 5_000_000,           // ATT: contract required above
    'approval_threshold' => 10_000_000,
    'gov_dual_approval_threshold' => 50_000_000,

    'escrow' => [
        'b2c' => true,
        'b2b' => true,
        'auto_confirm_days' => 7,
        'auto_accept_days' => 14,
        'auto_release_days' => 3,
        'max_hold_days' => 180,
    ],

    'rfq' => [
        'max_items' => 20,
        'max_invites' => 20,
        'quote_validity_days' => 14,
        'ttl_days' => 30,
    ],

    'tender' => [
        'min_bidding_days' => 7,
        'opening_grace_minutes' => 30,
        'max_lots' => 50,
        'bid_bond_required_above' => 100_000_000,
        'evaluation_methods' => ['lowest_price', 'weighted_score'],
    ],

    'g2g' => [
        'require_dual_approval' => true,
        'max_agreement_years' => 5,
    ],

    'documents' => [
        'max_size_mb' => 25,
        'allowed_mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'docx'],
    ],
],
```

---

## 17. Open decisions before phase 2 coding

1. **Commission rates** — defaults above are placeholders; confirm B2B/B2C take rate and whether government agencies get an override.
2. **Payment channels** — confirm gateway support for escrow holds (authorize/capture) vs. collecting into a merchant account and releasing manually. Manual bank transfer with finance approval is the fallback for all modes.
3. **E-signature validity** — typed name + OTP audit is the phase-2 baseline; confirm whether a licensed e-signature provider is required for government contracts.
4. **Treasury integration** — G2B/G2G payments are recorded as external advice in phase 3; confirm if an actual treasury API is in scope later.
5. **Escrow licensing** — holding buyer funds may require a payment/escrow license; confirm legal position before enabling wallet-funded B2B escrow in production.
6. **Currency** — phase 1–2 settle in ATT; confirm which foreign currencies must be supported for import/export orders and who provides FX rates.
