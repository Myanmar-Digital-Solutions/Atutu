# Atutu Trade v2 — API Contract & State Machines

**Status:** design specification, ready to implement.
**Companion files:** [architecture](00-architecture.md) · [schema](01-schema.sql) · [mobile UX](03-mobile-ux.md) · [index](README.md)

---

## 1. Conventions

| Topic | Rule |
|---|---|
| Base path | `/api/v1/trade` (existing `/api/v1/trades` spot-board routes stay unchanged) |
| Auth | `auth:sanctum`; public catalog/tender reads are unauthenticated |
| Org context | `X-Organization-Id` header. Required when the user belongs to more than one organization; otherwise inferred. Server always re-checks membership + role |
| Content type | `application/json`; uploads use `multipart/form-data` |
| Success envelope | `{ "data": ..., "meta": {...} }` |
| Error envelope | `{ "message": "...", "code": "machine_code", "errors": {...} }` |
| Money | Integer in the currency's minor unit + `currency` + `currency_exponent`. Never floats. `settlement_amount` is ATT |
| Dates | ISO-8601 with offset, rendered Asia/Yangon |
| Pagination | Cursor: `?cursor=...&limit=25`; response `meta.next_cursor` |
| Idempotency | `Idempotency-Key` required on every POST that moves money or creates an order |
| State changes | Return the fresh resource; clients must not infer status transitions |
| Deletes | No hard delete on financial/government rows; use status/archive endpoints |

### 1.1 Money representation

```json
{
  "total": 12500000,
  "currency": "ATT",
  "currency_exponent": 0,
  "settlement_amount": 12500000,
  "settlement_currency": "ATT",
  "display": "12,500,000 A"
}
```

The server computes `display` for convenience; clients may reformat.

### 1.2 Organization resolution

A user may belong to several organizations (for example an exporter that buys and sells). Every org-scoped request resolves the acting org as:

1. `X-Organization-Id` header, if present → must match an `active` membership.
2. Else, the user's single `active` membership.
3. Else `422 organization_required` with the list of memberships.

Public reads ignore the header.

---

## 2. Authorization model

Permission checks run in this order:

1. **Authentication** — valid Sanctum token.
2. **Membership** — user has an `active` row in `trade_organization_members` for the acting org.
3. **Role capability** — role allows the action (matrix below).
4. **Resource ownership** — order/RFQ/quote belongs to the acting org on the correct side (buyer vs seller).
5. **Mode rule** — B2C/G2B/G2G-specific guards (e.g. government approval, escrow disabled).
6. **State guard** — transition allowed from current status.

### 2.1 Role matrix

| Capability | owner | admin | sales | procurement | finance | approver | viewer |
|---|---|---|---|---|---|---|---|
| Manage org profile | ✓ | ✓ | – | – | – | – | – |
| Submit verification | ✓ | ✓ | – | – | – | – | – |
| Manage members | ✓ | ✓ | – | – | – | – | – |
| Manage products | ✓ | ✓ | own | – | – | – | – |
| Create/publish RFQ | ✓ | ✓ | – | ✓ | – | – | – |
| Submit quote | ✓ | ✓ | ✓ | – | – | – | – |
| Accept quote / place order | ✓ | ✓ | – | ✓ | – | – | – |
| Approve order | ✓ | ✓ | – | – | – | ✓ | – |
| Fund escrow | ✓ | ✓ | – | – | ✓ | – | – |
| Fulfil / ship | ✓ | ✓ | ✓ | – | – | – | – |
| Create/sign contract | ✓ | ✓ | – | ✓ | – | ✓ | – |
| Open dispute | ✓ | ✓ | ✓ | ✓ | – | – | – |
| Review counterparty | ✓ | ✓ | ✓ | ✓ | – | – | – |
| Publish tender / award | ✓ | ✓* | – | ✓ | – | ✓ | – |
| Submit bid | ✓ | ✓ | ✓ | – | – | – | – |
| Score bids | committee_member capability (plus membership) | | | | | | |
| View audit log | owner / admin / auditor capability | | | | | | |

\* Agency admins can publish only if they also hold `procurement` or `approver` capability; the service checks the capability, not just the role.

Government capabilities live in `trade_organization_members.capabilities`:

```json
{ "committee_member": true, "auditor": false }
```

---

## 3. Endpoint catalogue

### 3.1 Organizations, members, verification

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/organizations` | user | list my memberships |
| POST | `/organizations` | user | create company/ngo org (government only via admin) |
| GET | `/organizations/{org}` | member | org profile |
| PATCH | `/organizations/{org}` | owner/admin | update profile |
| GET | `/organizations/{org}/members` | member | list members |
| POST | `/organizations/{org}/members` | owner/admin | invite by phone/email |
| PATCH | `/organizations/{org}/members/{member}` | owner/admin | change role/capabilities/status |
| DELETE | `/organizations/{org}/members/{member}` | owner/admin | remove member |
| POST | `/organizations/{org}/verifications` | owner/admin | submit KYB/identity documents |
| GET | `/organizations/{org}/verifications` | member | verification history |
| PUT | `/organizations/{org}/supplier-profile` | owner/admin | upsert supplier storefront profile |
| GET | `/suppliers` | public | supplier directory (filters: country, category, tier, verified) |
| GET | `/suppliers/{org}` | public | storefront: profile, products, ratings |

### 3.2 Products

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/products` | public | catalog search (q, category, channel, moq, price, country) |
| GET | `/products/{product}` | public | detail + tiers + supplier card |
| POST | `/products` | org seller | create draft |
| PATCH | `/products/{product}` | org seller | edit |
| PUT | `/products/{product}/tiers` | org seller | replace tier ladder atomically |
| POST | `/products/{product}/publish` | org seller | draft/paused → active (requires verified org + ≥1 tier) |
| POST | `/products/{product}/pause` | org seller | active → paused |
| POST | `/products/{product}/archive` | org seller | → archived |

### 3.3 RFQ and quotes

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/rfqs` | participant | buyer: my RFQs; supplier: invited/public matching |
| POST | `/rfqs` | buyer org | create draft with items |
| GET | `/rfqs/{rfq}` | buyer / invited supplier | detail (supplier quote visibility scoped) |
| PATCH | `/rfqs/{rfq}` | buyer org | edit while `draft` only |
| POST | `/rfqs/{rfq}/publish` | buyer org | draft → open; fan-out invites |
| POST | `/rfqs/{rfq}/invite` | buyer org | invite suppliers (idempotent by org) |
| POST | `/rfqs/{rfq}/close` | buyer org | close/cancel with reason |
| GET | `/rfqs/{rfq}/quotes` | buyer org / own supplier | buyer sees all; supplier sees own |
| POST | `/rfqs/{rfq}/quotes` | invited supplier | create quote |
| GET | `/quotes/{quote}` | buyer / owning supplier | quote detail |
| PATCH | `/quotes/{quote}` | owning supplier | revise sent quote (creates new version) |
| POST | `/quotes/{quote}/send` | owning supplier | draft/revised → sent |
| POST | `/quotes/{quote}/counter` | either party | new quote version from the other side |
| POST | `/quotes/{quote}/accept` | buyer org | atomic award → order (+ contract draft) |
| POST | `/quotes/{quote}/reject` | buyer org | reject with reason |
| POST | `/quotes/{quote}/withdraw` | owning supplier | withdraw before acceptance |

### 3.4 Orders, milestones, escrow

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/orders` | participant | role-aware list (buyer/seller/org), filters status/mode/date |
| GET | `/orders/{order}` | participant | detail |
| POST | `/orders` | buyer org | direct order from product (B2C/B2B) |
| POST | `/orders/{order}/approve` | approver (≠ creator) | pending_approval → pending_payment / processing |
| POST | `/orders/{order}/cancel` | buyer/seller per state | cancel with reason |
| POST | `/orders/{order}/fund` | buyer finance | fund escrow (wallet/gateway/manual) |
| POST | `/orders/{order}/milestones/{milestone}/complete` | seller | mark milestone complete with evidence |
| POST | `/orders/{order}/ship` | seller | create shipment + ready_to_ship → shipped |
| POST | `/orders/{order}/confirm-delivery` | buyer / carrier webhook | shipped → delivered |
| POST | `/orders/{order}/accept` | buyer | delivered → accepted; triggers final release |
| POST | `/orders/{order}/grn` | gov agency | upload GRN; delivery acknowledged |
| POST | `/orders/{order}/record-payment` | gov finance | record treasury transfer (paid_external) |
| GET | `/orders/{order}/timeline` | participant | status + audit timeline |
| GET | `/orders/{order}/escrow` | participant (finance view) | hold + entries |
| POST | `/orders/{order}/escrow/release` | admin or auto job | release milestone/final |
| POST | `/orders/{order}/escrow/freeze` | admin | freeze (dispute/SLA) |
| POST | `/orders/{order}/escrow/refund` | admin | refund buyer |
| GET | `/orders/{order}/documents` | participant | document list |
| POST | `/orders/{order}/documents` | participant | upload document |
| POST | `/documents/{document}/review` | counterparty/admin | approve/reject |

### 3.5 Contracts, shipments

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/contracts` | participant | list |
| GET | `/contracts/{contract}` | participant | detail + signatures |
| POST | `/contracts` | buyer/seller | create draft from quote/tender/order |
| POST | `/contracts/{contract}/sign` | each party | sign (step-up auth); both signatures → active |
| POST | `/contracts/{contract}/terminate` | both parties/admin | terminate with reason |
| POST | `/orders/{order}/shipments` | seller | add shipment (partial shipments allowed) |
| PATCH | `/shipments/{shipment}` | seller/admin | update booking/tracking/dates |
| POST | `/shipments/{shipment}/status` | carrier webhook/admin | booked/in_transit/arrived/customs/delivered/exception |

### 3.6 Disputes and reviews

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/disputes` | participant | my disputes / admin queue |
| GET | `/disputes/{dispute}` | participant/admin | detail + evidence |
| POST | `/orders/{order}/disputes` | buyer/seller | open dispute; freezes escrow |
| POST | `/disputes/{dispute}/evidence` | participant | add text/photo/document |
| POST | `/disputes/{dispute}/respond` | counterparty | respond/request changes |
| POST | `/disputes/{dispute}/cancel` | opener | withdraw before review |
| POST | `/disputes/{dispute}/resolve` | admin | release/refund/split + note |
| POST | `/orders/{order}/reviews` | buyer/seller after completion | review counterparty |
| GET | `/suppliers/{org}/reviews` | public | paginated reviews |
| POST | `/reviews/{review}/reply` | reviewee | public reply |
| POST | `/reviews/{review}/hide` | admin | moderation |

### 3.7 Tenders (G2B)

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/tenders` | public | published/awarded tenders |
| POST | `/tenders` | agency procurement | create draft |
| GET | `/tenders/{tender}` | public / committee | detail; sealed bid counts hidden before opening |
| PATCH | `/tenders/{tender}` | agency procurement | edit draft |
| POST | `/tenders/{tender}/lots` | agency procurement | add lot |
| PATCH | `/tenders/{tender}/lots/{lot}` | agency procurement | edit lot |
| POST | `/tenders/{tender}/publish` | agency approver | publish (audit) |
| POST | `/tenders/{tender}/close` | agency procurement | close submissions early |
| POST | `/tenders/{tender}/open` | agency procurement | unseal bids at/after `opening_at` (audit) |
| GET | `/tenders/{tender}/clarifications` | public/participant | Q&A |
| POST | `/tenders/{tender}/clarifications` | supplier | ask question |
| POST | `/tenders/{tender}/clarifications/{clarification}/answer` | agency procurement | answer + publish |
| GET | `/tenders/{tender}/bids` | bidder / committee after opening | bid list scoped by role |
| POST | `/tenders/{tender}/bids` | supplier org | create draft bid |
| GET | `/tender-bids/{bid}` | bidder / committee after opening | detail |
| PATCH | `/tender-bids/{bid}` | owning bidder | edit while draft |
| POST | `/tender-bids/{bid}/submit` | owning bidder | sealed submission |
| POST | `/tender-bids/{bid}/withdraw` | owning bidder | withdraw before deadline |
| POST | `/tenders/{tender}/evaluations` | committee member | submit scores (conflict declaration) |
| POST | `/tenders/{tender}/award` | agency approver | award → contract + PO (audit) |
| GET | `/tenders/{tender}/report` | agency/auditor | award report export |

### 3.8 G2G agreements

| Method | Path | Who | Purpose |
|---|---|---|---|
| GET | `/agreements` | agency member | my agency agreements |
| POST | `/agreements` | agency procurement | create framework agreement |
| GET | `/agreements/{agreement}` | agency member | detail + consumed/remaining |
| POST | `/agreements/{agreement}/activate` | both agency approvers | draft → active |
| POST | `/agreements/{agreement}/suspend` | agency approver | active → suspended |
| POST | `/agreements/{agreement}/terminate` | agency approver | terminate with reason |
| POST | `/agreements/{agreement}/orders` | buyer agency | draw-down order against ceiling |

### 3.9 Admin (web panel primary; JSON endpoints for the admin app)

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin/verifications` | verification queue |
| POST | `/admin/verifications/{verification}/review` | approve/reject/set tier |
| POST | `/admin/organizations/{org}/suspend` | suspend org |
| GET | `/admin/escrow` | escrow ledger + reconciliation status |
| GET | `/admin/disputes` | dispute queue with SLA |
| GET | `/admin/audit` | audit search + chain verification |
| POST | `/admin/reviews/{review}/hide` | moderation |

Admin endpoints require the platform admin guard; they are never reachable with an organization token alone.

---

## 4. State machines

### 4.1 Verification

```mermaid
stateDiagram-v2
    [*] --> unverified
    unverified --> pending: submit documents
    pending --> verified: admin approves
    pending --> rejected: admin rejects
    rejected --> pending: resubmit
    verified --> expired: expiry job
    verified --> suspended: admin suspends
    suspended --> verified: admin reinstates
```

Guards: only owner/admin submits; documents required by level; rejection requires a note. `verified` sets `trade_organizations.verified_at` + `verification_expires_at` and the tier badge.

### 4.2 Product

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> active: publish (verified org + tiers + price)
    active --> paused: pause
    paused --> active: publish
    active --> archived: archive
    paused --> archived: archive
    draft --> archived: discard
```

Editing an active product that changes price/tiers does not re-trigger review; the admin can force-pause. Archived products remain visible to past order references only.

### 4.3 RFQ

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> open: publish
    open --> quoting: first quote sent
    quoting --> quoting: more quotes / revisions
    open --> closed: close
    quoting --> closed: close
    open --> expired: deadline job
    quoting --> expired: deadline job
    open --> cancelled: buyer cancels
    quoting --> cancelled: buyer cancels
    quoting --> awarded: quote accepted
    awarded --> closed: order completed/cancelled
```

Guards: publish requires ≥1 item and a future deadline; invited RFQs require ≥1 invite before publish (configurable); award is only reachable through quote acceptance; expiry never touches awarded RFQs.

### 4.4 Quote

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> sent: send
    sent --> revised: supplier revises (old becomes revised, new row sent)
    sent --> revised: buyer counters (new row sent, old becomes revised)
    revised --> revised: further revision
    sent --> accepted: buyer accepts
    revised --> accepted: buyer accepts
    sent --> rejected: buyer rejects
    revised --> rejected: buyer rejects
    sent --> withdrawn: supplier withdraws
    revised --> withdrawn: supplier withdraws
    sent --> expired: valid_until passed
    revised --> expired: valid_until passed
    accepted --> [*]
```

A quote revision creates a **new** `trade_quotes` row with `supersedes_quote_id`; the previous row moves to `revised` and can never be accepted. The unique generated column guarantees exactly one accepted quote per RFQ.

### 4.5 Order

```mermaid
stateDiagram-v2
    [*] --> pending_approval: created (approval required)
    [*] --> pending_payment: created (no approval)
    pending_approval --> pending_payment: approve (escrow mode)
    pending_approval --> processing: approve (gov, payment after delivery)
    pending_approval --> cancelled: reject/cancel
    pending_payment --> funded: escrow funded
    pending_payment --> processing: gov external mode
    pending_payment --> cancelled: cancel
    funded --> processing: seller starts
    funded --> refunded: cancel before shipment
    processing --> ready_to_ship
    ready_to_ship --> shipped: shipment booked
    shipped --> delivered: carrier/buyer confirms
    delivered --> accepted: buyer accepts
    delivered --> disputed: buyer disputes
    accepted --> completed: escrow released
    processing --> disputed: problem before shipment
    shipped --> disputed: in-transit dispute
    disputed --> completed: resolved in seller's favour
    disputed --> refunded: resolved in buyer's favour
    disputed --> processing: split resolution, work continues
    accepted --> completed: auto-accept job
    completed --> [*]
    refunded --> [*]
    cancelled --> [*]
```

Mode branches:

- **B2C** — usually `pending_payment → funded → processing → shipped → delivered → completed` (auto-accept/auto-release).
- **B2B** — escrow on; milestones drive `processing → ready_to_ship`; final release on `accept`.
- **G2B/G2G** — escrow off; `pending_approval → processing` after the required approvals; `payment_status = unpaid` until `record-payment` sets `paid_external`.

Guards:

- `approve`: actor ≠ creator; role `approver`/`owner`; G2B/G2G need the configured number of approvals.
- `fund`: buyer side only; hold status `pending`; amount ≤ outstanding; currency supported.
- `ship`: seller side; all mandatory pre-shipment milestones complete; shipment row created in the same transaction.
- `accept`: buyer side; delivery confirmed; disputes absent.
- `completed`: escrow released (escrow modes) or GRN + payment advice recorded (gov modes).

### 4.6 Escrow hold

See [architecture §4.3](00-architecture.md#43-escrow-lifecycle). Additional guards:

- Release amount ≤ `amount − released_amount − refunded_amount`.
- Every release writes a `trade_escrow_entries` row (`release`) and a `trade_commission` entry in the same transaction.
- Freeze requires an open dispute or admin reason; unfreeze only through resolution.
- Refund requires admin resolution or cancellation before shipment.

### 4.7 Tender

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> published: approver publishes
    published --> published: clarifications
    published --> closed: deadline / early close
    closed --> evaluating: opening + committee scoring
    evaluating --> awarded: award to best compliant bid
    evaluating --> failed: no compliant bid
    published --> cancelled: cancel with reason
    closed --> cancelled: cancel with reason
    awarded --> [*]
    failed --> [*]
    cancelled --> [*]
```

Guards:

- Publish: ≥1 lot, future deadlines, evaluation criteria sum to 100, approver ≠ creator, audit row.
- Bid submission: tender `published`, before deadline, one bid per supplier org, all lots priced, bid bond verified if required.
- Opening: `now ≥ opening_at`; stamps `opened_at` on every submitted bid; audit row with bid ids + hashes.
- Evaluation: only `committee_member` capability; conflict declared; deadline enforced (configurable grace).
- Award: best compliant score; approver signs; creates exactly one contract (`tender_award`) and one draft order (`g2b`, `pending_approval`).

### 4.8 Bid

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> submitted: submit before deadline
    submitted --> withdrawn: withdraw before deadline
    submitted --> disqualified: compliance check fails
    submitted --> shortlisted: evaluation shortlist
    shortlisted --> won: awarded
    shortlisted --> lost: not awarded
    submitted --> lost: not awarded
```

Amounts stay hidden from everyone except the owning bidder until `trade_tenders.opening_at` has passed and the tender is opened.

### 4.9 Contract

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> pending_signature: send to parties
    pending_signature --> active: both signatures
    active --> amended: amendment
    amended --> pending_signature: re-sign
    active --> completed: obligations fulfilled
    active --> terminated: breach/cancel
    pending_signature --> terminated: abandoned
    completed --> [*]
    terminated --> [*]
```

Signing requires step-up authentication and records name, user, timestamp and a hash of the contract payload. A contract with one signature cannot activate an order above `trade.contract_threshold`.

### 4.10 Dispute

```mermaid
stateDiagram-v2
    [*] --> open
    open --> under_review: admin takes case
    open --> cancelled: opener withdraws
    under_review --> awaiting_seller: evidence requested
    under_review --> awaiting_buyer: evidence requested
    awaiting_seller --> under_review: seller responds
    awaiting_buyer --> under_review: buyer responds
    under_review --> resolved_release: seller wins
    under_review --> resolved_refund: buyer wins
    under_review --> resolved_split: split settlement
    resolved_release --> closed
    resolved_refund --> closed
    resolved_split --> closed
    closed --> [*]
```

Opening a dispute freezes the escrow hold and blocks `accept`/auto-release. Resolution drives `EscrowService` in the same transaction; `resolved_*` is a transient status before `closed`.

### 4.11 G2G agreement

```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> active: both agencies approve
    active --> suspended: suspend
    suspended --> active: reinstate
    active --> expired: ends_at passed
    active --> terminated: terminate
    expired --> [*]
    terminated --> [*]
```

Draw-down guard: `locked.consumed_amount + order.total <= locked.ceiling_amount`.

---

## 5. Key flows

### 5.1 Create organization and submit verification

```http
POST /api/v1/trade/organizations
Authorization: Bearer <token>

{
  "kind": "company",
  "name": "Mandalay Rice Export Co., Ltd.",
  "legal_name": "Mandalay Rice Export Co., Ltd.",
  "country_code": "MM",
  "registration_no": "DICA-123456",
  "tax_id": "TIN-987654",
  "city": "Mandalay",
  "contact_name": "Daw Aye Aye",
  "contact_phone": "+959...",
  "contact_email": "trade@example.com"
}
```

```json
{
  "data": {
    "id": 41,
    "slug": "mandalay-rice-export-co-ltd",
    "kind": "company",
    "verification_status": "unverified",
    "tier": "standard",
    "role": "owner"
  }
}
```

```http
POST /api/v1/trade/organizations/41/verifications
Content-Type: multipart/form-data

level=business
documents[]=@registration.pdf
documents[]=@tax-certificate.pdf
```

Response `202` with `status: "pending"`. Admin approval flips the org to `verified` and notifies the owner (`trade.verification_approved`).

### 5.2 Publish a tiered product

```http
POST /api/v1/trade/products
X-Organization-Id: 41

{
  "title": "Emata rice, 25 kg bag",
  "category": "agriculture",
  "unit": "bag",
  "moq": 500,
  "currency": "ATT",
  "lead_time_days": 14,
  "incoterms": ["FOB", "CIF"],
  "hs_code": "1006.30",
  "origin_country": "MM",
  "port_of_loading": "Yangon",
  "attributes": { "grade": "Emata", "moisture": "14%" },
  "tiers": [
    { "min_qty": 500, "max_qty": 1999, "unit_price": 70000 },
    { "min_qty": 2000, "max_qty": null, "unit_price": 66500 }
  ]
}
```

Then `POST /trade/products/{id}/publish` → `status: "active"` (org must be verified and have at least one tier).

### 5.3 Post an RFQ and receive a quote

```http
POST /api/v1/trade/rfqs
X-Organization-Id: 52

{
  "title": "5,000 bags Emata rice for Yangon distribution",
  "category": "agriculture",
  "currency": "ATT",
  "destination_country": "MM",
  "destination_city": "Yangon",
  "incoterm": "CIF",
  "deadline_at": "2026-12-05T17:00:00+06:30",
  "visibility": "invited",
  "items": [
    { "name": "Emata rice 25 kg", "quantity": 5000, "unit": "bag", "specs": { "moisture": "≤14%" } }
  ],
  "invite_supplier_org_ids": [41, 44, 47]
}
```

```http
POST /api/v1/trade/rfqs/301/publish
```

Supplier quote:

```http
POST /api/v1/trade/rfqs/301/quotes
X-Organization-Id: 41

{
  "currency": "ATT",
  "incoterm": "CIF",
  "shipping_cost": 2500000,
  "lead_time_days": 12,
  "valid_until": "2026-12-01T23:59:59+06:30",
  "payment_terms": "30% deposit, 70% on B/L",
  "items": [
    { "rfq_item_id": 900, "name": "Emata rice 25 kg", "quantity": 5000, "unit": "bag", "unit_price": 66800 }
  ]
}
```

Server computes `subtotal`, `line_total` and `total_amount`; client-sent totals are ignored.

### 5.4 Accept a quote (atomic)

```http
POST /api/v1/trade/quotes/88/accept
Idempotency-Key: 9f1c...
```

One transaction:

1. Lock RFQ row.
2. Verify RFQ `quoting`/`open`, quote `sent`/`revised`, not expired, buyer side.
3. Set quote `accepted`; generated unique column enforces single award.
4. Reject other `sent`/`revised` quotes (`rejected`, reason `another_quote_accepted`).
5. RFQ → `awarded`.
6. Create order (`pending_approval` if approval policy requires, else `pending_payment`), snapshot totals and commission bps.
7. Create contract draft when amount ≥ `contract_threshold` or mode is G2B/G2G.
8. Open/link conversation, write audit event, notify supplier and buyer approvers.

```json
{
  "data": {
    "order": {
      "id": 812,
      "number": "TO-2611-000812",
      "mode": "b2b",
      "status": "pending_approval",
      "requires_approval": true,
      "total": 336500000,
      "currency": "ATT",
      "currency_exponent": 0,
      "commission_bps": 300,
      "quote_id": 88
    },
    "contract": { "id": 77, "number": "TC-2611-000077", "status": "pending_signature" }
  }
}
```

A second accept returns `409 quote_already_accepted` (or the same response when the same idempotency key is replayed).

### 5.5 Fund escrow (wallet)

```http
POST /api/v1/trade/orders/812/fund
Idempotency-Key: 6a2b...

{ "channel": "wallet", "amount": 100950000 }
```

```json
{
  "data": {
    "order": { "id": 812, "status": "funded", "payment_status": "funded", "escrow_status": "funded" },
    "escrow": {
      "id": 512,
      "amount": 100950000,
      "released_amount": 0,
      "refunded_amount": 0,
      "commission_bps": 300,
      "status": "funded",
      "funded_at": "2026-11-05T15:04:11+06:30"
    },
    "wallet": { "balance": 245000000 }
  }
}
```

Insufficient balance:

```json
{
  "message": "Insufficient wallet balance.",
  "code": "insufficient_wallet",
  "errors": {
    "required": 100950000,
    "balance": 40000000,
    "shortfall": 60950000,
    "top_up_url": "/wallet/top-up"
  }
}
```

### 5.6 Fund escrow (manual bank transfer)

```http
POST /api/v1/trade/orders/812/fund
{ "channel": "manual", "amount": 100950000, "payment_method_id": 12, "receipt_document_id": 9901 }
```

Returns `202 payment_pending_review`. Order stays `pending_payment`; admin approval of the payment calls `EscrowService::markFunded` and notifies both parties.

### 5.7 Ship, deliver, accept, release

```http
POST /api/v1/trade/orders/812/ship
X-Organization-Id: 41

{
  "carrier": "Maersk",
  "mode": "sea",
  "booking_no": "MAEU-778812",
  "container_no": "MSKU1234567",
  "port_of_loading": "Yangon",
  "port_of_discharge": "Singapore",
  "etd": "2026-11-20T08:00:00+06:30",
  "eta": "2026-11-27T08:00:00+06:30"
}
```

```http
POST /api/v1/trade/orders/812/confirm-delivery
POST /api/v1/trade/orders/812/accept
```

`accept` triggers, in one transaction:

```
debit trade_clearing   gross remaining
credit seller wallet   gross − commission
debit trade_clearing   commission → platform_revenue
hold.status = released, order.status = completed
```

Response includes the release entry, seller net amount and the review invite.

### 5.8 Partial release by milestone

```http
POST /api/v1/trade/orders/812/escrow/release
{ "milestone_id": 3005, "amount": 33650000 }
```

Commission is taken proportionally (`intdiv(amount * bps, 10000)`), and the final release absorbs rounding so

```
sum(release commissions) == order.commission_amount
```

### 5.9 Open a dispute and split resolution

```http
POST /api/v1/trade/orders/812/disputes
{
  "reason_code": "quality",
  "description": "Moisture measured 17% on arrival.",
  "claimed_amount": 30000000
}
```

The escrow hold becomes `frozen`, the order `disputed`, and both sides are notified. Arbitrator:

```http
POST /api/v1/trade/disputes/64/resolve
{
  "resolution": "split",
  "buyer_refund": 15000000,
  "seller_release": 185000000,
  "note": "Independent lab confirmed partial moisture damage."
}
```

Server releases/refunds accordingly, keeps `commission_amount` proportional to the released amount only, closes the dispute and sets the order to `completed`.

### 5.10 Tender → award → PO

```http
POST /api/v1/trade/tenders
X-Organization-Id: 7

{
  "title": "Supply of 200 desktop computers",
  "method": "open",
  "budget": 400000000,
  "currency": "ATT",
  "submission_deadline_at": "2026-12-10T17:00:00+06:30",
  "opening_at": "2026-12-11T10:00:00+06:30",
  "evaluation_method": "weighted_score",
  "evaluation_criteria": { "technical": 60, "price": 40 },
  "requires_bid_bond": true,
  "bid_bond_amount": 8000000,
  "lots": [
    { "lot_no": 1, "title": "Desktop computer", "quantity": 200, "unit": "unit", "budget": 400000000 }
  ]
}
```

```http
POST /api/v1/trade/tenders/19/publish
POST /api/v1/trade/tenders/19/open          # after opening_at
POST /api/v1/trade/tenders/19/evaluations   # committee members
POST /api/v1/trade/tenders/19/award         # { "bid_id": 71 }
```

Award response:

```json
{
  "data": {
    "tender": { "id": 19, "status": "awarded", "awarded_bid_id": 71 },
    "contract": { "id": 91, "type": "tender_award", "status": "pending_signature" },
    "order": { "id": 830, "mode": "g2b", "status": "pending_approval", "payment_status": "unpaid" }
  }
}
```

### 5.11 G2G draw-down

```http
POST /api/v1/trade/agreements/3/orders
X-Organization-Id: 7

{
  "items": [
    { "name": "Emergency medical kits", "quantity": 500, "unit": "kit", "unit_price": 120000 }
  ],
  "destination_address": "Ministry warehouse, Naypyidaw",
  "notes": "Release order RO-2026-0042"
}
```

Server locks the agreement, verifies remaining ceiling, creates the order (`mode = g2g`, `payment_status = unpaid`, no escrow, no commission), increments `consumed_amount`, and requires both agencies' approvals.

---

## 6. Error codes

| HTTP | Code | Meaning |
|---|---|---|
| 401 | `unauthenticated` | missing/expired token |
| 403 | `org_membership_required` | user not an active member of the acting org |
| 403 | `role_forbidden` | role lacks the capability |
| 403 | `bid_sealed` | bid amounts/counts hidden until tender opening |
| 403 | `approver_must_differ` | creator cannot approve their own order/award |
| 404 | `not_found` | resource not visible to this org/user |
| 409 | `invalid_transition` | action not allowed from current status |
| 409 | `quote_already_accepted` | RFQ already awarded |
| 409 | `quote_expired` | validity passed |
| 409 | `rfq_closed` | RFQ not accepting quotes |
| 409 | `escrow_frozen` | hold frozen by dispute/admin |
| 409 | `escrow_not_funded` | release/ship action before funding |
| 409 | `contract_not_signed` | contract required before funding/shipping |
| 409 | `dispute_open_exists` | order already has an open dispute |
| 409 | `bidding_closed` | bid submission/withdrawal after deadline |
| 409 | `tender_not_open` | evaluation/award before opening |
| 409 | `approval_required` | order still needs internal approval |
| 409 | `idempotency_conflict` | same key, different payload |
| 422 | `org_not_verified` | KYB/tier does not allow this action |
| 422 | `insufficient_wallet` | wallet shortfall (includes amounts) |
| 422 | `currency_unsupported` | no FX/config for the currency |
| 422 | `agreement_ceiling_exceeded` | G2G draw-down exceeds remaining ceiling |
| 422 | `invalid_evaluation_weights` | tender criteria do not sum to 100 |
| 422 | `document_invalid` | mime/size/checksum rejected |
| 422 | `organization_required` | multiple memberships, header missing |
| 423 | `step_up_required` | contract signing / escrow release needs re-auth |
| 429 | `rate_limited` | throttle |
| 202 | `payment_pending_review` | manual transfer awaiting finance approval |

---

## 7. Events and notifications

### 7.1 Broadcast events

| Event | Channel | Payload |
|---|---|---|
| `TradeVerificationUpdated` | `private-organization.{orgId}` | `verification_id`, `organization_id`, `status` |
| `TradeRfqUpdated` | `private-organization.{orgId}`, `private-trade.rfq.{rfqId}` | `rfq_id`, `status`, `quotes_count` (public only) |
| `TradeQuoteUpdated` | `private-trade.rfq.{rfqId}`, `private-organization.{orgId}` | `quote_id`, `rfq_id`, `status`, `total_amount` (parties only) |
| `TradeOrderUpdated` | `private-trade.order.{orderId}`, both orgs | `order_id`, `status`, `payment_status`, `escrow_status` |
| `TradeEscrowUpdated` | `private-trade.order.{orderId}` | `order_id`, `hold_id`, `status`, `released_amount` |
| `TradeTenderUpdated` | `private-trade.tender.{tenderId}` | `tender_id`, `status`, `bids_count` (public only after opening) |
| `TradeDisputeUpdated` | `private-trade.order.{orderId}` | `dispute_id`, `order_id`, `status` |
| `TradeContractUpdated` | `private-trade.order.{orderId}` | `contract_id`, `status`, `signed_by` |

### 7.2 Notification types

Types follow `trade.<domain>_<event>` and are mapped in `NotificationTarget`:

| Type | Recipient | Deep link |
|---|---|---|
| `trade.verification_approved` / `_rejected` | org owner/admin | `trade_verification` |
| `trade.rfq_received` | invited suppliers | `trade_rfq` |
| `trade.quote_received` | buyer org | `trade_quote` |
| `trade.quote_accepted` / `_rejected` | supplier | `trade_quote` |
| `trade.order_placed` / `_approved` / `_cancelled` | both parties | `trade_order` |
| `trade.order_funded` | seller | `trade_order` |
| `trade.order_shipped` / `_delivered` / `_completed` | counterparty | `trade_order` |
| `trade.escrow_frozen` / `_released` / `_refunded` | both parties | `trade_order` |
| `trade.tender_published` | matching suppliers | `trade_tender` |
| `trade.tender_closed` / `_opened` / `_awarded` | bidders | `trade_tender` |
| `trade.bid_received` | agency | `trade_tender` |
| `trade.dispute_opened` / `_resolved` | both parties | `trade_dispute` |
| `trade.contract_signature_required` / `_signed` | signers | `trade_contract` |
| `trade.review_received` | reviewee | `trade_order` |

---

## 8. Scheduled jobs and commands

| Command | Schedule | Action |
|---|---|---|
| `trade:expire-rfqs` | hourly | open/quoting past `deadline_at` → expired; notify buyer |
| `trade:expire-quotes` | hourly | sent/revised past `valid_until` → expired |
| `trade:mark-overdue-milestones` | daily | pending/due past `due_at` → overdue; notify both sides |
| `trade:auto-confirm-deliveries` | hourly | carrier delivered + `auto_confirm_days` → delivered |
| `trade:auto-accept-orders` | daily | delivered + `auto_accept_days` → accepted |
| `trade:auto-release-escrow` | hourly | accepted/funded holds past `auto_release_at` → release |
| `trade:close-tenders` | every 5 min | published past submission deadline → closed |
| `trade:open-tenders` | every 5 min | closed at/after `opening_at` → evaluating, unseal bids |
| `trade:expire-verifications` | daily | `verification_expires_at` passed → org unverified + pause products |
| `trade:expire-agreements` | daily | active G2G past `ends_at` → expired |
| `trade:escalate-disputes` | hourly | SLA breached → notify admins |
| `trade:reconcile-clearing` | daily 02:00 | compare `trade_clearing` to gateway settlements + manual advices |
| `trade:refresh-org-stats` | hourly | rating averages, orders count, response rate |
| `trade:anchor-audit` | daily | write daily anchor hash for the audit chain |

All commands are idempotent and safe to re-run.

---

## 9. Concurrency, idempotency and money safety

1. **Row locks** — `lockForUpdate()` on RFQ, quote, order, hold, agreement before any transition that changes money.
2. **Unique constraints** — one accepted quote per RFQ, one order per quote, one hold per order, one open dispute per order, one bid per supplier per tender.
3. **Idempotency** — store `Idempotency-Key` + request hash + response for 24 h per user/route. Mismatched payload → `409 idempotency_conflict`; replay returns the stored response.
4. **Transactions** — status update + ledger entry + audit event + notification dispatch are one DB transaction; notifications/realtime are dispatched on commit.
5. **Money rounding** — commission is computed per release and the final release absorbs the remainder; assert `sum(release commissions) == order.commission_amount` in tests.
6. **Reconciliation** — `trade_clearing` must equal wallet-funded float + gateway receivable + treasury memo each day; mismatch raises an admin alert.

---

## 10. OpenAPI and versioning

- All endpoints documented in `docs/openapi.yaml` with request/response schemas, error codes and role notes.
- Breaking changes go to `/api/v2/trade`; additive fields are allowed in v1.
- Deprecated fields carry `deprecated: true` for one release cycle.
- Webhook payloads are signed (`X-Atutu-Signature`, HMAC-SHA256) and replay-protected via timestamp + nonce.
