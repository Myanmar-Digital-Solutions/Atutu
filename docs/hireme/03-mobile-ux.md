# HireMe v2 — Mobile UX & State Workflow

**Platform:** Atutu App (Flutter). Everything below is API-driven; no business rule is hardcoded in the client.
**Companion files:** [architecture](00-architecture.md) · [schema](01-schema.sql) · [API](02-api-state-machine.md)

---

## 1. Principles

1. **The chat is the negotiation room.** No price is ever "typed into chat" as the source of truth. A price becomes real only when it is an offer card that the counterparty accepts.
2. **One primary action per screen.** The app always tells the user whose turn it is: `next_action` from the API drives the button.
3. **Money is explicit before commitment.** Fee, commission and net payout are shown before posting, before accepting an offer, and before paying.
4. **No dead ends.** Every state has a clear next step, including rejected/expired offers, rework loops and disputed payments.
5. **Optimistic UI is banned for money.** Buttons disable immediately, then wait for the server; divergence triggers a refetch, never a local guess.

---

## 2. Navigation map

```
HireMe tab
├── Customer home
│   ├── Post a request ──> Post form ──> Fee confirmation ──> Request detail
│   ├── My requests ──> Request detail ──> Chat / Timeline / Sessions
│   └── Chat list ──> Conversation (offer cards)
├── Professional home
│   ├── Nearby requests ──> Request detail ──> Apply ──> Chat
│   ├── My jobs ──> Job detail (one-off / recurring)
│   └── Chat list
├── Invoices ──> Invoice detail ──> Pay / Confirm / Rate
└── Profile ──> Professional profile, reviews, earnings, commission
```

Deep links:

| Push type | Opens |
|---|---|
| `hire.offer_received` | conversation at the card message |
| `hire.work_completed` | customer request detail → inspection sheet |
| `hire.payment_sent` | professional invoice detail → confirm sheet |
| `hire.payment_received` | rating modal for the invoice |
| `hire.session_reminder` | session detail |

---

## 3. Customer: post a request

**Step 1 — Form**

- Profession picker (from `meta.professions`).
- Job type segmented control: **One-off · Recurring · Hourly**. Shows an example under each: "Aircon repair", "Tutoring 10 sessions", "Consulting per hour".
- Title, description, budget range (ATT), urgency, preferred date/time, address with map pin.
- A persistent footer shows: `Posting fee 1,000 A · Wallet balance 25,000 A`.
- If balance is insufficient, the primary button becomes **Top up wallet** and the fee line turns amber.

**Step 2 — Review sheet (before charge)**

```
┌────────────────────────────────────────┐
│ Review your request                    │
│ Aircon repair — bedroom unit           │
│ One-off · 30,000–50,000 A · Today     │
│                                        │
│ Posting fee              1,000 A      │
│ Wallet balance          25,000 A      │
│ Balance after posting   24,000 A      │
│                                        │
│ Nearby aircon technicians will be      │
│ notified immediately.                  │
│                                        │
│ [ Post request — 1,000 A ]            │
└────────────────────────────────────────┘
```

- The button text includes the fee, so the charge is never a surprise.
- One `Idempotency-Key` is generated when the sheet opens and reused on retries.
- On `201`: success toast "Posted · 12 professionals nearby", navigate to request detail.
- On `422 insufficient_wallet`: open the wallet top-up sheet with the shortfall pre-filled; return and retry with the same key.
- Do not allow pull-to-refresh to resubmit; disable the button after the first tap.

---

## 4. Professional: browse and apply

**Feed card**

```
┌────────────────────────────────────────┐
│ Aircon repair — bedroom unit      Today│
│ Mechanic · 1.8 km · 30k–50k A        │
│ "Unit runs but does not cool..."       │
│ 3 applicants                      →    │
└────────────────────────────────────────┘
```

- Exact address and customer phone are hidden until the request is assigned.
- Distance and approximate area only.
- Pull-to-refresh and infinite scroll via `before_id`.

**Apply sheet**

- Indicative amount (pre-filled from the budget midpoint), ETA, short message.
- Copy: "This is an expression of interest. The final price is agreed in chat with an offer card."
- On success: open the conversation; the customer gets a push. The pro sees an **Offer** action in the chat composer.

---

## 5. Chat + offer creation

### 5.1 Composer

The composer gains a **Create offer** pill above the text input when:

- the viewer is the customer and the request is `open`, or
- the viewer is an applicant professional and the request is still `open`.

It disappears when the request is `in_progress` with another professional, or once the viewer's request is locked.

### 5.2 Create offer sheet

Bottom sheet, scrollable, with a live summary. Fields change by job type.

```
┌────────────────────────────────────────┐
│ New offer                       Close  │
│ [ One-off ] [ Recurring ] [ Hourly ]   │
│                                        │
│ Price (total)            45,000 A     │
│ Date & time         Tue 10 Mar, 6:00 PM│
│ Duration                       2 hours │
│ Free cancellation          24h before  │
│ Terms (optional)                       │
│ ┌────────────────────────────────────┐ │
│ │ Includes gas refill, 30-day        │ │
│ │ workmanship warranty.              │ │
│ └────────────────────────────────────┘ │
│                                        │
│ Platform fee 10%          −4,500 A    │
│ You receive               40,500 A    │
│                                        │
│ [ Send offer ]                         │
└────────────────────────────────────────┘
```

**Recurring variant**

```
│ Price per session       15,000 A      │
│ Sessions                       10      │
│ Duration                    90 min     │
│ Repeat            Weekly · Wed & Sat   │
│ First session    Wed 11 Mar, 5:00 PM   │
│ Settlement       Per session ▾         │
│ Total            150,000 A            │
│ You receive      135,000 A (est.)     │
```

- "Per session" vs "Milestone of 5" selector. Milestone copy: "Student approves each class; you get paid after every 5 approved classes."
- A small schedule preview lists the first 3 generated dates and "… and 7 more". Tapping opens the full list, editable before sending (explicit dates replace the recurrence rule).
- Validation is inline: price > 0, sessions 1–52, start at least 30 minutes ahead, duration within limits.

**Hourly variant**

```
│ Hourly rate              8,000 A      │
│ Estimated hours                3       │
│ Estimated total         24,000 A      │
│ (final amount uses actual hours)       │
```

- The customer is warned: "You will see the actual hours before you approve payment."

**Send**

- One `Idempotency-Key` per sheet submission.
- On success the sheet closes, the card appears in the chat with a subtle send animation.
- If the pro already had a pending offer, the old card immediately flips to **Replaced by newer offer**.

---

## 6. Proposal card — anatomy and states

### 6.1 Anatomy (receiver, pending)

```
┌────────────────────────────────────────────┐
│  HIREME OFFER                    Pending   │
│                                            │
│  45,000 A                    One-off      │
│  Tue 10 Mar · 6:00–8:00 PM                 │
│  "Includes gas refill, 30-day warranty."   │
│                                            │
│  Pro receives 40,500 A after 10% fee      │
│                                            │
│  Expires in 23h 41m                        │
│                                            │
│  [ Decline ]            [ Accept offer ]   │
└────────────────────────────────────────────┘
```

Rules:

- The card is a **snapshot**. Later edits never mutate it; a new offer creates a new card.
- Only the counterparty sees Accept/Decline. The creator sees **Withdraw**.
- The card is not a normal bubble: full width, bordered surface, no text selection.
- The "Pro receives" line is shown only to the professional; the customer sees "Includes 10% platform fee" instead.
- A countdown ticks locally from `expires_at`; at 0 the card flips to **Expired** after the next server sync (never mutate to expired without server confirmation if the user taps Accept at the boundary — show a spinner and let the API decide).

### 6.2 State matrix

| Server status | Viewer | Card style | Primary action | Secondary | Notes |
|---|---|---|---|---|---|
| `pending` | receiver | accent border, "Pending" | **Accept offer** | Decline | countdown visible |
| `pending` | creator | neutral, "Waiting for reply" | **Withdraw** | — | no countdown action |
| `accepted` | both | green, "Hired" | **View job** | — | replaces actions; chat stays open |
| `rejected` | both | grey, "Declined" | — | Create new offer | reason if provided |
| `withdrawn` | both | grey, "Withdrawn" | — | Create new offer | creator label |
| `expired` | both | grey, "Expired" | — | Create new offer | "Offer expired" subtext |
| `superseded` | both | grey, "Replaced" | **View latest offer** | — | deep-links to newer card |
| any | both, request locked by another | grey, "Position filled" | **View job** (customer) | — | only for losing offers |

### 6.3 Accept flow

Tapping **Accept offer** opens a confirmation sheet, never an immediate API call:

```
┌────────────────────────────────────────┐
│ Accept this offer?                     │
│                                        │
│ 45,000 A · One-off                    │
│ Tue 10 Mar, 6:00–8:00 PM               │
│ Includes gas refill                    │
│                                        │
│ • No upfront payment                   │
│ • You approve the work before paying   │
│ • Other offers for this request will   │
│   be declined automatically            │
│                                        │
│ [ Cancel ]              [ Accept ]     │
└────────────────────────────────────────┘
```

On **Accept**:

1. button becomes a spinner, both actions disabled;
2. `POST /offers/{id}/accept` with an idempotency key;
3. on `200`: card flips to **Hired**, chat shows a system line "Deal locked · 45,000 A", the job screen opens automatically for the customer; the professional receives a push and their job list updates;
4. other offer cards in the same conversation flip to **Position filled**;
5. on `409 request_locked`: show "Someone else accepted an offer first", refetch the conversation and request, disable further accepts;
6. on `410 offer_expired`: flip card to Expired, offer "Create new offer";
7. on `409 commission_limit_reached`: show a professional-only sheet "Top up your wallet to accept new jobs" (the customer never sees commission debt).

Realtime: `hire.offer.updated` + `hire.request.updated` update the card and screen without a manual refresh. If the socket is down, a 30-second poll on the conversation covers the gap.

---

## 7. One-off job screen

### 7.1 Customer view

```
┌────────────────────────────────────────┐
│ Aircon repair — bedroom unit     In progress
│ Professional: Ko Aung · ★ 4.9 (47)     │
│ Tue 10 Mar, 6:00 PM · No. 12, Baho Rd  │
│                                        │
│  ● Offer accepted                      │
│  ● Professional started                │
│  ○ Work completed                      │
│  ○ Payment                             │
│  ○ Review                              │
│                                        │
│  [ Message ]        [ Call ]           │
└────────────────────────────────────────┘
```

When the professional marks complete, the customer's screen becomes the **inspection** state:

```
│ Work marked complete                   │
│ "Replaced capacitor, cleaned coils..." │
│ [photo] [photo]                        │
│                                        │
│ Not satisfied? Tap "Request rework"    │
│ and describe what needs fixing.        │
│                                        │
│ [ Request rework ]   [ Approve & pay ] │
```

- **Approve & pay** is the only path to the invoice.
- **Request rework** opens a text sheet; submit → session `rework_requested`, no invoice, pro notified.
- The customer can still open the original offer card to check the agreed terms.

### 7.2 Professional view

- **Start job** (enabled within 24h of the scheduled time).
- **Mark work completed** → sheet with notes, up to 6 photos, and (hourly) hours worked.
- After submitting: "Waiting for the customer to inspect. You'll be notified." The pro cannot edit the completion; if the customer requests rework, a **Resume work** button appears, then **Mark work completed** again.
- Payment waiting state: "Customer says payment sent. Confirm when you receive it." Button **Payment received** → confirmation sheet showing gross, commission and net:

```
│ You received              15,000 A     │
│ Platform fee (10%)        −1,500 A     │
│ Your payout               13,500 A     │
│                                        │
│ Cash payment — this fee will be        │
│ deducted from your Atutu wallet.       │
│                                        │
│ [ I have received it ]                 │
```

For wallet-funded jobs the sheet says "13,500 A will be added to your wallet."

---

## 8. Recurring job screen

```
┌────────────────────────────────────────┐
│ Grade 10 Maths — 10 sessions           │
│ ★ 4.9 · Tutor: Ma Thiri                │
│                                        │
│  ████████░░░░░░░░░░░░  3 of 10 settled │
│                                        │
│  Next session                          │
│  Sat 14 Mar · 5:00–6:30 PM             │
│  [ Start ] (pro) / [ Join chat ]       │
│                                        │
│  Sessions                              │
│  1  ✓ Settled            11 Mar        │
│  2  ✓ Settled            14 Mar        │
│  3  ● Awaiting payment   18 Mar  →     │
│  4  ○ Scheduled          21 Mar        │
│  …                                     │
│                                        │
│  [ Message ]                           │
└────────────────────────────────────────┘
```

- Each row opens the session sheet with its own actions and invoice.
- Customer sees **Approve** only on `work_completed` sessions; **Pay** on the invoice row.
- Professional sees **Start** / **Mark complete** per session.
- Milestone plan shows a milestone banner: "3 of 5 approved for this milestone · invoice after 5".
- The rating overlay appears after each settled invoice if `rating_required` is on; at minimum it is mandatory after the final settlement.

**Rework in recurring:** only the affected session goes back to `in_progress`; other sessions continue. Request status shows `in_progress`, not a global block.

---

## 9. Invoice and payment sheet

Opened from **Approve & pay** or the invoice list.

```
┌────────────────────────────────────────┐
│ Invoice HINV-000041-03                 │
│ Tutoring session 3 of 10               │
│                                        │
│ 1 × 15,000 A             15,000 A    │
│ Platform fee (10%, pro)    1,500 A    │
│ ───────────────────────────────────    │
│ Total to pay              15,000 A    │
│                                        │
│ Pay with                               │
│ ○ Cash                                 │
│ ○ KPay                                 │
│ ○ Wave Money                           │
│ ● Atutu Wallet (balance 25,000 A)     │
│                                        │
│ [ Payment sent ]                       │
└────────────────────────────────────────┘
```

Channel-specific fields:

- **Cash**: optional note. Copy: "Hand the cash to the professional, then tap Payment sent."
- **KPay / Wave Money**: transaction reference (required) + optional receipt photo. Copy: "Enter the last 6 digits or the transaction ID."
- **Wallet**: shows balance and post-payment balance; disabled if insufficient with a **Top up** link.

After **Payment sent**:

- Customer: "Waiting for the professional to confirm. Keep your receipt."
- Professional: push + invoice banner with **Payment received**.
- The customer can correct the reference while waiting (`PATCH /invoices/{id}/payment`), but the amount and channel fee are locked.

After confirmation:

- Customer: receipt screen, `rating_due: true`, rating overlay opens.
- Professional: "Payment confirmed · 13,500 A added" or "1,500 A commission deducted from your wallet" for external channels.
- If commission pushes the wallet past the credit limit: a professional-only banner "Top up to keep accepting jobs"; the job still completes.

---

## 10. Post-payment rating modal

### 10.1 Trigger

- Immediately after `confirm-received` for the customer, or on opening a job whose `rating_due` is true.
- One prompt per settled invoice. For recurring per-session settlement, show a light prompt per session and require the final one; this is configurable via `meta.rating_required`.
- If `rating_required` is true and this is the final invoice, the modal is non-dismissible (no X, back button intercepted). Otherwise, "Not now" is allowed and the job shows an **Unrated** badge.

### 10.2 Layout

```
┌────────────────────────────────────────┐
│              Rate Ko Aung              │
│         ★ ★ ★ ★ ★                      │
│        "Excellent"                     │
│                                        │
│ What went well?                        │
│ [Punctual] [Expert] [Fair price]       │
│ [Clean work] [Friendly] [Professional] │
│                                        │
│ Tell others more (optional)            │
│ ┌────────────────────────────────────┐ │
│ │                                    │ │
│ └────────────────────────────────────┘ │
│                                        │
│ [ Submit rating ]                      │
└────────────────────────────────────────┘
```

- Stars animate on tap; the label changes (`Poor`, `Fair`, `Good`, `Great`, `Excellent`).
- Tags are multi-select chips, max 6, from `meta.review_tags` by profession group.
- At 1–2 stars, the tag set changes to issue tags (optional): `Late`, `Unclear price`, `Did not finish`, `Unprofessional`.
- Dimensions are hidden by default behind "Add detail" (quality, communication, value), to keep the common path to one tap.
- Comment is optional, 2000 chars, no links.

### 10.3 Submit

1. Button disables, spinner.
2. `POST /hire/reviews` with an idempotency key.
3. Success: checkmark animation, "Thanks — your rating helps the community", then close and show the updated professional aggregate on the receipt.
4. On `409 already_reviewed`: close silently and mark rated (the other device won).
5. On network failure: keep the modal content, show an inline "Retry" (the stored values are not lost); if the app is killed, the draft is persisted locally keyed by invoice id.
6. After submit, `rating_due` clears; the job's review section shows the submitted rating and tags.

**Edge states**

- Professional hidden/suspended: review submits but is not public; copy stays neutral.
- Invoice disputed: review is blocked until the dispute resolves (`409 invalid_state`); the modal is not shown.
- Review window closed: show "The review window has closed" and no form.

---

## 11. Realtime, offline and recovery

| Situation | Behaviour |
|---|---|
| Socket connected | apply `hire.*` events to the open conversation/job/invoice; no polling |
| Socket down | poll the open conversation/job every 30 s; invoices every 60 s |
| App resumed | refetch `GET /hire/requests/{id}` and the invoice list; trust server state |
| Tap while offline | disable money actions; show "You're offline" snackbar |
| Request timed out | retry with the same `Idempotency-Key`; on `Idempotency-Replayed`, apply the response |
| `409` | do not retry blindly; refetch and show a state-specific message |
| `410 offer_expired` | flip card locally, keep conversation, offer "Create new offer" |
| App killed mid-payment | on relaunch, invoice detail resolves the truth; wallet debit is either committed or not |
| Second device | private user-channel wallet/invoice events keep both in sync |

---

## 12. Copy and formatting

- Currency: `45,000 A`, no decimals, grouping by 3. Spell out `ATT` only in receipts/legal.
- Dates: `Tue 10 Mar, 6:00 PM`; relative time only for expiry (`23h 41m`).
- Time zone: device time zone for display, server time for rules; show `Asia/Yangon` in the invoice footer.
- Tone: short, neutral, no blame. "Request rework" not "Reject work"; "Payment sent" not "I paid".
- Burmese localization: all strings via ARB; keep the English job-type labels as subtitles on the segmented control.
- Accessibility: 44×44 minimum touch targets, card status announced as text (not color alone), star rating exposed as a slider with value, dynamic type up to 200%.

---

## 13. Analytics events

| Event | Properties |
|---|---|
| `hire_post_started` / `hire_post_paid` | profession, job_type, fee, balance_before |
| `hire_apply` | request_id, amount, distance_km |
| `hire_offer_create` | job_type, price, sessions, settlement_plan |
| `hire_offer_accept` | offer_id, time_since_created, total_amount |
| `hire_offer_reject` / `withdraw` / `expire` | reason |
| `hire_session_start` / `complete` | session_sequence |
| `hire_invoice_view` / `pay` | channel, amount, time_since_issued |
| `hire_payment_confirm` | channel, commission, latency |
| `hire_review_submit` | rating, tags_count, has_comment, is_final |
| `hire_review_skip` | invoice_id, required=false |

Funnel to watch: **post → first application → offer → accept → start → complete → approve → pay → confirm → review**. Drop-off between "approve" and "pay" is the most important settlement metric.

---

## 14. Flutter implementation notes

- One `HireRequestState` enum mirroring the server values; never derive status from a mix of booleans.
- `OfferCard` widget takes an immutable `OfferCardData` plus `OfferActions` computed from `viewer_role` and `status`; it does not call the API itself.
- A single `HireRepository` owns idempotency keys per action and deduplicates in-flight requests.
- Use the server's `can` flags for button visibility and still handle `403/409` errors.
- Money is `int` in Dart; format with `intl.NumberFormat`.
- Persist review drafts and pending idempotency keys in secure/local storage keyed by invoice id.
- Test the card in all 8 states plus "socket down" and "slow network" using golden tests.

---

## 15. UX acceptance checklist

- [ ] Posting fee is visible before the post button is tapped, including the balance after posting.
- [ ] A user can never accept their own offer.
- [ ] Accepting an offer updates both sides within 2 seconds with socket, or 30 seconds without.
- [ ] Losing offer cards become non-actionable immediately after the lock.
- [ ] Customer always sees the amount before tapping "Approve & pay".
- [ ] Professional always sees gross, commission and net before confirming receipt.
- [ ] A double tap on Accept / Pay / Confirm never creates a duplicate charge or settlement.
- [ ] Recurring job shows progress and the next session without opening the chat.
- [ ] Rating modal appears exactly once per settled invoice; final rating is mandatory when configured.
- [ ] All states have an exit: rework, dispute, create new offer, top up, contact support.
