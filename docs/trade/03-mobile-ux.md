# Atutu Trade v2 — Mobile UX & Screen Specification

**Status:** design specification, ready to implement.
**Companion files:** [architecture](00-architecture.md) · [schema](01-schema.sql) · [API + state machines](02-api-state-machine.md) · [index](README.md)

This document describes the mobile experience for the four trade modes. It assumes the existing Atutu app shell, design tokens, chat, wallet, notification and profile screens. Trade introduces no new visual language: it reuses existing cards, chips, bottom sheets and form controls.

---

## 1. UX principles

1. **One app, three workspaces.** A user can buy, sell and (if provisioned) run an agency from the same account. The workspace switcher makes the current mode explicit at all times.
2. **Verification is visible, not a surprise.** Anything that needs a verified organization shows the badge and the exact missing requirement before the user invests effort.
3. **Money is never ambiguous.** Every amount shows currency, whether it is held in escrow, and what happens next. Escrow is drawn as a meter, not a status word.
4. **One next action per screen.** Order, RFQ and tender screens end with a single primary button that matches the state machine.
5. **Government screens feel like a ledger.** Tenders, awards, approvals and audit trails use the same layout as transactions: immutable rows, timestamps, actor names, reasons.
6. **Chat is the negotiation surface.** Quote, order and contract cards live in the conversation; users do not hunt through menus to negotiate.
7. **Burmese first, English available.** All labels below show English with Burmese in parentheses where space allows; both are localized client-side.

---

## 2. Navigation

### 2.1 Bottom navigation (existing shell)

```
[ Home ]  [ Chat ]  [ + ]  [ Trade ]  [ Profile ]
```

Trade replaces/adds one bottom tab. Inside Trade:

```
Trade
 ├── Home (ပင်မ)
 ├── Discover (ရှာဖွေ)
 ├── RFQ (ဈေးနှုန်းတောင်းခံ)
 ├── Orders (အော်ဒါ)
 └── Workspace (လုပ်ငန်း)
```

Workspace content adapts to the active mode:

| Mode | Workspace tabs |
|---|---|
| Buying | Saved suppliers, RFQ drafts, payments, reviews |
| Selling | Seller center (products, RFQ inbox, quotes, orders, finance, analytics) |
| Agency | Tenders, awards, agreements, approvals, audit |

### 2.2 Mode switcher

A segmented control at the top of **Workspace** and a compact pill in the Trade header:

```
[ Buying ] [ Selling ] [ Agency ]
```

- `Selling` appears only when the user belongs to an org that is a supplier.
- `Agency` appears only for members of a `government` organization.
- Switching persists for the session; notifications open the correct mode automatically.

### 2.3 Organization switcher

Below the header when the user belongs to more than one org:

```
Mandalay Rice Export  ▾   [Verified]
```

Bottom sheet lists memberships with role + verification badge. Selecting one re-scopes Discover/Orders and sets `X-Organization-Id`.

---

## 3. Shared components

| Component | Usage |
|---|---|
`OrgBadge` | org name, tier badge (Verified / Gold / Government), role chip
`VerificationBanner` | amber banner when org is `unverified`/`pending`; explains what is locked and CTA to submit
`StatusChip` | color + label per state (see §9)
`MoneyText` | integer amount + currency; shows `≈ ATT` settlement line when order currency ≠ ATT
`TierTable` | MOQ ladder with "selected tier" highlight
`QuoteCard` | price, incoterm, lead time, validity, Accept / Counter / Reject (role-aware)
`OrderTimeline` | vertical steps with actor, timestamp and status; milestones inline
`EscrowMeter` | funded / released / refunded / commission segments + next release date
`DocumentRow` | type icon, title, size, checksum status, tap to preview
`ShipmentTracker` | carrier, route (POL → POD), ETD/ETA, exception state
`SealedBidCard` | lock icon, "opened on ..." countdown; amounts replaced by `••••`
`AuditRow` | action, actor, role, timestamp, reason; monospaced hash for auditors
`ChatCard` | special message card that opens the canonical RFQ/quote/order/contract
`EmptyState` | illustration, one sentence, one CTA
`ApprovalSheet` | shows amount, threshold policy, required approvers, step-up auth

---

## 4. Buyer journeys

### 4.1 First-time individual buyer (B2C)

1. Open **Trade → Home**. Verification banner is absent for individuals; seller cards show "Verified seller".
2. Search or tap a category.
3. Product detail → quantity stepper respects MOQ and tier breaks.
4. **Buy now** → checkout sheet:
   - delivery address
   - delivery method + fee
   - wallet / payment method
   - escrow note: "Your payment is held until you confirm delivery."
5. Pay → order detail with escrow meter and tracking.
6. Delivery confirmed → **Accept** → escrow releases → review prompt.

### 4.2 Business buyer (B2B)

1. First visit to **Selling/Buying** asks: "Trade as an individual or a company?" Choose company → org creation wizard.
2. Org form: legal name, country, registration no., tax ID, contact. Submit → verification pending.
3. Verified org unlocks RFQ, quoting, escrow and contracts.
4. Discover → filters (verified only, country, MOQ, incoterm, lead time).
5. Product detail → **Request quotation** (prefills an RFQ line) or **Chat with supplier**.
6. RFQ wizard:
   - Step 1: items (name, quantity, unit, specs) — up to 20.
   - Step 2: terms (destination, incoterm, target price, certifications, sample required, deadline).
   - Step 3: suppliers (public board or invite up to 20 verified suppliers).
   - Step 4: review + publish.
7. RFQ detail → quote comparison table (price, incoterm, lead time, validity, supplier rating).
8. Open a quote → **Accept** or **Counter** in chat.
9. Accept → confirmation sheet shows total, commission-free buyer price, contract requirement (if above threshold).
10. Sign contract (typed name + OTP) → **Fund escrow**.
11. Order detail → milestones, shipment, documents, escrow meter.
12. Delivery → **Accept** → release → review.

### 4.3 RFQ and quote screens

**RFQ list** (buyer): tabs `Draft / Open / Awarded / Closed`. Each row: title, items count, deadline countdown, quote count (buyer only), status chip.

**RFQ detail** (buyer):

```
5,000 bags Emata rice for Yangon distribution
[Open]  deadline in 6d 4h
Items: 5,000 bag · Emata rice 25 kg
Terms: CIF Yangon · verified suppliers only
[ 12 quotes ]  [ Invite supplier ]
```

Quote list sorted by total, with "best price" and "fastest lead" tags. Supplier identities are visible; losing quotes are never shown to other suppliers.

**Quote detail** (buyer): line items, subtotal, shipping, total, incoterm, validity countdown, payment terms, supplier card with rating, buttons:

- **Accept quote** (primary)
- **Counter offer** (opens chat with a prefilled counter card)
- **Reject** (secondary, reason)

Accepting is irreversible after the sheet confirmation; show "This will lock the RFQ and reject other quotes."

**Quote composer** (supplier): line-by-line price entry, auto-calculated totals (read-only), incoterm picker, lead time, validity, payment terms template, sample toggle. Bottom bar shows total and **Send quote**.

### 4.4 Checkout and escrow

**Checkout sheet** for B2C/B2B direct order:

```
Order summary
Subtotal            12,500,000 A
Shipping               350,000 A
Total               12,850,000 A
[✓] Trade Assurance: funds held until delivery
Payment: [Wallet 24,500,000 A] [KPay] [Bank transfer]
[ Pay 12,850,000 A ]
```

- Wallet balance is fetched before render; insufficient balance opens the top-up sheet without losing the order.
- Manual transfer shows bank details, receipt upload, and "Awaiting finance approval" state.
- For orders above `contract_threshold`, checkout is blocked until the contract is signed; show a contract card instead of the pay button.

**Escrow sheet**:

```
Escrow held        100,950,000 A
Released                     0 A
Refunded                     0 A
Next release: 70% on shipment (20 Nov)
[ View ledger ]  [ Open dispute ]
```

The ledger lists every `trade_escrow_entries` row with timestamp and reason.

### 4.5 Order detail (buyer)

Sections, top to bottom:

1. Header: order number, status chip, supplier org badge, chat button.
2. Escrow meter + next action card.
3. Timeline (placed → approved → funded → processing → shipped → delivered → accepted → completed).
4. Milestones with due dates and evidence.
5. Shipment tracker + documents.
6. Contract summary (view/sign).
7. Items and totals (with commission-free buyer note).
8. Dispute / cancel actions in overflow.

Primary button by state:

| Status | Buyer CTA |
|---|---|
`pending_approval` | "Waiting for approval" (disabled) |
`pending_payment` | **Fund escrow** |
`processing` / `ready_to_ship` | **Chat with supplier** |
`shipped` | **Track shipment** |
`delivered` | **Inspect & accept** (secondary: **Open dispute**) |
`accepted` | "Releasing funds…" → **Leave review** |
`disputed` | **View dispute** |
`completed` | **Leave review** / **Order again** |

### 4.6 Dispute center

**Open dispute** wizard:

1. Reason (quality, quantity, late delivery, damage, not as described, payment, other).
2. Description + claimed amount.
3. Evidence upload (photos/documents).
4. Review: "This freezes 100,950,000 A in escrow until resolution."

**Dispute detail**: status, SLA countdown, evidence timeline, counterparty responses, resolution card (refund/release/split) when closed. Chat is available but the dispute thread is the source of truth.

### 4.7 Reviews

After `completed`, a bottom sheet asks for:

- overall stars
- quality / communication / shipping / service stars
- optional text + photos

Supplier can reply once; reviews are public on the storefront.

---

## 5. Supplier journeys

### 5.1 Onboarding

1. **Trade → Workspace → Selling** → "Become a supplier".
2. Company org wizard (if no org) → verification upload:
   - business registration
   - tax certificate
   - trade license
   - factory/warehouse photos (optional)
3. Supplier profile: business type, year established, employees, factory area, main markets, certifications, port, incoterms accepted, payment terms, lead time, sample availability, OEM/ODM.
4. Admin review (1–2 business days). Status screen shows each document with `pending/approved/rejected` and reviewer note.
5. Verified → product publishing unlocked.

### 5.2 Seller center

Tabs: `Overview / Products / RFQs / Quotes / Orders / Finance / Analytics`.

**Overview** cards:

- verification + tier
- open RFQs matching categories
- unread quote requests
- orders needing action (confirm, ship, milestone)
- escrow awaiting release (with expected release date)
- response rate / rating

**Products**:

- list with status chips, views, MOQ, price range.
- product editor sections: basics, pricing tiers, trade terms, attributes, media, certifications, sample.
- publishing checklist modal: verified org, ≥1 tier, price, lead time, incoterm accepted.

**RFQ inbox**:

- matched public RFQs and direct invites.
- row: title, quantity, destination, deadline, buyer verification badge.
- **Quote** CTA opens the composer; **Decline invite** removes it from the inbox.

**Fulfillment**:

- order → **Start production** → milestone checklist.
- **Upload evidence** per milestone (photos, inspection report).
- **Ready to ship** → shipment form (carrier, mode, booking, container, POL/POD, ETD/ETA, documents).

**Finance**:

- escrow held, released, commission, net payout.
- per-order breakdown: gross, commission bps, net.
- payout method (wallet/bank) + payout history.
- reconciliation note for gateway/manual orders.

**Analytics**:

- views → RFQs → quotes → orders funnel.
- response time, win rate, average order value, repeat buyers.
- category ranking and rating trend.

### 5.3 Government supplier bidding

A supplier with a `government_supplier` capability or simply a verified company can browse tenders:

- **Tender detail** → lots, eligibility, deadlines, bid bond, clarification thread.
- **Bid composer**: price per lot, lead time, validity, specs, bond proof upload.
- Bid is `draft` until **Submit sealed bid**; after submission the card shows a lock and the submission timestamp.
- Before deadline: **Withdraw** with reason. After opening: read-only result.

---

## 6. Government (agency) journeys

### 6.1 Agency workspace

Tabs: `Overview / Tenders / Awards / Agreements / Approvals / Audit`.

- **Overview**: active tenders, bids received, awards pending signature, orders awaiting GRN, payment advices pending, alerts (deadline, SLA).
- **Tenders**: drafts, published, closed, evaluating, awarded.
- **Approvals**: orders and awards requiring the user's approval, with amount and policy reason.
- **Audit**: filterable immutable log with chain verification status.

### 6.2 Tender builder

Wizard:

1. **Basics** — title, category, method (open/limited/direct), budget, currency, description.
2. **Lots** — lot no., title, quantity, unit, budget, specs, delivery date.
3. **Rules** — eligibility, bid bond, evaluation method and weights (must total 100), submission/opening/evaluation deadlines.
4. **Documents** — tender notice, terms, technical specs.
5. **Review** — publish requires a second approver; the screen shows "You will not be able to edit after publication."

### 6.3 Bid opening and evaluation

**Opening screen** (procurement officer):

```
Opening at 11 Dec 2026, 10:00
Bids: 7 submitted (sealed)
[ Open bids ]  (enabled at opening time)
```

After opening: bid table with supplier, total, lot prices, bond status, technical score input (committee only). Amounts are never shown before this action.

**Evaluation screen** (committee member):

- per bid: technical criteria sliders/inputs, auto financial score, weighted total.
- conflict-of-interest declaration checkbox (required before submit).
- "Submit score" locks the member's evaluation; admin can reopen with reason.

**Award screen** (approver):

- ranked bids with compliance flags.
- award note + confirmation.
- summary: contract value, PO amount, approval chain.
- **Award** creates contract + PO and notifies bidders.

### 6.4 Delivery and payment

- Order detail → **Upload GRN** (quantity received, condition, photos).
- **Record payment** sheet: treasury reference, amount, date, payment advice document.
- Ledger-style timeline: award → contract → PO → delivery → GRN → payment advice → closed.

### 6.5 G2G agreements

- **Agreements** list: counterparty agency, ceiling, consumed, remaining, validity.
- **Create agreement** wizard: counterparty, title, ceiling, validity, price schedule, contract.
- **Draw-down order**: items, delivery address, release order reference. Blocked when remaining < total, with a clear message and a link to amend the agreement.
- Both agencies approve; the agreement detail shows both signatures and every draw-down.

---

## 7. Admin journeys (web panel primarily; mobile read-only)

- **Verification queue**: documents side-by-side, approve/reject with note, set tier.
- **Escrow console**: per-order hold, entries, gateway/bank reconciliation status, manual release/refund with reason + step-up.
- **Dispute queue**: SLA clock, evidence, propose split, resolve.
- **Tender oversight**: all agencies, deadlines, awards, audit export.
- **Catalog moderation**: feature/pause/archive, duplicate detection.
- **Reports**: GMV, commission, take rate, escrow float, dispute rate, tender cycle time.

Admin actions always show a confirmation sheet with the amount/status change and a required reason.

---

## 8. Screen inventory

| # | Screen (route) | Mode | Key components | Empty / error states |
|---|---|---|---|---|
1 | `TradeHome` | all | search bar, category grid, verified suppliers, RFQ board, active order card | "No trade yet" + browse CTA |
2 | `TradeSearch` | all | filters sheet, result list, saved searches | no results + clear filters |
3 | `SupplierStorefront` | all | org badge, profile, product grid, ratings, chat | unverified supplier notice |
4 | `ProductDetail` | all | gallery, tier table, MOQ stepper, supplier card, RFQ/buy CTAs | out of stock / paused |
5 | `OrgOnboarding` | all | 4-step wizard, document upload | validation inline |
6 | `VerificationStatus` | all | document list, status timeline, reviewer note | rejected → resubmit |
7 | `RfqWizard` | buyer | 4 steps, item editor, supplier picker | save draft / discard |
8 | `RfqDetail` | buyer/supplier | header, terms, quotes, invite/quote CTA | expired / closed banner |
9 | `QuoteComparison` | buyer | sortable table, tags | <2 quotes → single card |
10 | `QuoteComposer` | supplier | line prices, totals, terms | expired RFQ blocked |
11 | `QuoteDetail` | both | line items, validity, actions | expired / withdrawn |
12 | `CheckoutSheet` | buyer | address, delivery, payment, escrow note | contract required |
13 | `EscrowSheet` | both | meter, ledger, dispute CTA | frozen banner |
14 | `OrderList` | both | tabs by status, role-aware rows | empty + CTA |
15 | `OrderDetail` | both | timeline, milestones, shipment, docs | cancelled/refunded summary |
16 | `ShipmentTracking` | both | route, ETD/ETA, events, docs | no shipment yet |
17 | `ContractView` | both | sections, signatures, sign CTA | pending other party |
18 | `DisputeWizard` | both | reason, amount, evidence | open dispute exists |
19 | `DisputeDetail` | both/admin | timeline, evidence, resolution | closed summary |
20 | `ReviewCompose` | both | star dimensions, text, media | already reviewed |
21 | `SellerDashboard` | seller | KPI cards, action list | onboarding CTA |
22 | `SellerProducts` | seller | list, filters, bulk pause | no products |
23 | `ProductEditor` | seller | form sections, tier editor, media | publish checklist |
24 | `SellerRfqInbox` | seller | matched/invited tabs | no matches |
25 | `SellerFulfillment` | seller | milestones, evidence, shipment form | not funded |
26 | `SellerFinance` | seller | escrow, releases, commission, payouts | no settlements |
27 | `AgencyDashboard` | agency | tenders, approvals, alerts | agency not provisioned |
28 | `TenderList` | public/agency | status tabs, deadline countdown | no tenders |
29 | `TenderDetail` | public/agency | lots, rules, Q&A, bid CTA | cancelled/failed |
30 | `TenderBuilder` | agency | 5-step wizard | validation |
31 | `BidComposer` | supplier | lot prices, bond upload, submit | deadline passed |
32 | `BidOpening` | agency | sealed count, open action, audit | before opening time |
33 | `TenderEvaluation` | committee | score inputs, conflict declaration | not a committee member |
34 | `TenderAward` | approver | ranking, award confirmation | no compliant bid |
35 | `AgreementList` | agency | ceiling/consumed bars | none |
36 | `AgreementDetail` | agency | terms, draw-downs, approvals | ceiling exhausted |
37 | `DeliveryReceipt` | agency | GRN form, photos, payment advice | order not delivered |
38 | `AuditLog` | agency/admin | filter, rows, chain status | no events |
39 | `AdminVerificationQueue` | admin | document viewer, approve/reject | queue empty |
40 | `AdminEscrowConsole` | admin | hold, entries, reconcile, actions | mismatch alert |
41 | `AdminDisputeQueue` | admin | SLA, evidence, resolve | queue empty |

---

## 9. Status → UI mapping

### 9.1 Order

| Status | Chip | Buyer sees | Seller sees |
|---|---|---|---|
`pending_approval` | amber "Awaiting approval" | waiting card, cancel in overflow | waiting card |
`pending_payment` | amber "Payment due" | **Fund escrow** | "Waiting for buyer" |
`funded` | blue "Funded" | "Supplier preparing" | **Start processing** |
`processing` | blue "In production" | progress + chat | milestone checklist |
`ready_to_ship` | blue "Ready to ship" | expected ship date | **Create shipment** |
`shipped` | indigo "In transit" | **Track shipment** | tracking detail |
`delivered` | teal "Delivered" | **Inspect & accept** | "Waiting for acceptance" |
`accepted` | teal "Accepted" | "Releasing funds" | "Funds releasing" |
`completed` | green "Completed" | **Leave review** | **View payout** |
`disputed` | red "Disputed" | **View dispute** | **View dispute** |
`cancelled` | gray "Cancelled" | reason + reorder | reason |
`refunded` | gray "Refunded" | refund ledger | reason |

### 9.2 Other

| Entity | States | Chip colors |
|---|---|---|
Verification | unverified/pending/verified/rejected/expired | gray/amber/green/red/amber |
Product | draft/active/paused/archived | gray/green/amber/gray |
RFQ | draft/open/quoting/awarded/closed/expired/cancelled | gray/blue/blue/green/gray/amber/gray |
Quote | draft/sent/revised/accepted/rejected/withdrawn/expired | gray/blue/blue/green/red/gray/amber |
Escrow | pending/funded/partially_released/released/refunded/frozen | gray/blue/blue/green/gray/red |
Tender | draft/published/closed/evaluating/awarded/failed/cancelled | gray/blue/gray/amber/green/red/gray |
Bid | draft/submitted/withdrawn/disqualified/shortlisted/won/lost | gray/blue/gray/red/amber/green/gray |
Contract | draft/pending_signature/active/amended/completed/terminated | gray/amber/green/blue/green/red |
Dispute | open/under_review/awaiting_*/resolved_*/closed/cancelled | red/amber/amber/green/gray/gray |

---

## 10. Edge states and rules

1. **Unverified org** — banner on every write action: "Verify your company to publish products, send quotes and fund orders." Read-only browse/chat remains available.
2. **Multiple orgs** — org switcher always visible; switching resets tabs and reloads data with the new header.
3. **Contract gate** — if `total ≥ contract_threshold`, checkout/funding shows the contract card instead of payment until both parties sign.
4. **Approval gate** — approval-required orders show who must approve and why (policy/threshold). The creator never sees an approve button.
5. **Sealed bids** — before opening, only the bidder sees their own amounts; the agency sees a count and lock. Attempting a hidden field in the UI is impossible because the API omits it.
6. **Escrow frozen** — red banner on order + escrow sheet; accept/auto-release disabled; dispute CTA promoted.
7. **Expired quote** — quote turns gray, actions disabled, CTA becomes "Request revised quote" (opens chat).
8. **Wallet shortfall** — inline sheet with required/balance/shortfall and top-up; the order is not lost.
9. **Manual transfer** — "Awaiting finance approval" state with receipt preview; no cancel button while pending.
10. **Offline** — catalog and order detail cached; drafts (RFQ/product) saved locally; money actions blocked with "Reconnect to pay".
11. **Document access** — if a document is not visible to the role, it is absent, not greyed out; government committee documents stay hidden until opening.
12. **Large amounts** — use grouping separators and full currency; never abbreviate on order/escrow screens (e.g. `100,950,000 A`, not `100.9M`).

---

## 11. Notification deep links

| Notification | Opens |
|---|---|
`trade.rfq_*` | `RfqDetail(rfq_id)` |
`trade.quote_*` | `QuoteDetail(quote_id)` with chat tab |
`trade.order_*`, `trade.escrow_*` | `OrderDetail(order_id)` |
`trade.contract_*` | `ContractView(contract_id)` |
`trade.dispute_*` | `DisputeDetail(dispute_id)` |
`trade.tender_*` | `TenderDetail(tender_id)` (+ `BidComposer` for suppliers) |
`trade.verification_*` | `VerificationStatus(org_id)` |
`trade.review_received` | `OrderDetail(order_id)` → reviews |

Fallback when the resource is no longer visible: open the corresponding list screen with an info toast ("This item is no longer available to your organization.").

---

## 12. Localization, accessibility and performance

- **Localization** — all strings in the existing translation layer; Burmese labels for primary actions (`တင်ဒါ`, `ဈေးနှုန်းတောင်းခံ`, `အော်ဒါ`, `ငွေရှင်းရန်`, `လက်ခံအတည်ပြု`). Numbers formatted with the app locale; currency code always visible.
- **Accessibility** — minimum 44×44 tap targets; escrow meter has a text equivalent; status chips are not color-only (icon + label); document viewer supports zoom and screen-reader descriptions.
- **Performance** — catalog list paginates at 20; images use the existing responsive loader; order detail prefetches escrow + timeline; sealed-bid screens never fetch hidden amounts.
- **Analytics events** — `trade_home_view`, `trade_search`, `product_view`, `rfq_started`, `rfq_published`, `quote_sent`, `quote_accepted`, `order_created`, `escrow_funded`, `shipment_created`, `order_accepted`, `dispute_opened`, `tender_view`, `bid_submitted`, `tender_awarded`, `agreement_order_created`.
- **Feature flags** — tabs and CTAs for `g2b`/`g2g` render only when `trade.enabled_modes` includes them; `b2c` escrow note hides when disabled.

---

## 13. Handoff checklist

- [ ] Screens wired to the endpoints in [02-api-state-machine.md](02-api-state-machine.md); every primary button maps to exactly one allowed transition.
- [ ] Status chips use the shared mapping (§9); no screen invents a label.
- [ ] Verification banner and contract/approval gates implemented before money flows.
- [ ] Sealed-bid UI verified against API omissions (amounts, bid counts, competitor identities).
- [ ] Wallet shortfall, manual-payment pending, escrow frozen, expired quote, dispute-open states covered.
- [ ] Deep links tested for every notification type, including fallback.
- [ ] Burmese/English strings reviewed; amounts never abbreviated on money screens.
- [ ] Analytics events fired once per user action (no duplicates on retry).
