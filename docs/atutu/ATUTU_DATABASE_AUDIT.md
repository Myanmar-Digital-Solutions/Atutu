# ATUTU Database Audit

Phase 0 · Evidence date: 2026-11-06
Scope: every migration, model, foreign key and index reachable from `database/migrations/`
and `app/Modules/*/Models/`, plus the live XAMPP MariaDB `atutu` schema.

Status vocabulary: **WORKING** · **PARTIAL** · **INCOMPLETE** · **ENHANCE** · **DESIGN-ONLY** ·
**PLANNED** · **EXTERNAL** (see `README.md`).

---

## 1. Snapshot

| Metric | Value | Source |
| --- | --- | --- |
| Tables (live DB) | 176 | `information_schema.tables` for schema `atutu` |
| Tables without primary key | 0 | same |
| Foreign keys | 379 | `information_schema.referential_constraints` |
| Migration files | 102 | `database/migrations/` |
| Migration state | all `Ran`, batch 35 | `php artisan migrate:status` |
| Engine | InnoDB (default), `utf8mb4` | `SHOW TABLE STATUS` |
| Test database | SQLite `:memory:` | `phpunit.xml` |
| Runtime database | MariaDB 10.4 (XAMPP) | `.env` → `DB_CONNECTION=mysql` |

Live row counts (development dataset — **not** a production sample):

```
users 28 · wallets 26 · wallet_transactions 186 · payments 36 · audit_logs 546
user_notifications 203 · settings 62 · mini_apps 27 · vendors 4 · products 14
courses 6 · jobs 10 · market_offers 3 · conversations 9 · messages 29
orders 0 · trade_organizations 0 · trade_products 0 · trade_rfqs 0
```

Zero-order and zero-Trade-row counts matter: the commerce and Trade v2 pipelines have
**never been exercised against real data** in this environment. They are code-complete and
test-covered but unproven end-to-end.

### Migration drift observed during the audit

At the start of the audit six `2026_12_08_*` migrations reported **Pending**. Mid-audit the
state became 102/102 `Ran` (batch 35) without an explicit `migrate` command from this session.
Two consequences:

1. The repository cannot currently prove that a clean checkout reproduces the live schema
   with a single `php artisan migrate` — the observed state advanced out of band.
2. Phase 1 must add `migrate:fresh --seed` verification on a scratch database before any new
   migration is merged, or the drift becomes permanent.

---

## 2. Domain table map

Grouped by owning module. Counts are physical tables, including pivot and ledger tables.

| Domain | Tables | Count |
| --- | --- | --- |
| Platform / identity / ops | users, phone_otps, devices, device_tokens, device_events, personal_access_tokens, settings, audit_logs, webhook_deliveries, webhook_endpoints, user_notifications, reports, blocks, contacts, calls, app_versions, feature_samples… | 20 |
| Mini apps / discovery | mini_apps, app_categories, app_banners, app_slots, app_events, app_analytics | 6 |
| Communication | conversations, conversation_user, messages, message_receipts, message_attachments, message_reactions, drafts, typing_states | 8 |
| Wallet / payments | wallets, wallet_transactions, payment_methods, payments, wallet_topups, wallet_topup_reviews, wallet_transfer_requests, payout_requests | 8 |
| Shop / commerce | shop_categories, products, product_images, product_variants, product_variant_options, product_media, vendors, carts, cart_items, orders, order_items, order_events, order_refunds, shop_returns, shop_return_items, coupons, coupon_redemptions, discounts, shipping_zones, shipping_rates, stock_movements, shop_reviews, shop_settings… | 24 |
| Memberships / loyalty | membership_plans, membership_subscriptions, loyalty_accounts, loyalty_transactions | 4 |
| Mingalarpar | member_cards, member_card_plans, member_card_tiers, market_categories, market_merchants, market_branches, market_branch_hours, market_offers, market_offer_media, market_offer_rules, market_redemptions, market_offer_views, market_favorites, savings_entries, savings_periods, merchant_users, merchant_profiles, merchant_documents, market_settings, market_audit | 20 |
| Marketplace (member offers) | listings, listing_media, listing_views, listing_reports | 4 |
| Trade v2 | trade_organizations, trade_organization_members, trade_categories, trade_verifications, trade_supplier_profiles, trade_products, trade_product_tiers, trade_rfqs, trade_rfq_items, trade_rfq_invites, trade_quotes, trade_quote_items, trade_negotiations, trade_negotiation_offers, trade_favorites, trade_audit_events, trade_units, trade_incoterms, trade_currencies | 19 |
| Taxi | taxi_drivers, taxi_vehicles, taxi_rides, taxi_ride_events, taxi_locations, taxi_fares, taxi_payments, taxi_driver_documents, taxi_driver_payouts, taxi_settings, taxi_ratings | 11 |
| Delivery | delivery_requests, delivery_couriers, delivery_events | 3 |
| Bills | billers, bill_accounts, bill_payments, biller_products | 4 |
| Donations | donation_campaigns, donations, donation_payouts, donation_updates | 4 |
| Jobs | job_posts, job_applications | 2 |
| Learning | courses, course_modules, course_lessons, course_enrollments, course_progress, course_certificates, course_reviews | 7 |
| HireMe | hire_requests, hire_offers, hire_contracts, hire_milestones, hire_professions, hire_profession_categories, hire_reviews, hire_disputes, hire_dispute_messages, hire_payouts | 10 |
| Moments | moments, moment_media, moment_audience, moment_reminders, moment_reactions, moment_comments | 6 |
| Savings (member wallet) | savings_accounts, savings_goals, savings_transactions | 3 |
| Ads | ad_campaigns, ad_creatives, ad_events | 3 |
| Business accounts | businesses, business_members, business_roles, business_invites, business_settings, business_vendor | 6 |
| Dictionary | dictionary_entries, dictionary_suggestions | 2 |
| Public services | public_services, public_service_requests | 2 |

**176 total.** Several tables physically exist but have **no runtime writer** — see §7.

---

## 3. Financial ledger schema — WORKING, verified

### Structure

- `wallets` — `id`, `user_id` (nullable), `type` (`user`|`system`), `slug`, `currency`,
  `balance` (BIGINT), timestamps.
- `wallet_transactions` — `id`, `wallet_id`, `entry_group` (ULID), `type`
  (`credit`|`debit`), `amount` (BIGINT), `balance_after`, `reason`, `counterparty_wallet_id`,
  `reference_type`/`reference_id` (polymorphic), `metadata` (JSON), timestamps.
- System contra accounts seeded by `2026_11_07_000003_add_double_entry_ledger.php`:
  `gateway`, `escrow`, `platform_revenue`, `shop_clearing`, `adjustments`, `donations`,
  `savings_pool`, `hire_clearing`, `taxi_clearing`, `bill_clearing`.
- Double-entry invariant: every movement writes two legs sharing an `entry_group`, with
  reciprocal `counterparty_wallet_id`.

### Verified integrity (live DB, 2026-11-06)

| Check | Result |
| --- | --- |
| Credit legs / debit legs | 93 / 93 |
| Sum of credit amounts | 866,421,122 |
| Sum of debit amounts | 866,421,122 |
| Entry groups with non-zero net | 0 |
| Transactions outside an entry group | 0 |
| `SUM(wallets.balance)` | 0 |
| Tables without primary key | 0 |

The ledger is internally consistent. This is the strongest part of the current system and
must be preserved exactly as-is through any transformation.

### System wallet balances

```
gateway          -5,025,000
escrow               25,000
platform_revenue  2,619,854
shop_clearing             0
adjustments    -853,222,220   ← seeded migration, not a live liability
donations            15,000
savings_pool        200,000
hire_clearing             0
taxi_clearing        24,050
bill_clearing             0
```

`adjustments` at −853M is a migration seed artefact, not accumulated trading loss. It must be
labelled as such in any financial report, and never presented to a finance team without this
note.

### Ledger gaps

| Gap | Impact |
| --- | --- |
| Single hard-coded currency `ATT` in `config/atutu.php` | No multi-currency; 45 currency columns exist across migrations but no FX registry |
| `wallet_transactions` has no `currency` column | Cannot represent a transaction in a currency other than wallet currency without inference |
| No settlement/clearing account per provider | `gateway` is a single shared contra account across all providers |
| No reversal link (`reverses_transaction_id`) | A refund is a new pair; no lineage |
| No reconciliation table | Manual top-up approval has no provider statement match table |
| No period close / trial balance | `platform_revenue` cannot be closed monthly without ad-hoc queries |
| `BIGINT` minor units only for wallets; other money columns vary | 45 currency columns, inconsistent types |

---

## 4. Identity, PII and tenancy schema

### As-built

- `users` — `id`, encrypted `name`, `phone`, `email`, `username`, `about`, `gender`,
  `location`, `website`, `date_of_birth`; blind indexes `phone_index`, `username_index`,
  `email_index`, `name_index`; `is_admin` boolean; `avatar_path`; presence and privacy
  columns.
- Encryption uses custom casts plus deterministic blind indexes. **The blind-index key is
  part of the environment; rotating `APP_KEY` or the blind-index salt silently breaks all
  lookups.** This is a live operational risk, not a future one.
- `phone_otps` — hashed code, expiry, attempts, consumed_at.
- `devices` / `device_tokens` / `device_events` — install identity, FCM tokens, event ledger.
- `personal_access_tokens` — Sanctum; creation stores `['mobile']` ability but **nothing
  enforces abilities**.

### Tenancy

There is **no tenant column and no tenant model** anywhere in the schema. Multi-tenancy is
currently expressed only as:

- `merchant_users` (merchant ↔ user, for the Mingalarpar partner portal),
- `business_members` / `business_roles` / `business_invites` (Business Accounts),
- `trade_organization_members` (Trade v2),
- `vendors.user_id` (Shop seller).

Four separate, incompatible membership models. Any "enterprise tenant" work must pick one
and adapt the other three, not add a fifth.

### Missing identity schema (DESIGN-ONLY → PLANNED)

| Needed | Why | Status |
| --- | --- | --- |
| `roles`, `permissions`, `model_has_roles` | Only `users.is_admin` exists; admin console is all-or-nothing | ABSENT |
| Unified `profiles` (person / business / org) | Four membership models above | ABSENT |
| `kyc_verifications` (identity) | Merchant KYB exists; no member KYC | ABSENT |
| `kyb_documents` review pipeline | `merchant_documents` table exists, admin review incomplete | PARTIAL |
| `tenants` + `tenant_id` scoping | No tenant concept | ABSENT |
| `consents` / `data_export_requests` | GDPR-style export absent; `AccountController` has delete only | ABSENT |
| `mfa_secrets` / `webauthn_credentials` | No MFA anywhere | ABSENT |

---

## 5. Constraints, indexes and data types

### Present and correct

- 379 foreign keys with InnoDB enforcement.
- Unique constraints on: `users.phone_index`, `users.username_index`, `users.email_index`,
  `conversations.direct_key`, `messages (sender_id, client_id)`,
  `market_offer_views (user_id, offer_id)`, `cart_items (user_id, product_id, variant_id)`,
  coupon redemption limits, `loyalty_transactions.idempotency_key`,
  `wallet_transactions` entry-group pairing via application guard.
- Composite indexes on hot paths: conversation list ordering, `audit_logs (subject_type,
  subject_id)`, `user_notifications (user_id, read_at)`, `device_tokens (user_id)`.
- Polymorphic references use `*_type`/`*_id` with indexes but **no FK** (standard Laravel
  morph; acceptable).

### Weaknesses

| Issue | Detail |
| --- | --- |
| Money type drift | `wallet_transactions.amount` is BIGINT minor units; several module tables use `decimal(12,2)` or `integer`. Mixing is a rounding hazard if any flow crosses boundaries. |
| Currency columns | 45 columns named `currency`/`*_currency`; default `'ATT'`; no FK to a currency table, no exchange-rate table. |
| Enum columns | Many `status` fields are `string` with app-level constants; no DB enum or check constraint, so invalid states are possible from raw SQL or a bug. |
| Soft deletes | Inconsistent: `products`, `vendors` soft-delete; orders, wallet rows, ledger rows hard-delete-by-design (correct); `market_offers` uses status not soft delete. Must be documented per table before any reporting layer. |
| No partitioning | `audit_logs` (546 dev rows), `wallet_transactions`, `messages`, `device_events` will be the first tables to need range partitioning at scale. |
| Missing composite uniques | No unique on `wallet_transactions (entry_group, wallet_id, type)` — enforcement is application-level only. |
| No check constraints | `balance_after` is not guaranteed to equal running balance; nothing prevents drift. |

---

## 6. Migration risk register

Ranked by blast radius. Every item below is **real and present in the repository today**.

### R1 — Destructive `up()` migration (HIGH)

`database/migrations/2026_11_30_000003_create_business_vendor_table.php` **drops a column in
`up()`**:

```php
Schema::table('vendors', function (Blueprint $table): void {
    $table->dropForeign(['business_id']);
});
Schema::table('vendors', function (Blueprint $table): void {
    $table->dropColumn('business_id');
});
```

This violates the additive-only rule. On a database where `vendors.business_id` holds data,
`php artisan migrate` silently discards it. The pivot table `business_vendor` backfills
first, so the *relationship* survives, but any column-level data does not.

**Phase 1 action:** add a guard migration that re-introduces `business_id` as a nullable
shadow column, backfills from the pivot, and leaves the pivot authoritative until a verified
cutover. Do not edit the historical migration (that breaks environments that already ran it).

### R2 — Blind-index key immutability (HIGH)

`users.phone_index` / `username_index` / `email_index` / `name_index` are deterministic hashes
derived from an environment secret. Rotating `APP_KEY` or the salt makes every existing row
unfindable, with no error — login simply fails for all users. There is no re-index migration
and no documented rotation procedure.

### R3 — Migration state drift (MEDIUM)

Observed during this audit: six migrations flipped from Pending to Ran without a command from
this session (see §1). A clean-checkout reproduction has not been proven. Combined with 102
migrations across 35 batches, a `migrate:fresh` on production-shaped data is untested.

### R4 — SQLite test / MariaDB runtime divergence (MEDIUM)

`phpunit.xml` uses SQLite `:memory:`. Consequences that are already biting:

- Generated columns and some index expressions behave differently.
- `dropForeign` is a no-op on SQLite, so R1 would **not** be caught by the test suite.
- `json` column querying differs (`->>` vs `JSON_EXTRACT`).
- `bigint` unsigned handling differs on 32-bit builds.

The 817-test suite therefore proves application logic, **not** MySQL semantics.

### R5 — Index-name length limits (LOW-MEDIUM)

Several migrations create composite indexes with long autogenerated names. MariaDB's 64-char
identifier limit is close on `market_offer_rules` and `trade_negotiation_offers` style tables.
A future column rename can push a generated name over the limit and fail the migration
mid-batch.

### R6 — No down-migration discipline (MEDIUM)

A meaningful share of migrations have empty or unsafe `down()`. Combined with the additive
rule this is acceptable *if* rollback is by restore, not by `migrate:rollback`. That policy is
not written down anywhere — it must be stated in the transformation plan.

### R7 — No backup/restore rehearsal (HIGH operational)

`README.md` production checklist says "Back up the database" but there is no tested restore,
no backup schedule, and no restore drill. Any destructive migration is unrecoverable today.

---

## 7. Data-quality observations

| Observation | Detail |
| --- | --- |
| Commerce never exercised | `orders`, `order_items`, `order_events`, `cart_items` all empty. Shop is code-complete, data-unproven. |
| Trade never exercised | `trade_organizations`, `trade_products`, `trade_rfqs`, `trade_quotes` all empty. |
| Marketplace thin | 3 `market_offers`, 3 merchants, 1 branch per merchant. Marketplace analytics exist but compute over almost nothing. |
| Mini app registry inert | 27 rows, 8 columns; no version, permission, country or launch data. |
| Orphan tables | `app_categories`, `app_banners`, `app_slots`, `app_events`, `app_analytics`, `market_settings`, `trade_units`, `trade_incoterms`, `trade_currencies` exist but have no runtime writer found in this pass. Must be confirmed before being labelled PARTIAL. |
| Settings sprawl | `settings` (62 rows) plus per-module `*_settings` tables (`taxi_settings`, `market_settings`, `shop_settings`, `business_settings`). No single configuration authority. |
| Audit coverage | 546 `audit_logs`, 77 files write audit events, but wallet, redemption and admin-approval paths are the only ones with complete before/after payloads. |
| Notification fan-out | 203 `user_notifications`; no read-receipt aggregate, no digest, no per-channel preference matrix beyond `users.push_*`. |

---

## 8. Missing schema for the enterprise target

Everything here is **DESIGN-ONLY / PLANNED**. None exists today. All are additive.

| Table / cluster | Purpose | Depends on |
| --- | --- | --- |
| `tenants`, `tenant_user`, `tenant_settings` | Enterprise multi-tenancy | Pick one membership model (§4) |
| `roles`, `permissions`, `model_has_roles`, `model_has_permissions` | Replace `is_admin` boolean | — |
| `profiles` (polymorphic person/business/org) | Unify four membership models | users |
| `kyc_verifications`, `kyc_documents`, `kyc_reviews` | Identity verification | profiles |
| `module_registry`, `module_versions`, `module_capabilities` | Upgrade `mini_apps` from 8 columns to a real registry | mini_apps |
| `feature_flags`, `feature_flag_overrides` | Per-tenant / per-country rollout | tenants |
| `currencies`, `exchange_rates` | Multi-currency; replaces 45 free-text `currency` columns | — |
| `ledger_periods`, `ledger_reconciliations` | Month-end close, provider statement matching | wallets |
| `outbox_events`, `outbox_deliveries` | Guaranteed event delivery (replaces fire-and-forget) | — |
| `media_assets`, `media_variants` | Deduplicate media across 9 modules that each store paths | — |
| `search_documents` (or an external index) | Full-text search across offers, products, jobs, Trade | — |
| `data_export_requests`, `consents`, `deletion_requests` | Privacy compliance | users |
| `saved_searches`, `recommendation_events` | Recommendation engine input (currently `market_offer_views` only) | — |
| `invoices`, `invoice_lines` | B2B billing for tenants and Trade | tenants, wallets |
| `disputes` (unified) | Taxi, HireMe, Shop each have their own dispute shape | — |

---

## 9. Additive recommendations (ordered)

1. **Guard R1** — shadow column + backfill migration for `vendors.business_id`; never edit
   the historical migration.
2. **Freeze the schema baseline** — dump `SHOW CREATE TABLE` for all 176 tables into
   `docs/atutu/schema-baseline/` so future diffs are reviewable.
3. **Prove reproducibility** — `migrate:fresh --seed` on a scratch MariaDB, compared to the
   baseline dump.
4. **Add a MySQL test lane** — a second PHPUnit suite against a real MariaDB schema, at
   minimum for migrations and the wallet ledger. SQLite-only is not sufficient for R4.
5. **Ledger hardening** — add `currency` to `wallet_transactions`, a unique constraint on
   `(entry_group, wallet_id, type)`, and a `reverses_transaction_id` column. All additive.
6. **Configuration authority** — one `settings` write path with typed values and audit,
   demoting per-module `*_settings` tables to read-through views.
7. **Money type audit** — inventory all 45 currency columns, normalise new work to BIGINT
   minor units, and record which existing columns are `decimal` and why.
8. **Tenancy decision** — choose Business Accounts (`businesses`/`business_members`) as the
   future tenant model and adapt Trade organizations and Mingalarpar merchants onto it, rather
   than introducing a fifth membership model.
9. **Outbox** — add `outbox_events` before the notification/analytics surface grows; today
   events are best-effort.
10. **Partitioning plan** — document range-partition strategy for `audit_logs`,
    `wallet_transactions`, `messages`, `device_events` before any exceeds ~10M rows.

---

## 10. Conclusion

The schema is **broad, internally consistent and financially sound**. The wallet ledger is
double-entry correct with a verified zero-sum balance. Foreign keys are comprehensive and no
table lacks a primary key.

The risks are concentrated and specific, not diffuse:

- one destructive migration already in the tree (R1),
- an unrecoverable blind-index key dependency (R2),
- unproven schema reproducibility (R3),
- no MySQL test lane (R4),
- no restore rehearsal (R7).

All five are addressable with **additive, reversible** work. None require rewriting the
application. Fixing these five is the correct content of Phase 1's database track, before any
new enterprise table is introduced.
