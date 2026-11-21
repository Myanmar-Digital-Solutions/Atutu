# HireMe v2 — Architecture, Money Flow & Rollout

**Status:** design specification, ready to implement.
**Companion files:** [schema](01-schema.sql) · [API + state machines](02-api-state-machine.md) · [mobile UX](03-mobile-ux.md)

---

## 1. Scope and how it maps to this codebase

The existing HireMe module implements a **bid + escrow** flow:

- customer posts (`hire_service_requests`)
- professionals bid (`hire_bids`)
- customer accepts a bid, and the customer's wallet is **debited immediately** into `hire_clearing`
- professional completes → invoice is auto-paid and the payout is credited

The target product changes three fundamentals:

1. **Posting fee**, not escrow, is charged at post time.
2. Negotiation happens through **interactive offer cards in chat**, and accepting one **atomically locks** the request.
3. Money moves **after** customer approval through a **dual-confirmation** settlement (customer "Payment Sent" → professional "Payment Received"), with commission taken at settlement. Recurring jobs settle per session or per milestone.

Because the app already has stable chat, wallet, ledger, notification, payment and admin infrastructure, the design **extends** those tables rather than creating parallel ones.

| Requested entity | Implemented as | Why |
|---|---|---|
| `hireme_requests` | `hire_service_requests` (extended) | Existing module, admin screens and tests already use it |
| `chat_messages` | `messages` (`type = 'hire_offer'`, `reference` → offer) | Reuses `SpecialMessageService`, reactions, read receipts, realtime |
| `chat_offers` | `hire_offers` (new) | New domain object |
| `job_sessions` | `hire_job_sessions` (new) | One-off jobs get exactly one row, so one code path |
| `payments` | `payments` + `hire_invoices` + `hire_invoice_sessions` | `payments` is channel-agnostic; invoices are per settlement |
| `ratings` | `hire_reviews` (extended) | Existing rating aggregate on `hire_profiles` |

Existing files this design touches:

- `app/Modules/HireMe/Services/HireMeService.php` — split into `OfferService`, `SessionService`, `SettlementService`, `HireReviewService`; keep a thin facade.
- `app/Modules/HireMe/Models/HireServiceRequest.php` — statuses widened.
- `app/Modules/HireMe/Http/Controllers/*` — new endpoints.
- `app/Modules/Wallet/Services/WalletService.php` — two new reasons (`hire_posting`, `hire_posting_refund`).
- `app/Modules/Chat/Services/SpecialMessageService.php` — `hire_offer` card messages.
- `config/atutu.php` → `hire_me` — new knobs.
- `routes/api.php` — `/api/v1/hire/*` routes.
- `docs/openapi.yaml` — contract.

**Nothing in this design requires a new microservice.** All money movements already flow through `WalletService` and its double-entry `wallets` / `wallet_transactions` ledger.

---

## 2. Domain model

```mermaid
erDiagram
    users ||--o| hire_profiles : "professional profile"
    users ||--o{ hire_service_requests : "posts (customer)"
    hire_service_requests ||--o{ hire_bids : "applications"
    hire_service_requests ||--o{ hire_offers : "negotiation"
    hire_service_requests ||--o| hire_offers : "accepted_offer_id"
    conversations ||--o{ messages : "chat"
    hire_offers ||--o| messages : "card"
    hire_offers ||--o{ hire_job_sessions : "generates"
    hire_service_requests ||--o{ hire_job_sessions : "has"
    hire_service_requests ||--o{ hire_invoices : "settlements"
    hire_invoices ||--o{ hire_invoice_sessions : "covers"
    hire_job_sessions ||--o| hire_invoice_sessions : "billed once"
    hire_invoices ||--o{ payments : "subject (morph)"
    hire_invoices ||--o| hire_reviews : "rated once"
    hire_profiles ||--o{ hire_reviews : "aggregate"
```

Key rules encoded in the schema:

- `hire_offers.accepted_request_id` is a **stored generated column** with a unique index. The database itself refuses a second accepted offer for a request, even if two API workers race.
- `hire_service_requests.accepted_offer_id` is unique and nullable, giving the same guarantee from the request side.
- `hire_invoice_sessions.session_id` is unique: a session can never be billed twice.
- `hire_reviews.invoice_id` is unique: one review per settlement.
- Every accepted offer creates **at least one** `hire_job_sessions` row. `one_off` and `hourly` create one; `recurring_session` creates `sessions_count` rows at acceptance.
- Financial rows are never deleted. Cancellations set status and timestamps.

---

## 3. Money model

### 3.1 Posting fee (at post time)

`POST /hire/requests` runs one transaction:

1. lock customer wallet
2. `WalletService::debit(customer, posting_fee, hire_posting)` → credits `platform_revenue`
3. insert request with `posting_fee`, `posting_fee_payment_id`
4. insert `payments` row: `gateway = 'wallet'`, `status = 'succeeded'`, `subject = request`, metadata `{purpose: hire_posting_fee}`
5. insert `hire_request_events` (`request.posted`)
6. commit, then notify nearby professionals and broadcast

If the wallet balance is insufficient the whole transaction rolls back and the API returns `422 insufficient_wallet` with `{required, balance, shortfall, top_up_url}`. The mobile client opens the wallet top-up sheet and retries with the same `Idempotency-Key`.

**Policy:** the posting fee is non-refundable once the post is published. `posting_fee_refund_window_minutes` (default `0`) can allow an automatic refund if the customer cancels before any application arrives. Refund is a `hire_posting_refund` credit from `platform_revenue`.

### 3.2 Wallet-funded invoice

At `POST /invoices/{id}/pay` with `channel = wallet`:

```
customer wallet  --debit hire_fare-->  hire_clearing
```

The invoice moves to `payment_sent`, `customer_sent_at = now()`, and the payment row is `pending` / `reported_at = now()`.

At `POST /invoices/{id}/confirm-received` (professional):

```
hire_clearing  --credit hire_earning-->  professional wallet (gross - commission)
hire_clearing  --recordHireFee------->   platform_revenue  (commission)
```

`WalletService::recordHireFee()` already exists for the second leg. The clearing account nets to zero for this invoice.

### 3.3 External channel (cash, KPay, Wave Money)

No customer wallet movement. The customer pays the professional directly and records a channel reference (and optional receipt image). At professional confirmation:

```
professional wallet  --debit hire_commission-->  platform_revenue
```

The professional has already received the gross amount outside the platform, so only the commission is charged. `WalletService::debit(..., allowNegative: true)` is used and the balance may go negative.

**Commission debt policy**

- `commission_credit_limit` (default `50000` ATT) defines how negative a professional wallet may go.
- Exceeding the limit is allowed at settlement (money is already with the professional; refusing would block the customer), but:
  - `hire_profiles.jobs_blocked_at` is set,
  - the professional cannot create/accept new offers,
  - `POST /hire/offers` and `accept` return `409 commission_limit_reached` with a top-up CTA,
  - a notification and admin alert are emitted.
- Any wallet top-up or future payout automatically unblocks the profile when balance ≥ 0. A scheduled job reconciles blocks.

### 3.4 Commission calculation

- Commission rate is resolved in this order:
  1. `hire_profiles.commission_bps` (admin override)
  2. `config('atutu.hire_me.commission_bps')` (default `1000` = 10%)
- The rate is **snapshotted** onto the invoice (`commission_bps`) at issuance, so later configuration changes never alter in-flight invoices.
- `platform_fee = intdiv(subtotal * bps + 5000, 10000)` — round half-up, integer only.
- `professional_payout = subtotal - platform_fee`.
- Commission base is the service subtotal. Tips, if added later, must be excluded explicitly.

### 3.5 Hourly jobs

- Offer stores `price` = hourly rate, `estimated_hours`, `total_amount` = estimate.
- Professional marks completion with `hours_worked`.
- On customer approval the invoice line is `rate × hours_worked`; the approval screen shows the amount **before** the customer taps "Approve & Pay", so the approval is the consent.
- If the customer disputes the hours, they request rework; no invoice is issued. Repeated abuse is visible in `hire_request_events` and admin reports.

### 3.6 Recurring sessions and milestones

- Offer stores `price` = per-session price, `sessions_count`, `session_duration_minutes`, `recurrence`.
- On acceptance the server generates `sessions_count` rows (max 52).
- `settlement_plan = per_session` (default): each approved session produces its own invoice and its own dual confirmation.
- `settlement_plan = milestone`: sessions are grouped in chunks of `milestone_size`; each session is approved individually, but one invoice is issued when every session of the current milestone is approved. The last chunk may be smaller.
- Money is **never** collected upfront for the full course.

### 3.7 Ledger entry matrix

| Moment | Customer wallet | Professional wallet | System leg |
|---|---|---|---|
| Post request | `-posting_fee` (`hire_posting`) | — | `+` `platform_revenue` |
| Posting fee refund | `+posting_fee` (`hire_posting_refund`) | — | `-` `platform_revenue` |
| Wallet invoice "Payment Sent" | `-total` (`hire_fare`) | — | `+` `hire_clearing` |
| Wallet settlement | — | `+payout` (`hire_earning`) | clearing `-payout`, clearing `-fee` → `platform_revenue` |
| External settlement | — | `-fee` (`hire_commission`) | `+` `platform_revenue` |
| Wallet refund (admin, pre-settlement) | `+total` (`hire_refund`) | — | `-` `hire_clearing` |
| Escrow legacy release | — | `+payout` (`hire_earning`) | clearing → revenue (unchanged) |

New wallet constants required in `app/Modules/Wallet/Models/WalletTransaction.php`:

```php
public const REASON_HIRE_POSTING = 'hire_posting';
public const REASON_HIRE_POSTING_REFUND = 'hire_posting_refund';
```

and in `WalletService::REASON_ACCOUNTS`:

```php
WalletTransaction::REASON_HIRE_POSTING => self::ACCOUNT_PLATFORM_REVENUE,
WalletTransaction::REASON_HIRE_POSTING_REFUND => self::ACCOUNT_PLATFORM_REVENUE,
```

### 3.8 Refunds and cancellation

| Stage | Customer cancels | Professional cancels |
|---|---|---|
| `open` | allowed; posting fee refund only inside configured window | n/a |
| `in_progress`, session not started | allowed before `cancellation_hours`; otherwise a no-charge cancellation with an event | allowed; `cancelled_jobs++`, customer notified |
| session `in_progress` | dispute, not cancel | dispute, not cancel |
| invoice `payment_sent` | cannot cancel; dispute | cannot cancel; dispute |
| invoice `paid` | admin refund only | admin refund only |

Cancellation of one recurring session does not cancel the engagement. Cancelling the request cancels all non-terminal sessions. Wallet money already captured can only be refunded automatically **before** professional confirmation; afterwards an admin adjustment is required.

---

## 4. Invariants and concurrency

These are the rules every implementation PR must preserve.

| ID | Invariant |
|---|---|
| INV-1 | A request has at most one accepted offer, at any time, under any concurrency. |
| INV-2 | Accepting an offer rejects every other pending offer and application for that request in the same transaction. |
| INV-3 | A session belongs to at most one invoice (`hire_invoice_sessions.session_id` unique). |
| INV-4 | An invoice is settled exactly once; repeat `confirm-received` calls are idempotent and return the settled state. |
| INV-5 | Customer wallet is debited for a wallet invoice exactly once, keyed by the payment row + `Idempotency-Key`. |
| INV-6 | Commission is computed from the snapshot `commission_bps` on the invoice, never from live config. |
| INV-7 | A review is written at most once per invoice; the profile aggregate is recomputed from `hire_reviews` in the same transaction. |
| INV-8 | Financial records are immutable after settlement except for admin reversal, which writes compensating ledger entries. |
| INV-9 | Every state transition writes a `hire_request_events` row with actor, correlation id and IP. |
| INV-10 | Broadcasts and push notifications happen **after** commit and can never fail the write (`BroadcastsSafely`). |
| INV-11 | Lock order is always: request → invoice → sessions (ascending id) → wallets (ascending id) → payment. |
| INV-12 | No float money. All amounts are integer minor units. |

### 4.1 Accept offer — reference transaction

```php
DB::transaction(function () use ($requestId, $offerId, $actor) {
    $request = HireServiceRequest::whereKey($requestId)->lockForUpdate()->firstOrFail();
    $offer   = HireOffer::whereKey($offerId)->lockForUpdate()->firstOrFail();

    // Guards
    if ($offer->status !== 'pending')            abort(409, 'offer_not_pending');
    if ($offer->expires_at?->isPast())           abort(410, 'offer_expired');
    if ($request->status !== 'open')             abort(409, 'request_locked');
    if ($request->accepted_offer_id !== null)    abort(409, 'request_locked');
    if (! $offer->isAcceptableBy($actor))        abort(403);

    // Snapshot the deal on the request. Unique index is the last line of defence.
    $request->forceFill([
        'professional_id'   => $offer->professional_id,
        'hire_profile_id'   => $offer->hire_profile_id,
        'accepted_offer_id' => $offer->id,
        'conversation_id'   => $offer->conversation_id,
        'job_type'          => $offer->job_type,
        'agreed_amount'     => $offer->total_amount,
        'agreed_terms'      => $offer->termsSnapshot(),
        'status'            => 'in_progress',
        'agreed_at'         => now(),
        'sessions_total'    => $offer->job_type === 'recurring_session' ? $offer->sessions_count : 1,
        'locked_at'         => now(),
    ])->save();

    HireOffer::where('request_id', $request->id)
        ->whereKeyNot($offer->id)
        ->where('status', 'pending')
        ->update(['status' => 'rejected', 'rejected_at' => now(), 'rejection_reason' => 'another_offer_accepted']);

    HireBid::where('service_request_id', $request->id)
        ->where('status', 'pending')
        ->update(['status' => 'rejected', 'responded_at' => now(), 'rejected_reason' => 'another_offer_accepted']);

    $offer->forceFill([
        'status' => 'accepted', 'accepted_at' => now(), 'accepted_by' => $actor->id,
    ])->save();

    $sessions = $this->sessions->generateForOffer($request, $offer); // 1 or N rows
    $request->forceFill(['active_session_id' => $sessions->first()->id])->save();

    $this->events->record($request, $actor, 'offer.accepted', ..., ['offer_id' => $offer->id]);

    return compact('request', 'offer', 'sessions');
});
// after commit: SpecialMessageService card status update, notifications, HireRequestUpdated
```

The generated unique column raises `QueryException` 1062 if another worker won the race; catch it and return `409 request_locked`. The two-phase guard (row lock + unique index) is deliberate.

### 4.2 Settlement — reference transaction

```php
DB::transaction(function () use ($invoiceId, $actor) {
    $invoice = HireInvoice::whereKey($invoiceId)->lockForUpdate()->firstOrFail();

    if ($invoice->professional_received_at !== null) {
        return $invoice; // idempotent replay
    }
    if ($invoice->status !== 'payment_sent') abort(409, 'invoice_not_payment_sent');
    if ($invoice->professional_id !== $actor->id) abort(403);

    $sessions = HireJobSession::whereIn('id', $invoice->sessionIds())
        ->orderBy('id')->lockForUpdate()->get();

    $commission = intdiv($invoice->subtotal * $invoice->commission_bps + 5000, 10000);
    $payout     = $invoice->subtotal - $commission;

    if ($invoice->payment_channel === 'wallet') {
        $this->wallets->credit($invoice->professional, $payout, REASON_HIRE_EARNING, $invoice, ...);
        $this->wallets->recordHireFee($commission, $invoice, ...);
    } else {
        $this->wallets->debit($invoice->professional, $commission, REASON_HIRE_COMMISSION, $invoice, ..., allowNegative: true);
        $this->enforceCommissionLimit($invoice->professional);
    }

    $invoice->forceFill([
        'status' => 'paid',
        'platform_fee' => $commission,
        'professional_payout' => $payout,
        'commission_status' => 'collected',
        'commission_collected_at' => now(),
        'professional_received_at' => now(),
        'paid_at' => now(),
    ])->save();

    $invoice->payment->forceFill([
        'status' => 'succeeded',
        'confirmed_at' => now(),
        'confirmed_by' => $actor->id,
        'paid_at' => now(),
    ])->save();

    foreach ($sessions as $session) {
        $session->forceFill(['status' => 'settled', 'settled_at' => now()])->save();
    }

    $this->requests->incrementSettled($invoice->serviceRequest, $sessions->count());
    $this->requests->recomputeStatus($invoice->serviceRequest); // counters first
    $this->events->record($invoice->serviceRequest, $actor, 'payment.received', ...);
    // rating_due is projected when the last billable session settles
});
```

### 4.3 Idempotency

Use the existing `idempotent` middleware (`app/Modules/Shared/Http/Middleware/HandleIdempotencyKey.php`) on:

- `POST /hire/requests`
- `POST /hire/offers`
- `POST /hire/offers/{id}/accept`
- `POST /hire/invoices/{id}/pay`
- `POST /hire/invoices/{id}/confirm-received`
- `POST /hire/reviews`

Mobile clients generate one key per user action and retry with the same key after network failures. The middleware requires 8–128 chars and rejects key reuse with a different payload.

---

## 5. Configuration

Add to `config/atutu.php` under `hire_me`:

```php
'posting_fee'                     => (int) env('ATUTU_HIRE_ME_POSTING_FEE', 1000),
'posting_fee_refund_window_minutes' => (int) env('ATUTU_HIRE_ME_POSTING_FEE_REFUND_WINDOW', 0),
'commission_bps'                  => (int) env('ATUTU_HIRE_ME_COMMISSION_BPS', 1000),
'commission_credit_limit'         => (int) env('ATUTU_HIRE_ME_COMMISSION_CREDIT_LIMIT', 50000),
'offer_ttl_minutes'               => (int) env('ATUTU_HIRE_ME_OFFER_TTL', 1440),
'offer_rate_limit_per_hour'       => (int) env('ATUTU_HIRE_ME_OFFER_RATE_LIMIT', 10),
'max_sessions_per_offer'          => (int) env('ATUTU_HIRE_ME_MAX_SESSIONS', 52),
'max_hours_per_session'           => (int) env('ATUTU_HIRE_ME_MAX_HOURS', 12),
'auto_approve_hours'              => (int) env('ATUTU_HIRE_ME_AUTO_APPROVE_HOURS', 0), // 0 = off
'payment_confirmation_hours'      => (int) env('ATUTU_HIRE_ME_PAYMENT_CONFIRM_HOURS', 48),
'rating_required'                 => (bool) env('ATUTU_HIRE_ME_RATING_REQUIRED', true),
'payment_channels'                => ['cash', 'kpay', 'wave_money', 'wallet'],
'review_tags'                     => [
    'service' => ['punctual', 'expert', 'fair_price', 'clean_work', 'friendly', 'professional'],
    'tutoring' => ['knowledgeable', 'patient', 'clear_explanation', 'punctual', 'engaging', 'prepared'],
    'general' => ['punctual', 'fair_price', 'communicative', 'professional'],
],
```

`GET /hire/meta` exposes the safe subset (fee, commission, channels, tags, job types) so the mobile app never hardcodes them. Admin-editable overrides should live in the existing `settings` table and be merged over config, with the invoice still snapshotting the final bps.

Keep the existing `commission_percent` for one release for old clients; new code reads `commission_bps` and falls back `commission_percent * 100`.

---

## 6. Background jobs

| Command | Schedule | Behaviour |
|---|---|---|
| `hire:expire-offers` | every minute | pending offers past `expires_at` → `expired`; card greyed; notify creator |
| `hire:expire-requests` | every 5 minutes | open requests past `expires_at` with no accepted offer → `expired`; reject pending applications/offers; notify customer |
| `hire:session-reminders` | every 15 minutes | push at T-24h and T-1h for `scheduled` sessions |
| `hire:auto-approve` | hourly | if `auto_approve_hours > 0`, approve `work_completed` sessions older than the window (event actor = system) |
| `hire:payment-reminders` | hourly | remind professional to confirm after 24h; remind customer after 72h |
| `hire:reconcile-ratings` | nightly | recompute `rating_avg` / `ratings_count` from `hire_reviews`; repair drift |
| `hire:reconcile-commissions` | nightly | find paid invoices with `commission_status = pending`, settle or alert |

All jobs must be idempotent and use `withoutOverlapping()`.

---

## 7. Notifications and realtime

Push/in-app go through `NotificationService::notify()` / `notifyMany()`; realtime goes through Laravel broadcasting (Reverb).

| Event | Recipient | Type | Payload |
|---|---|---|---|
| request published | nearby pros | `hire.request_nearby` | `service_request_id`, `profession`, `budget_min` |
| application received | customer | `hire.application_received` | `request_id`, `application_id`, `professional_id` |
| offer card sent | counterparty | `hire.offer_received` | `offer_id`, `conversation_id`, `message_id`, `request_id` |
| offer accepted | both + losing applicants | `hire.offer_accepted` / `hire.offer_rejected` | `offer_id`, `request_id` |
| work completed | customer | `hire.work_completed` | `request_id`, `session_id`, `invoice_pending: false` |
| rework requested | professional | `hire.rework_requested` | `request_id`, `session_id`, `reason` |
| invoice issued | customer | `hire.invoice_issued` | `invoice_id`, `amount`, `due_at` |
| payment sent | professional | `hire.payment_sent` | `invoice_id`, `channel` |
| payment received | customer | `hire.payment_received` | `invoice_id`, `rating_due` |
| commission collected | professional | `hire.commission_collected` | `invoice_id`, `fee`, `wallet_balance` |
| review received | professional | `hire.review_received` | `review_id`, `rating` |
| commission debt | professional + admins | `hire.commission_limit` | `balance`, `limit` |

Realtime channels:

- `private-hire.request.{requestId}` — existing `HireRequestUpdated` (`ShouldBroadcastNow`).
- `private-hire.profession.{profession}` — new-request fan-out (already implemented).
- conversation channel used by chat (`BroadcastsToConversation`) — add `HireOfferUpdated` with `{offer_id, status, message_id, request_id}`.
- private user channel for cross-device sync of wallet/rating.

Payloads must not include the exact address, phone number or receipt URL. Those are fetched from the authenticated detail endpoint.

New event classes:

- `HireOfferUpdated` — offer status changes.
- `HireSessionUpdated` — session status changes.
- `HireInvoiceUpdated` — invoice/payment status changes.

All are broadcast **after** commit and wrapped with `BroadcastsSafely`.

---

## 8. Admin surface

Existing admin controllers live in `app/Http/Controllers/Admin`. Add:

- **Commission settings** — global bps, per-profession override, per-professional override, credit limit. Writes `settings` + audit log.
- **Dispute queue** — filter `hire_invoices.status = disputed`; actions: `release` (confirm as paid), `refund` (wallet reversal if captured), `rework` (reopen session), `void` (no charge).
- **Posting-fee waivers** — per user/profession promo, with expiry.
- **Payment review** — manual receipt verification for KPay/Wave (reuses `payments.review_note`, `reviewed_by`).
- **Review moderation** — hide (`hidden_at`), reply as support; aggregate must be recomputed after hide.
- **Stuck settlements** — paid externally but commission not collected; manual adjustment with reason.
- **Metrics** — posting fee revenue, commission revenue, offer acceptance rate, time-to-accept, per-session settlement latency, dispute rate, rating distribution.

Admin actions must be logged in `audit_logs` and, where they touch a job, in `hire_request_events`.

---

## 9. Rollout plan

**Phase 0 — schema (additive, safe)**
Run the DDL. All new columns are nullable/defaulted. Existing escrow jobs continue to work; `payment_timing` backfills to `escrow` for held jobs. Add wallet reasons/constants.

**Phase 1 — server capabilities behind a flag**
Implement offer, session and settlement services. `POST /hire/requests` still works as before. Expose `meta.features.chat_offers = true` only in staging. Keep `HireMeService::acceptBid()` for legacy escrow requests; new requests get `payment_timing = postpaid` and cannot use the old accept endpoint (`409 use_offer_flow`).

**Phase 2 — mobile rollout**
Ship the offer card, session screens, invoice sheet and rating modal. Gate UI on `meta.features`. Old app builds continue to see bids; server keeps responding.

**Phase 3 — posting fee**
Enable `posting_fee > 0` once the wallet top-up funnel is measured. Announce the fee in the post confirmation screen before charging.

**Phase 4 — retire escrow**
When no non-terminal `payment_timing = escrow` rows remain, remove the escrow branch and the old bid-accept endpoint. Keep historical invoices read-only.

**Data migration**

- Existing `hire_bids` → applications; no rewrite needed.
- Existing accepted bids → `accepted_offer_id = NULL`; the request remains on the legacy path.
- Existing invoices get `sequence = 1`.
- Existing reviews keep `invoice_id = NULL`; they still count toward aggregates.
- Do **not** synthesize offers for historical jobs; the audit would be false.

**Rollback**

Schema changes are additive; the old code ignores new columns. The only irreversible step is enabling the posting fee, so gate it with config/env. Keep `payment_timing` values and old endpoints for one release cycle.

---

## 10. Security, privacy and operations

- **Authorization:** every endpoint resolves the request/invoice/offer and checks the caller is the customer, the assigned professional, or an admin. Never trust `role` from the client. Chat offer endpoints additionally verify conversation membership.
- **Address privacy:** the public feed must expose only an approximate area and distance; the exact address/coordinates go to the customer and the assigned professional after acceptance. **The current `HireRequestResource` gives the exact address to every approved professional** (`$canSeeLocation = $isParticipant || $viewerProfile->isApproved()`), so this must be tightened as part of the change, not copied forward.
- **Offer abuse:** rate-limit offer creation per user/request (`throttle:hire-offers`), cap pending offers per request (e.g. 5), and require a pending application for professionals who initiate an offer.
- **Receipts:** store on the private disk (`atutu.conversations.media_disk`), serve through short-lived signed URLs; never inline base64 in the database.
- **Money:** integer only; server time only; never accept client-computed totals. Recompute on the server from the offer snapshot.
- **Audit:** `hire_request_events` with `correlation_id` (ULID), `ip_address`, actor and JSON payload. Correlation id is generated per request and returned as `X-Correlation-Id`.
- **Observability:**
  - counters: `hire.posting_fee.collected`, `hire.offer.created`, `hire.offer.accepted`, `hire.session.completed`, `hire.invoice.settled`, `hire.commission.collected`
  - histograms: time-to-accept, time-to-confirm, session-to-settlement
  - gauges: open disputes, stuck `payment_pending` > 72h, blocked professionals
  - alerts: settlement failure, negative wallet beyond limit, broadcast failure rate
- **Retention:** keep financial rows forever; anonymize chat/evidence per existing privacy policy; soft-delete attachments only after the retention window.
- **Time zone:** store UTC `DATETIME`; render `Asia/Yangon`. Recurrence generation must be timezone-aware (Myanmar has no DST today, but do not hardcode the offset).

---

## 11. Test plan

**Unit**
- commission rounding at boundaries (0, 1, 9999 bps, half-up).
- recurrence generation: weekly Mon/Thu × 10, explicit dates, month boundary, max 52, timezone.
- session amount: one-off, recurring, hourly with decimals.
- status priority function for every combination of session states.

**Feature (HTTP, database)**
- post with sufficient/insufficient wallet; retry with same idempotency key charges once.
- apply → conversation created → customer notified.
- create offer as pro/customer; validation of job-type-specific fields.
- **concurrent accept:** two workers accept different offers; exactly one 201, one 409; one accepted offer in DB; all other offers/applications rejected.
- accept expired offer → 410.
- accept by non-counterparty → 403.
- one-off: start → complete → approve → wallet pay → confirm → paid + rating_due.
- recurring 10 sessions: generate 10 rows, per-session settle, request completes only after the last.
- rework loop: complete → rework → complete → approve.
- external cash: commission debited, wallet negative, jobs blocked past limit, top-up unblocks.
- duplicate confirm-received returns the same state and moves no money.
- review aggregate after hide/recompute; duplicate review → 409.
- dispute blocks settlement until admin action.
- cancellation windows and posting-fee refund flag.

**Contract**
- OpenAPI schema validation in CI.
- Response envelope matches `/api/v1` middleware.

**Failure injection**
- broadcast throws → write still commits.
- notification throws → write still commits.
- DB deadlock retry on accept/settlement.

---

## 12. Implementation map

| Concern | New/changed file |
|---|---|
| Offer lifecycle | `app/Modules/HireMe/Services/OfferService.php` |
| Session generation/transition | `app/Modules/HireMe/Services/SessionService.php` |
| Invoice + dual confirmation + commission | `app/Modules/HireMe/Services/SettlementService.php` |
| Rating aggregate | `app/Modules/HireMe/Services/HireReviewService.php` |
| Posting fee | `HireMeService::createRequest()` + `WalletService` reasons |
| Models | `HireOffer`, `HireJobSession`, `HireInvoiceSession`; extend `HireServiceRequest`, `HireInvoice`, `HireReview` |
| Events | `HireOfferUpdated`, `HireSessionUpdated`, `HireInvoiceUpdated` |
| Controllers | `HireOfferController`, `HireSessionController`, `HirePaymentController`, `HireReviewController` |
| Routes | `routes/api.php` under the `hire` prefix |
| Config | `config/atutu.php` → `hire_me` |
| Jobs | `app/Modules/HireMe/Console/Commands/*` |
| Tests | `tests/Feature/HireMe/*`, `tests/Unit/HireMe/*` |
| Docs | `docs/openapi.yaml`, this folder |
