# HireMe v2 — design package

This folder contains the end-to-end design for the HireMe flow described in the product brief:

1. customer posts a job and pays a **posting fee** from the wallet;
2. professionals apply and negotiate with **interactive offer cards in chat**;
3. accepting an offer **atomically locks** the request and rejects every other offer/application;
4. work is tracked as **sessions** (one for a one-off, N for recurring/tutoring);
5. the professional marks work complete, the customer inspects and approves;
6. an itemized invoice is paid through **cash, KPay, Wave Money or wallet** with **dual confirmation**;
7. the platform takes its **commission** from the professional at settlement;
8. the customer rates the professional, updating the profile aggregate.

## Files

| File | Deliverable |
|---|---|
| [00-architecture.md](00-architecture.md) | architecture, money/ledger model, invariants, concurrency, config, jobs, rollout |
| [01-schema.sql](01-schema.sql) | production DDL (MySQL 8 / MariaDB 10.4+), validated against the live `atutu` schema |
| [02-api-state-machine.md](02-api-state-machine.md) | state machines, transition tables, full API spec, realtime events |
| [03-mobile-ux.md](03-mobile-ux.md) | step-by-step mobile flows, offer card states, invoice sheet, rating modal |

## Key decisions

- **Extend, don't duplicate.** The brief's `hireme_requests`, `chat_messages`, `chat_offers`, `job_sessions`, `payments`, `ratings` map onto the existing `hire_service_requests`, `messages`, `hire_offers` (new), `hire_job_sessions` (new), `payments` + `hire_invoices`, `hire_reviews`.
- **One code path for all job types.** Every accepted offer creates at least one `hire_job_sessions` row.
- **No escrow for new jobs.** New requests are `postpaid`; the legacy escrow flow stays readable and is retired after in-flight jobs terminate.
- **The database enforces the lock.** A stored generated column with a unique index guarantees one accepted offer per request even under a race.
- **Commission is snapshotted** on the invoice (`commission_bps`) so config changes never rewrite in-flight deals.
- **External payments create a commission debt** on the professional's wallet; the balance may go negative up to a configurable limit, after which new jobs are blocked.

## Applying the schema

The DDL is additive but not idempotent. Take a backup, then:

```bash
mysql -u root atutu < docs/hireme/01-schema.sql
```

It was dry-run against a clone of the live schema on MariaDB 10.4.32, including the
one-accepted-offer unique index and the counter/rating CHECK constraints.

## Status

**Design + phase-1 runtime landed** (2026-11-05).

- The DDL in `01-schema.sql` is mirrored by
  `database/migrations/2026_11_20_000001_add_hire_me_offers_and_sessions.php`
  (applied on the local MariaDB).
- Runtime services: `HireOfferService`, `HireSessionService`, `HireSettlementService`,
  `HireReviewService`, `HireStatusService`, `HireRequestProjector`.
- Controllers/resources live under `app/Modules/HireMe`; API routes are under the
  `hire` prefix in `routes/api.php`; realtime events and the `hire:expire`
  scheduler are wired.
- Admin API in `HireAdminController` (admin-only, audit-logged):
  `GET /api/v1/admin/hire/metrics`,
  `GET /api/v1/admin/hire/disputes`,
  `POST /api/v1/admin/hire/disputes/{invoice}/resolve` (`release|refund|rework`),
  `POST /api/v1/admin/hire/invoices/{invoice}/void`,
  `POST /api/v1/admin/hire/invoices/{invoice}/settle-offline`,
  `POST /api/v1/admin/hire/professionals/{profile}/adjust` (`credit|debit` wallet adjustment),
  `PATCH /api/v1/admin/hire/professionals/{profile}/commission` (bps override, `null` clears), and
  `POST /api/v1/admin/hire/professionals/{profile}/unblock`. The admin console exposes the
  same actions, including the profile wallet panel and inline dispute resolution.
- `GET /api/v1/hire/earnings` (`HireEarningsService`) powers the web **Earnings** screen:
  lifetime/6-month payouts, pending commission, awaiting payment/confirmation totals,
  session counts, blocked status with top-up prompt, and recent invoices/reviews.
- `./vendor/bin/phpunit --filter HireMe` → 62 tests, 1104 assertions, OK.

Remaining for production:

1. Set `ATUTU_HIRE_ME_POSTING_FEE` and `ATUTU_HIRE_ME_POSTING_REFUND_MINUTES` per market.
   Local dev is `1000` A / `60` minutes; tests pin both to `0` in `phpunit.xml`.
2. Commission is 10% (`ATUTU_HIRE_ME_COMMISSION_BPS=1000`); per-professional
   overrides take precedence.
3. Decide whether rating prompts are per settled invoice or final-settlement-only
   (`rating_due` is request-level today; invoice resources expose `can.review`).
