# HireMe v2 — API Specification & State Machines

**Base URL:** `/api/v1` (the legacy `/api` prefix keeps working without the envelope).
**Auth:** `Authorization: Bearer <sanctum-token>` on every endpoint below.
**Companion files:** [architecture](00-architecture.md) · [schema](01-schema.sql) · [mobile UX](03-mobile-ux.md)

---

## 1. Conventions

### 1.1 Envelope

```json
{ "success": true, "data": { }, "meta": { } }
```

```json
{
  "success": false,
  "error": {
    "code": "insufficient_wallet",
    "message": "Your wallet balance is too low to post this request.",
    "details": { "required": 1000, "balance": 200, "shortfall": 800 }
  }
}
```

### 1.2 Identifiers, money, time

- Public identifiers are the numeric primary keys, as in the current module. Add a ULID `correlation_id` to audit events only.
- Money is an integer in ATT (`45000` = 45,000 A). Never send decimals for ATT.
- Timestamps are ISO-8601 with offset, e.g. `2026-03-10T18:00:00+06:30`.
- Durations are minutes; hours are decimals (`1.5`).

### 1.3 Idempotency

Send `Idempotency-Key: <uuid>` on every write that can move money or lock state:

- post request, create offer, accept offer
- mark payment sent, confirm received
- submit review

Reuse the same key on retry. A replay returns the original response with `Idempotency-Replayed: true`.

### 1.4 Rate limits

| Route | Limit |
|---|---|
| `POST /hire/requests` | `throttle:hire-posts` (5/hour) |
| `POST /hire/requests/{id}/apply` | 5 per request, 30/day |
| `POST /hire/requests/{id}/offers` | `hire_me.offer_rate_limit_per_hour` (10/hour) |
| `POST /hire/invoices/{id}/pay` | `throttle:payments` |
| `POST /hire/invoices/{id}/confirm-received` | `throttle:payments` |
| `POST /hire/reviews` | 10/hour |

### 1.5 Pagination

`?before_id={id}&limit=40` (max 100). Response `meta.next_before_id` is `null` on the last page.

---

## 2. Permission matrix

| Endpoint | Customer | Assigned professional | Applicant professional | Admin |
|---|---|---|---|---|
| `GET /hire/requests` | — | yes | yes | yes |
| `POST /hire/requests` | yes | yes | yes | yes |
| `GET /hire/requests/{id}` | owner | assigned | applicant (redacted address) | yes |
| `POST /hire/requests/{id}/apply` | — | — | yes | — |
| `POST /hire/requests/{id}/offers` | owner | assigned (after accept, no) | applicant | — |
| `POST /hire/offers/{id}/accept` | receiver (if pro created) | receiver (if customer created) | receiver | — |
| `POST /hire/sessions/{id}/start` | — | assigned | — | — |
| `POST /hire/sessions/{id}/complete` | — | assigned | — | — |
| `POST /hire/sessions/{id}/approve` | owner | — | — | — |
| `POST /hire/sessions/{id}/rework` | owner | — | — | — |
| `POST /hire/invoices/{id}/pay` | owner | — | — | — |
| `POST /hire/invoices/{id}/confirm-received` | — | assigned | — | — |
| `POST /hire/reviews` | owner of settled invoice | — | — | — |
| `POST /hire/reviews/{id}/reply` | — | reviewed professional | — | — |
| `POST /hire/requests/{id}/dispute` | owner | assigned | — | — |
| Admin endpoints | — | — | — | admin |

Rules:

- "Receiver" of an offer is the counterparty of `offered_by`. A professional can never accept their own offer, and a customer can never accept their own offer.
- A professional may create an offer only if they have a pending application on the request (or were explicitly invited by the customer), and only while the request is `open`.
- Once a request is `in_progress`, no new offers can be created; renegotiation for an active job must go through a **change offer** (v2, out of scope here) or a dispute.

---

## 3. State machines

### 3.1 Request

```mermaid
stateDiagram-v2
    [*] --> open: POST /hire/requests\n(posting fee charged)
    open --> in_progress: offer accepted\n(atomic lock)
    open --> expired: expires_at passed
    open --> cancelled: customer cancels
    in_progress --> awaiting_payment: work marked complete\n(invoice issued automatically)
    in_progress --> work_completed: milestone session complete\n(approved, waiting for the milestone invoice)
    in_progress --> cancelled: cancellation rules
    in_progress --> disputed: dispute opened
    work_completed --> awaiting_payment: customer approves\n(legacy uninvoiced work)
    work_completed --> in_progress: customer requests rework\n(legacy uninvoiced work)
    awaiting_payment --> payment_pending: customer marks payment sent
    awaiting_payment --> in_progress: invoice voided / rework
    awaiting_payment --> disputed: dispute opened
    payment_pending --> completed: professional confirms receipt\n(all sessions settled)
    payment_pending --> in_progress: professional confirms receipt\n(more sessions remain)
    payment_pending --> disputed: dispute opened
    disputed --> payment_pending: admin restores
    disputed --> completed: admin settles
    disputed --> in_progress: admin orders rework
    completed --> [*]
    cancelled --> [*]
    expired --> [*]
```

`status` is a **projection** recomputed after every session/invoice transition. Priority (highest first):

1. `cancelled` / `expired` — terminal, never recomputed.
2. `disputed` — any invoice or session in dispute.
3. `payment_pending` — any invoice with a pending professional confirmation.
4. `awaiting_payment` — any issued/overdue invoice, or approved sessions awaiting a milestone invoice.
5. `work_completed` — no active session and at least one customer action is pending.
6. `completed` — every session is terminal (`settled`, `cancelled`, `missed`) and at least one is `settled`.
7. `in_progress` — otherwise.

`payment_status`:

| Value | Meaning |
|---|---|
| `unpaid` | nothing captured and nothing settled |
| `partial` | at least one session settled, not all |
| `paid` | every billable session settled |
| `refunded` | all captured money returned |
| `held` | legacy escrow job |

### 3.2 Session (work unit)

```mermaid
stateDiagram-v2
    [*] --> scheduled: offer accepted
    scheduled --> in_progress: pro starts
    scheduled --> cancelled: free-cancel window
    scheduled --> missed: no-show job
    in_progress --> work_completed: pro marks complete
    in_progress --> cancelled: cancellation rules
    rework_requested --> in_progress: pro resumes
    work_completed --> approved: customer approves
    work_completed --> rework_requested: customer requests rework
    approved --> payment_pending: invoice marked payment sent
    payment_pending --> settled: pro confirms received
    payment_pending --> disputed: dispute
    approved --> disputed: dispute
    settled --> [*]
    cancelled --> [*]
    missed --> [*]
```

### 3.3 Offer

```mermaid
stateDiagram-v2
    [*] --> pending: POST /offers
    pending --> accepted: counterparty accepts
    pending --> rejected: counterparty declines
    pending --> rejected: another offer accepted (automatic)
    pending --> withdrawn: creator withdraws
    pending --> superseded: creator sends a newer offer
    pending --> expired: TTL elapsed
    accepted --> [*]
    rejected --> [*]
    withdrawn --> [*]
    superseded --> [*]
    expired --> [*]
```

### 3.4 Invoice / payment

```mermaid
stateDiagram-v2
    [*] --> issued: customer approves work
    issued --> payment_sent: customer marks payment sent
    issued --> overdue: due_at passed
    overdue --> payment_sent: customer marks payment sent
    payment_sent --> paid: pro confirms received
    payment_sent --> disputed: dispute
    issued --> disputed: dispute
    disputed --> paid: admin releases
    issued --> void: admin voids
    overdue --> void: admin voids
    paid --> [*]
    void --> [*]
```

Payment row status: `pending` (created at "Payment Sent", including wallet capture) → `succeeded` (professional confirmed) or `failed`/`refunded`. The two authoritative timestamps are `payments.reported_at` and `payments.confirmed_at`; they are mirrored on the invoice as `customer_sent_at` / `professional_received_at`.

### 3.5 Transition table — who can do what

| Action | Actor | From | To | Guards | Side effects |
|---|---|---|---|---|---|
| Post request | customer | — | `open` | wallet ≥ fee; open-request cap | fee debit, platform payment row, notify nearby pros |
| Apply | pro | — | — | approved profile, matching profession, request open, not own | bid row, conversation, customer notification |
| Create offer | customer or applicant pro | — | `pending` | request open, no accepted offer, rate cap, valid schedule | card message, previous own pending offer → `superseded`, notify |
| Accept offer | counterparty | `pending` | `accepted` | request open, not expired, actor is receiver | request → `in_progress`, other offers/applications rejected, sessions generated |
| Reject offer | counterparty | `pending` | `rejected` | — | card update, notify creator |
| Withdraw offer | creator | `pending` | `withdrawn` | — | card update |
| Start session | pro | `scheduled` | `in_progress` | assigned, within ±24h of schedule | `started_at`, event |
| Complete session | pro | `in_progress`, `rework_requested` | `payment_pending` (or `approved` on milestone plans) | assigned; hourly requires hours | amount computed, evidence stored, invoice issued automatically, customer notified |
| Request rework | customer | `work_completed` | `rework_requested` | owner, no invoice yet | reason, `rework_count++`, request → `in_progress`; legacy uninvoiced work only |
| Approve | customer | `work_completed` | `approved` | owner, no open dispute | legacy fallback for uninvoiced work; invoice issued (or milestone accrual), request → `awaiting_payment` |
| Mark payment sent | customer | invoice `issued`/`overdue` | `payment_sent` | owner; external ref required; wallet balance for wallet | payment row, wallet debit if wallet, pro notified |
| Confirm received | pro | invoice `payment_sent` | `paid` | assigned, not already confirmed | commission, payout, sessions `settled`, aggregate status |
| Dispute | participant | multiple | `disputed` | invoice/session exists | settlement frozen, admin notified |
| Cancel request | participant | `open` / `in_progress` (rules) | `cancelled` | policy table in 00-architecture | sessions/offers/invoices closed |
| Cancel session | participant | `scheduled` / `in_progress` | `cancelled` | free window or late-cancel flag | `cancelled_jobs++` when pro cancels |
| Submit review | customer | invoice `paid` | — | not reviewed, within window | aggregate recompute, rating_due cleared |
| Reply review | pro | — | — | owns review | reply + notification |

---

## 4. Endpoint reference

### 4.1 Meta

`GET /hire/meta`

```json
{
  "success": true,
  "data": {
    "currency": "ATT",
    "posting_fee": 1000,
    "commission_bps": 1000,
    "commission_percent": 10,
    "offer_ttl_minutes": 1440,
    "payment_channels": ["cash", "kpay", "wave_money", "wallet"],
    "job_types": [
      { "value": "one_off", "label": "One-off job" },
      { "value": "recurring_session", "label": "Recurring sessions" },
      { "value": "hourly", "label": "Hourly" }
    ],
    "settlement_plans": ["per_session", "milestone"],
    "review_tags": { "service": ["punctual", "expert", "fair_price"] },
    "wallet": { "balance": 25000, "currency": "ATT" },
    "features": { "chat_offers": true, "posting_fee": true }
  }
}
```

### 4.2 Post a request

`POST /hire/requests` · idempotent

```json
{
  "profession": "mechanic",
  "job_type": "one_off",
  "title": "Aircon repair — bedroom unit",
  "description": "Unit runs but does not cool. Standard split type.",
  "budget_type": "fixed",
  "budget_min": 30000,
  "budget_max": 50000,
  "urgency": "today",
  "scheduled_at": "2026-03-10T18:00:00+06:30",
  "address": "No. 12, Baho Road, Yangon",
  "latitude": 16.8409,
  "longitude": 96.1735
}
```

`201 Created`

```json
{
  "success": true,
  "data": {
    "request": {
      "id": 41,
      "code": "HM-7K2N9QAX",
      "status": "open",
      "job_type": "one_off",
      "posting_fee": 1000,
      "payment_status": "unpaid",
      "expires_at": "2026-03-09T20:00:00+06:30",
      "bids_count": 0
    },
    "wallet": { "balance": 24000, "currency": "ATT" },
    "posting_fee_payment": { "id": 9101, "gateway": "wallet", "status": "succeeded" }
  }
}
```

Errors: `422 insufficient_wallet`, `422 max_open_requests`, `422 profession_mismatch`, `422 validation_error`.

> The fee is charged inside the same transaction as the insert. A failed insert leaves the wallet untouched.

### 4.3 Browse / detail / timeline

| Method | Path | Notes |
|---|---|---|
| `GET` | `/hire/requests` | professional feed; filters `profession`, `urgency`, `sort`, `latitude`, `longitude`, `limit` |
| `GET` | `/hire/requests/mine` | customer's posts; `state=active\|open\|completed\|cancelled\|all` |
| `GET` | `/hire/requests/jobs` | professional's assigned jobs |
| `GET` | `/hire/requests/{id}` | participants + applicants; address redacted for non-participants |
| `GET` | `/hire/requests/{id}/timeline` | `hire_request_events`, newest first |
| `GET` | `/hire/requests/{id}/sessions` | ordered by sequence |
| `GET` | `/hire/requests/{id}/offers` | pending + decided offers, participants only |

Detail response adds:

```json
{
  "job_type": "recurring_session",
  "accepted_offer": { "id": 77, "price": 15000, "sessions_count": 10, "settlement_plan": "per_session" },
  "sessions_total": 10,
  "sessions_settled": 3,
  "active_session": { "id": 901, "sequence": 4, "status": "scheduled", "scheduled_start_at": "..." },
  "invoice_summary": { "issued": 1, "paid": 3, "total_paid": 45000 },
  "rating_due": false,
  "next_action": { "actor": "professional", "action": "start_session", "session_id": 901 },
  "can_create_offer": false
}
```

`next_action` is a server-computed hint for the mobile UI; the client must still handle `409` and refetch.

### 4.4 Apply (express interest)

`POST /hire/requests/{id}/apply`

```json
{
  "amount": 42000,
  "eta_minutes": 45,
  "message": "I can come today. Includes gas refill if needed."
}
```

`201` returns the application plus the created/reused conversation:

```json
{
  "success": true,
  "data": {
    "application": { "id": 301, "status": "pending", "amount": 42000 },
    "conversation": { "id": 512, "type": "direct" },
    "request": { "id": 41, "bids_count": 1 }
  }
}
```

The customer receives `hire.application_received` and can open the chat directly. The application amount is **indicative**; the binding amount is the accepted offer.

Other application endpoints:

- `GET /hire/requests/{id}/applications` (customer)
- `DELETE /hire/applications/{id}` (professional withdraws)

**Backward compatibility:** `POST /hire/requests/{id}/apply` is an alias for the existing `POST /hire/requests/{id}/bids`, and `DELETE /hire/applications/{id}` aliases `DELETE /hire/bids/{id}`. Existing app builds keep working; the new routes return the conversation id in addition to the application. The legacy `POST /hire/requests/{id}/status` endpoint stays available **only** for `payment_timing = escrow` jobs and returns `409 use_offer_flow` for postpaid jobs.

### 4.5 Create offer (chat card)

`POST /hire/requests/{id}/offers` · idempotent

One-off:

```json
{
  "conversation_id": 512,
  "job_type": "one_off",
  "price": 45000,
  "scheduled_start_at": "2026-03-10T18:00:00+06:30",
  "scheduled_end_at": "2026-03-10T20:00:00+06:30",
  "cancellation_hours": 24,
  "terms": "Includes gas refill. 30-day workmanship warranty.",
  "expires_in_minutes": 1440,
  "supersedes_offer_id": null
}
```

Recurring:

```json
{
  "conversation_id": 513,
  "job_type": "recurring_session",
  "price": 15000,
  "sessions_count": 10,
  "session_duration_minutes": 90,
  "scheduled_start_at": "2026-03-11T17:00:00+06:30",
  "recurrence": { "frequency": "weekly", "days_of_week": [3, 6], "time": "17:00", "timezone": "Asia/Yangon" },
  "settlement_plan": "per_session",
  "milestone_size": null,
  "cancellation_hours": 24,
  "terms": "Grade 10 math, 10 sessions."
}
```

Hourly:

```json
{
  "conversation_id": 512,
  "job_type": "hourly",
  "price": 8000,
  "estimated_hours": 3,
  "max_hours": 5,
  "scheduled_start_at": "2026-03-10T09:00:00+06:30",
  "cancellation_hours": 12
}
```

`201 Created`

```json
{
  "success": true,
  "data": {
    "offer": {
      "id": 77,
      "status": "pending",
      "job_type": "one_off",
      "price": 45000,
      "total_amount": 45000,
      "commission_bps": 1000,
      "estimated_payout": 40500,
      "scheduled_start_at": "2026-03-10T18:00:00+06:30",
      "expires_at": "2026-03-11T18:00:00+06:30",
      "offered_by": "professional"
    },
    "message": {
      "id": 99001,
      "conversation_id": 512,
      "type": "hire_offer",
      "body": "Offer: 45,000 A · Tue 10 Mar, 6:00 PM",
      "reference": { "type": "hire_offer", "id": 77 }
    }
  }
}
```

Validation rules:

| Field | Rule |
|---|---|
| `job_type` | `one_off`, `recurring_session`, `hourly` |
| `price` | > 0; for recurring this is **per session**; for hourly this is the rate |
| `sessions_count` | 1–`max_sessions_per_offer` (default 52) |
| `session_duration_minutes` | 15–`max_hours_per_session * 60` |
| `scheduled_start_at` | ≥ now + 30 min (configurable), within 180 days |
| `recurrence` | required for recurring; `weekly`/`biweekly`/`daily` or explicit `sessions[]` |
| `settlement_plan` | `per_session` or `milestone`; `milestone_size` required for milestone |
| `estimated_hours` | required for hourly, 0.25–24 |
| `max_hours` | optional hourly cap used to warn the customer |
| `terms` | ≤ 2000 chars |

Server-side computed fields: `total_amount`, `commission_bps`, `estimated_payout`, `expires_at`, `sessions[]` (generated at acceptance, preview returned at creation for confirmation).

If the creator already has a `pending` offer on this request, that offer becomes `superseded` and the response includes `"superseded_offer_id": 76`.

### 4.6 Accept / reject / withdraw offer

`POST /hire/offers/{id}/accept` · idempotent · `throttle:payments`

No body. `200 OK`:

```json
{
  "success": true,
  "data": {
    "offer": { "id": 77, "status": "accepted", "accepted_at": "2026-03-09T12:04:11+06:30" },
    "request": {
      "id": 41,
      "status": "in_progress",
      "professional_id": 88,
      "agreed_amount": 45000,
      "job_type": "one_off",
      "sessions_total": 1,
      "active_session_id": 901
    },
    "sessions": [
      { "id": 901, "sequence": 1, "status": "scheduled", "scheduled_start_at": "2026-03-10T18:00:00+06:30" }
    ],
    "rejected_offers": 2,
    "rejected_applications": 4
  }
}
```

Error semantics:

| HTTP | code | When |
|---|---|---|
| 403 | `not_offer_recipient` | actor is the offer creator |
| 404 | `offer_not_found` | wrong request/offer pairing |
| 409 | `request_locked` | another offer was accepted first |
| 409 | `offer_not_pending` | already rejected/withdrawn/superseded |
| 409 | `commission_limit_reached` | professional is blocked for commission debt |
| 410 | `offer_expired` | past TTL |
| 422 | `schedule_invalid` | generated session falls in the past |

Other actions:

- `POST /hire/offers/{id}/reject` → `{ "reason": "Price too high" }` (optional), receiver only.
- `POST /hire/offers/{id}/withdraw` → creator only, pending only.

### 4.7 Sessions

`GET /hire/requests/{id}/sessions`

```json
{
  "success": true,
  "data": [
    {
      "id": 901,
      "sequence": 1,
      "status": "settled",
      "scheduled_start_at": "2026-03-11T17:00:00+06:30",
      "duration_minutes": 90,
      "amount": 15000,
      "work_completed_at": "...",
      "approved_at": "...",
      "settled_at": "...",
      "invoice_id": 701,
      "can": { "start": false, "complete": false, "approve": false, "rework": false }
    },
    {
      "id": 902,
      "sequence": 2,
      "status": "work_completed",
      "scheduled_start_at": "2026-03-14T17:00:00+06:30",
      "amount": 15000,
      "can": { "start": false, "complete": false, "approve": true, "rework": true }
    }
  ],
  "meta": { "total": 10, "settled": 1, "next_session_id": 902 }
}
```

`POST /hire/sessions/{id}/start` (professional)

```json
{ "latitude": 16.8409, "longitude": 96.1735 }
```

`200` → session `in_progress`, `started_at`. Guard: assigned pro, status `scheduled`, within 24h before `scheduled_start_at`.

`POST /hire/sessions/{id}/complete` (professional)

```json
{
  "notes": "Replaced capacitor, cleaned coils, gas topped up.",
  "evidence": [
    { "path": "hire/2026/03/abc.jpg", "mime": "image/jpeg", "size": 182344 }
  ],
  "hours_worked": null
}
```

- `hours_worked` is **required** when `job_type = hourly`, optional otherwise.
- One-off amount = offer price. Recurring amount = per-session price. Hourly amount = `price × hours_worked`.
- `evidence` paths must already be uploaded through the existing media upload endpoint; max 6 items.

`200` → the invoice is issued in the same step: the session becomes `payment_pending` (per-session plan) or `approved` (milestone plan, until the group is complete), and the request is recomputed (`awaiting_payment`, or `work_completed` while a milestone is still accumulating). The customer is notified that the invoice is ready to pay. Rework is no longer available once the invoice exists; use the invoice dispute path instead.

`POST /hire/sessions/{id}/approve` (customer) · idempotent · **legacy fallback**

Approve remains only for old `work_completed` sessions that were never auto-invoiced. Calling it on a session that already has an invoice returns `409 invalid_state`.

```json
{ "note": "Looks good." }
```

`200`:

```json
{
  "success": true,
  "data": {
    "session": { "id": 902, "status": "approved", "amount": 15000 },
    "invoice": {
      "id": 702,
      "number": "HINV-000041-02",
      "sequence": 2,
      "status": "issued",
      "subtotal": 15000,
      "platform_fee": 1500,
      "total": 15000,
      "professional_payout": 13500,
      "due_at": "2026-03-21T12:00:00+06:30",
      "items": [
        { "session_id": 902, "description": "Tutoring session 2 of 10", "quantity": 1, "unit_amount": 15000, "amount": 15000 }
      ]
    },
    "request": { "id": 41, "status": "awaiting_payment", "sessions_settled": 1 }
  }
}
```

Milestone plan response (`invoice: null` until the milestone is complete):

```json
{
  "session": { "id": 903, "status": "approved" },
  "invoice": null,
  "milestone": { "size": 5, "approved": 3, "complete": false }
}
```

`POST /hire/sessions/{id}/rework` (customer)

```json
{ "reason": "The bedroom unit still is not cooling below 26°C." }
```

`200` → session `rework_requested`, `rework_count++`, request `in_progress`, professional notified. No invoice is created.

`POST /hire/sessions/{id}/cancel`

```json
{ "reason": "Schedule conflict" }
```

Allowed for `scheduled` and `in_progress`. Free cancellation before `scheduled_start_at - cancellation_hours`; inside the window the response includes `late_cancel: true` and the event is recorded. In v1 no late fee is charged; the field exists for the future.

`PATCH /hire/sessions/{id}/schedule` (either participant, max 3 changes per session)

```json
{ "scheduled_start_at": "2026-03-15T10:00:00+06:30", "reason": "Student exam week" }
```

The other party is notified; the change is recorded. This is deliberately not an offer card — schedule tweaks are low-stakes and frequent.

**One-off aliases** (only when `job_type = one_off`):

- `POST /hire/requests/{id}/work-completed` → resolves the single session and behaves like `/complete`.
- `POST /hire/requests/{id}/approve` → resolves the single session and behaves like `/approve`.

They return `409 use_session_endpoint` for recurring/hourly jobs.

### 4.8 Invoices and dual confirmation

`GET /hire/invoices?role=customer|professional&before_id=&limit=`
`GET /hire/invoices/{id}`

Invoice resource:

```json
{
  "id": 702,
  "number": "HINV-000041-02",
  "sequence": 2,
  "request_id": 41,
  "session_ids": [902],
  "job_type": "recurring_session",
  "status": "issued",
  "currency": "ATT",
  "items": [],
  "subtotal": 15000,
  "platform_fee": 1500,
  "total": 15000,
  "professional_payout": 13500,
  "commission_bps": 1000,
  "commission_status": "pending",
  "payment_channel": null,
  "customer_sent_at": null,
  "professional_received_at": null,
  "due_at": "2026-03-21T12:00:00+06:30",
  "payment": null,
  "can": { "pay": true, "confirm": false, "review": false, "dispute": false }
}
```

#### Step 1 — customer selects a channel and marks payment sent

`POST /hire/invoices/{id}/pay` · idempotent · `throttle:payments`

Wallet:

```json
{ "channel": "wallet" }
```

KPay / Wave / Cash:

```json
{
  "channel": "kpay",
  "channel_reference": "KP260309123456",
  "note": "Paid from 09 7xx xxx 123",
  "receipt_path": "hire/receipts/2026/03/xyz.jpg"
}
```

Validation:

- `channel` ∈ `meta.payment_channels`.
- `channel_reference` required for `kpay` and `wave_money`; optional for `cash`.
- `receipt_path` optional, must be a path returned by the media upload endpoint.
- Wallet: balance must be ≥ `total`; otherwise `422 insufficient_wallet` and no state change.
- Invoice must be `issued` or `overdue`.

`200`:

```json
{
  "success": true,
  "data": {
    "invoice": {
      "id": 702,
      "status": "payment_sent",
      "payment_channel": "kpay",
      "customer_sent_at": "2026-03-20T18:02:00+06:30"
    },
    "payment": {
      "id": 9102,
      "gateway": "kpay",
      "status": "pending",
      "amount": 15000,
      "reported_at": "2026-03-20T18:02:00+06:30"
    },
    "wallet": { "balance": 9000, "currency": "ATT" }
  }
}
```

For wallet, `wallet.balance` is the post-debit balance and `payment.metadata.wallet_debited = true`.

While the invoice is `payment_sent`, the customer may correct the reference:

`PATCH /hire/invoices/{id}/payment` with `channel_reference`, `receipt_path`, `note`. The invoice status does not change.

#### Step 2 — professional confirms receipt

`POST /hire/invoices/{id}/confirm-received` · idempotent · `throttle:payments`

No body. `200`:

```json
{
  "success": true,
  "data": {
    "invoice": {
      "id": 702,
      "status": "paid",
      "commission_status": "collected",
      "professional_received_at": "2026-03-20T18:10:00+06:30"
    },
    "settlement": {
      "mode": "external",
      "channel": "kpay",
      "gross": 15000,
      "commission_bps": 1000,
      "commission": 1500,
      "professional_payout": 13500,
      "wallet_debit": 1500,
      "wallet_credited": 0,
      "wallet_balance": -1500
    },
    "request": { "id": 41, "status": "in_progress", "sessions_settled": 2, "sessions_total": 10 },
    "rating_due": false
  }
}
```

Wallet-funded settlement uses `mode: "wallet"`, `wallet_debit: 0`, `wallet_credited: 13500`.

Idempotency: a second call returns the same body (with the stored values) and moves no money. `409 invoice_not_payment_sent` if the customer has not marked payment sent. `403` if the caller is not the assigned professional.

#### Dispute / void

`POST /hire/invoices/{id}/dispute` (customer or professional)

```json
{ "reason": "Amount does not match the agreed hourly rate.", "evidence": [] }
```

`200` → invoice/session/request `disputed`; professional/customer notified; admin queue. Settlement is frozen.

`POST /hire/invoices/{id}/void` (admin) with `reason`.

### 4.9 Ratings

`POST /hire/reviews` · idempotent

```json
{
  "invoice_id": 702,
  "rating": 5,
  "tags": ["punctual", "expert", "fair_price"],
  "dimensions": { "quality": 5, "communication": 4, "value": 5 },
  "comment": "Fixed the aircon in under an hour and explained the warranty."
}
```

Rules:

- invoice must be `paid` and belong to the caller as customer;
- one review per invoice (`409 already_reviewed`);
- within `review_window_days` (default 30);
- `rating` 1–5; `tags` max 6 from `meta.review_tags`; `comment` ≤ 2000;
- `dimensions` keys `quality`, `communication`, `value` (1–5, optional).

`201`:

```json
{
  "success": true,
  "data": {
    "review": {
      "id": 501,
      "invoice_id": 702,
      "rating": 5,
      "tags": ["punctual", "expert", "fair_price"],
      "comment": "...",
      "created_at": "2026-03-20T18:12:00+06:30"
    },
    "professional": {
      "id": 88,
      "rating_avg": 4.87,
      "ratings_count": 47,
      "distribution": { "5": 33, "4": 10, "3": 2, "2": 1, "1": 1 }
    },
    "request": { "id": 41, "rating_due": false }
  }
}
```

The aggregate is recomputed from `hire_reviews` inside the same transaction:

```sql
SELECT COUNT(*) AS count, AVG(rating) AS avg
FROM hire_reviews
WHERE professional_id = ? AND hidden_at IS NULL;
```

`POST /hire/reviews/{id}/reply` (professional, one reply):

```json
{ "comment": "Thank you! Glad the unit is cooling properly." }
```

`GET /hire/professionals/{profileId}/reviews?before_id=&limit=` — public reviews only, newest first, includes `tags`, `dimensions`, `reply`.

### 4.10 Cancellation and disputes at request level

`POST /hire/requests/{id}/cancel`

```json
{ "reason": "Found another provider" }
```

Only `open` or `in_progress` (before work starts). Cancels all non-terminal sessions, rejects pending offers/applications, refunds wallet-captured money only if no session was approved/settled, and records the event. Posting fee refund follows `posting_fee_refund_window_minutes`.

`POST /hire/requests/{id}/dispute`

```json
{ "reason": "Professional stopped responding mid-job." }
```

Sets the current session/invoice and the request to `disputed`; admins resolve with release, refund, or rework.

### 4.11 Admin endpoints

All under `admin` middleware, prefix `/api/v1/admin/hire`:

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/disputes` | dispute queue |
| `POST` | `/disputes/{invoice}/resolve` | `{ "resolution": "release\|refund\|rework", "note": "" }` |
| `POST` | `/invoices/{invoice}/void` | void an unpaid invoice |
| `POST` | `/invoices/{invoice}/settle-offline` | record an externally confirmed payment |
| `POST` | `/adjustments` | ledger adjustment with reason and audit log |
| `PATCH` | `/professionals/{profile}/commission` | per-professional bps override |
| `POST` | `/professionals/{profile}/unblock` | clear commission block |
| `GET` | `/metrics` | revenue, acceptance rate, latency, disputes |

Every admin action writes `audit_logs` and a `hire_request_events` row.

**Implementation status (2026-11-05):** `GET /disputes`,
`POST /disputes/{invoice}/resolve`, `POST /invoices/{invoice}/void` and
`POST /invoices/{invoice}/settle-offline` are live in `HireAdminController`
(`release` maps to `adminSettle`, `refund` and `rework` require a `note`;
`settle-offline` accepts an optional `note` for the audit trail).
The remaining rows (`adjustments`, commission override, unblock, metrics) are
available through the web admin console only and still need JSON endpoints.

---

## 5. Error catalog

| HTTP | `error.code` | Meaning |
|---|---|---|
| 400 | `bad_request` | malformed payload |
| 401 | `unauthenticated` | missing/expired token |
| 403 | `not_participant` | caller is not customer, assigned pro, or admin |
| 403 | `not_offer_recipient` | creator tried to accept their own offer |
| 404 | `not_found` | wrong id or id not scoped to the route |
| 409 | `invalid_state` | transition not allowed from the current state |
| 409 | `request_locked` | request left `open` while accepting |
| 409 | `offer_not_pending` | offer already decided |
| 409 | `commission_limit_reached` | professional blocked for commission debt |
| 409 | `already_reviewed` | duplicate review for invoice |
| 409 | `invoice_not_payment_sent` | professional confirmed before customer sent |
| 409 | `use_session_endpoint` | one-off alias used on a recurring job |
| 409 | `use_offer_flow` | legacy `/status` accept used on a postpaid job |
| 410 | `offer_expired` | TTL elapsed |
| 410 | `request_expired` | request expired |
| 422 | `validation_error` | field errors in `details` |
| 422 | `insufficient_wallet` | fee/invoice exceeds balance |
| 422 | `schedule_invalid` | session times invalid or in the past |
| 422 | `hours_required` | hourly completion without hours |
| 422 | `session_cap_reached` | more than 52 sessions |
| 429 | `too_many_requests` | rate limit |
| 500 | `server_error` | unhandled; correlation id in `details.correlation_id` |

---

## 6. Realtime events

Broadcast after commit, wrapped in `BroadcastsSafely`.

| Event | Channel | Payload |
|---|---|---|
| `hire.request.updated` | `private-hire.request.{id}` | existing fields + `status`, `sessions_total`, `sessions_settled` |
| `hire.offer.updated` | conversation channel | `offer_id`, `request_id`, `status`, `message_id`, `actor_id` |
| `hire.session.updated` | `private-hire.request.{id}` | `session_id`, `sequence`, `status`, `amount` |
| `hire.invoice.updated` | `private-hire.request.{id}` + private user channel | `invoice_id`, `status`, `channel`, `amount` |
| `hire.wallet.updated` | private user channel | `balance`, `currency`, `reason` |

New chat card messages are also delivered through the existing `MessageSent` event, so the receiver sees the card without an extra fetch. The `offer.updated` event only changes the card's action state.

---

## 7. End-to-end sequences

### 7.1 Post → apply → negotiate → lock

```mermaid
sequenceDiagram
    autonumber
    actor C as Customer
    actor P as Professional
    participant API as API
    participant W as Wallet ledger
    participant DB as MySQL
    participant N as Push

    C->>API: POST /hire/requests (Idempotency-Key)
    API->>W: debit posting fee (hire_posting)
    API->>DB: insert request + payment + event (tx)
    API-->>C: 201 request, wallet balance
    API->>N: notify nearby professionals

    P->>API: POST /hire/requests/{id}/apply
    API->>DB: insert application + conversation (tx)
    API->>N: notify customer
    API-->>P: 201 application + conversation

    P->>API: POST /hire/requests/{id}/offers
    API->>DB: insert offer + chat card (tx)
    API-->>P: 201 offer pending
    API-->>C: realtime hire.offer.updated + push

    C->>API: POST /hire/offers/{id}/accept
    API->>DB: lock request+offer, reject others, generate sessions (tx)
    API-->>C: 200 request in_progress + sessions
    API->>N: notify professional + rejected applicants
    API-->>P: realtime request/session/offer updates
```

### 7.2 One-off completion and settlement

```mermaid
sequenceDiagram
    autonumber
    actor P as Professional
    actor C as Customer
    participant API as API
    participant W as Wallet ledger

    P->>API: POST /sessions/{id}/start
    P->>API: POST /sessions/{id}/complete (notes, evidence)
    API-->>C: push "work completed — inspect"
    C->>API: POST /sessions/{id}/approve
    API-->>C: 200 invoice issued (15,000 gross, 1,500 fee)
    C->>API: POST /invoices/{id}/pay {channel: wallet}
    API->>W: debit customer 15,000 -> hire_clearing
    API-->>P: push "payment sent — confirm receipt"
    P->>API: POST /invoices/{id}/confirm-received
    API->>W: credit pro 13,500; move 1,500 to platform revenue
    API-->>C: 200 paid, rating_due = true
    C->>API: POST /hire/reviews
    API-->>C: 201 aggregate updated
```

### 7.3 Recurring session lifecycle

```mermaid
sequenceDiagram
    autonumber
    participant P as Professional
    participant API as API
    participant C as Customer

    Note over API: 10 sessions generated at offer acceptance
    loop Each session
        P->>API: start -> complete
        C->>API: approve (or request rework)
        Note over API: invoice issued for session (or milestone)
        C->>API: pay (cash/kpay/wave/wallet)
        P->>API: confirm received
        Note over API: commission collected; session settled
        C->>API: rating prompt (mandatory overlay)
    end
    Note over API: all sessions settled -> request completed
```

---

## 8. Webhook / third-party channel note

Cash, KPay and Wave Money are **declared** payments, not gateway callbacks. The customer asserts "sent", the professional asserts "received". No webhook is required. If a formal KPay/Wave merchant integration is added later:

1. the gateway callback writes `payments.gateway_reference`, `status = succeeded`, `paid_at`;
2. the professional confirmation remains required for settlement (dual confirmation is a product rule, not a payment rule);
3. a mismatch between callback and declaration opens a `payment_mismatch` admin case.
