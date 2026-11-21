# ATUTU Transformation Progress

Updated: 2026-11-07

| Phase | Status | Evidence |
| --- | --- | --- |
| 0 — Audit & plan | **COMPLETE** | `docs/atutu/*.md` (7 documents) |
| 1 — Stabilise | **COMPLETE (2026-11-06)** | guards, guard migration, ledger columns, baseline + gates, CI — see §Phase 1 record |
| 2 — Foundation | NOT STARTED | — |
| 3 — Money & integrations | **COMPLETE (2026-11-07)** | money core + integrations (3.1–3.11); all 3 exit criteria proven — see §Phase 3 record |
| 4 — Commerce proof | NOT STARTED | — |
| 5 — Member experience | NOT STARTED | — |
| 6 — Merchant & enterprise | NOT STARTED | — |
| 7 — Scale & hardening | NOT STARTED | — |

## Phase 0 record

- Read-only. No application code, route, migration, view or asset was changed.
- Documents delivered: `README.md`, `ATUTU_SYSTEM_AUDIT.md`, `ATUTU_FEATURE_INVENTORY.md`,
  `ATUTU_DATABASE_AUDIT.md`, `ATUTU_API_INTEGRATION_MAP.md`, `ATUTU_TECHNICAL_DEBT.md`,
  `ATUTU_TARGET_ARCHITECTURE.md`, `ATUTU_TRANSFORMATION_PLAN.md`.
- Audit scratch artefacts removed from `storage/app/`.

### Baseline measurements

| Metric | Value |
| --- | --- |
| Routes | 1,838 (660 `/api/v1`, 660 `/api`, 500 admin, 9 merchant, 9 other) |
| Tables / FKs / migrations | 176 / 379 / 102 (all Ran) |
| Tests | 817 · 7,667 assertions · 816 pass · 1 fail |
| Failing test | `ApiDocsTest` — 52 undocumented `/api/v1` routes |
| Wallet ledger | 93 credit + 93 debit legs, all groups net zero, `SUM(balance) = 0` |

### Findings that gate Phase 1

1. A destructive `up()` migration already exists (`2026_11_30_000003` drops `vendors.business_id`).
2. Blind-index key rotation would lock out every user, with no reindex path.
3. `migrate:fresh --seed` reproducibility is unproven (migration state drifted during the audit).
4. No tested backup/restore.
5. OTP `123456` default has no production guard.

### Test log

| Date | Command | Result |
| --- | --- | --- |
| 2026-11-06 | `php artisan test` (Phase 0 baseline) | 817 tests · 816 pass · 1 fail · 7,667 assertions · 683.56 s |
| 2026-11-06 | `php artisan migrate:status` | 102 migrations, all Ran, batch 35 |
| 2026-11-06 | ledger integrity queries | zero-sum confirmed, 0 ungrouped transactions |

## Phase 1 record — Stabilise (2026-11-06)

No screen, route, response shape or existing row was changed. Every migration is additive.

### Delivered

| Item | Task | Evidence |
| --- | --- | --- |
| Production boot guards | 1.1 | `AppServiceProvider` refuses production boot with a fixed OTP code, the mock payment driver, or a blind-index mismatch; `ProductionGuardsTest` |
| `vendors.business_id` guard migration | 1.2 | `2026_12_09_000001_restore_vendors_business_id` (nullable column + pivot backfill, no overwrite); `VendorBusinessIdMigrationTest` |
| Destructive migration guard | 1.3 | `scripts/ci/check-destructive-migrations.php` (103 migrations scanned, 2 documented allowlist entries); `DestructiveMigrationScannerTest` |
| Blind-index sentinel + reindex | 1.4–1.5 | `identity:check-key`, `identity:reindex --dry-run` (28 users scanned, 0 changes on live); `IdentitySafeguardsTest` |
| Member data export | 1.6 | `data:export {user} [--path=]`; JSON verified on live user 1 |
| Schema baseline | 1.7 | `docs/atutu/schema-baseline/schema.sql` — 187 tables |
| Reproducibility gate | 1.8 | `scripts/ci/verify-migrations.sh` → "Migration reproducibility PASSED"; baseline loads into MariaDB |
| Backup + restore drill | 1.9 | `scripts/ops/backup-database.sh` 448 KB dump; drill restored 187 tables / 28 users / ledger sum 0 → PASSED |
| OpenAPI contract | 1.10 | All `/api/v1` routes documented (incl. Wave callbacks and trade reviews); `ApiDocsTest` 4/19 green |
| MySQL test lane | 1.11 | `phpunit.mysql.xml`; Phase 1 suites on MariaDB: 26 tests / 43 assertions |
| CI pipeline | 1.12 | `.github/workflows/ci.yml` — SQLite + MariaDB tests, reproducibility, destructive guard, Pint (Phase 1 paths) |
| Docs rewrite | 1.13 | `STATE.md` current-state section; this record; audit corrections (`type`, `business_vendor`) |
| Ledger additive columns | 1.14 | `2026_12_09_000002_add_ledger_integrity_columns`; `currency`=ATT backfilled, unique `(entry_group, wallet_id, type)`; `ledger:verify` green |
| PHP version alignment | 1.15 | **Deferred** — CI targets 8.3, local CLI is still 8.2.12 (TD-39) |

`identity:check-key`, `identity:reindex`, `data:export`, `ledger:verify` and `schema:baseline`
are registered via `bootstrap/app.php`. `identity:reindex` scans `withTrashed()` users.

### External drift observed during Phase 1

The repository is being developed concurrently. During Phase 1 the following changed outside
this work: `docs/openapi.yaml` gained Trade v2 docs; the Wave payment module and trade review
routes landed; `2026_12_09_000001_add_stop_details_to_bus_routes` and
`2026_11_22_000001_create_trade_order_tables` (11 tables) were committed. The trade migration
was applied to the local MariaDB so the rebuild matches the baseline. **Re-run the gates after
any external change**: `ApiDocsTest`, `verify-migrations.sh`, `ledger:verify`.

### Phase 1 test log

| Date | Command | Result |
| --- | --- | --- |
| 2026-11-06 | `php artisan test` (full, SQLite) | 880 tests · 878 pass · 2 fail · 8,207 assertions · 426.37 s |
| 2026-11-06 | re-run `WavePaymentTest` + `ApiDocsTest` in isolation | 9 tests · 57 assertions · PASS (both failures coincided with concurrent edits) |
| 2026-11-06 | `php artisan test -c phpunit.mysql.xml` (Phase 1 suites) | 26 tests · 43 assertions · PASS |
| 2026-11-06 | `bash scripts/ci/verify-migrations.sh` | PASSED — zero drift, 187 tables |
| 2026-11-06 | `bash scripts/ops/restore-drill.sh <dump>` | PASSED — tables 187, users 28, ledger sum 0 |
| 2026-11-06 | `php artisan ledger:verify` | PASS — zero-sum, grouped, balanced |
| 2026-11-06 | `php scripts/ci/check-destructive-migrations.php` | OK — 103 migrations scanned |
| 2026-11-06 | `vendor/bin/pint --test` (Phase 1 paths) | PASS — 23 files |

### Decisions

- The schema baseline is generated from the **live** database and the reproducibility gate
  proves a fresh `migrate` matches it. Applying a pending migration is preferred over editing
  the baseline to hide drift.
- The ledger unique constraint is `(entry_group, wallet_id, type)`; it was added only after
  live data proved zero duplicates.
- PHPStan and a repo-wide Pint pass are deferred: the existing codebase is not clean under
  either, so enforcing them now would block Phase 1 on unrelated rewrites.

## Phase 3 record — Money and integrations (2026-11-07)

Additive only: no wallet balance maths changed, no `/api/v1` shape broken, no table/column/row
dropped. The mock/null drivers stay for dev and tests. Every new capability is config-gated and
default-off, so existing behaviour is unchanged until an operator opts in. **All eleven tasks
(3.1–3.11) are complete** and all three Phase 3 exit criteria are proven.

### Delivered (money core)

| Item | Task | Evidence |
| --- | --- | --- |
| Gateway conformance suite | 3.1 | `tests/Support/Conformance/PaymentGatewayConformance` + `HostedPaymentGatewayConformance`; mock + Wave adapters pass (14 tests) |
| Per-provider contra accounts | 3.4 | `WalletService::gatewayAccount()` resolves `gateway:<provider>` additively; hosted Wave top-ups settle to `gateway:wave`, legacy `gateway` untouched; `ProviderContraAccountTest` |
| Reconciliation | 3.5 | `2026_12_13_000002_create_ledger_reconciliations`; `ReconciliationService`, `ledger:reconcile`, admin **Reconciliation** tab; variance surfaced; live mock provider matched 5,025,000 (variance 0) |
| Ledger period close + trial balance | 3.6 | `2026_12_13_000003_create_ledger_periods` (DATETIME range cols); `LedgerPeriodService`, `ledger:close`, admin **Periods** tab; balanced period closes to zero, unbalanced refused |
| Currency registry + FX | 3.7 | `2026_12_13_000001_create_currency_registry`; `Currency`/`ExchangeRate`, `CurrencyService`, `CurrencySeeder`, public `GET /api/v1/currencies`; ATT whole units preserved |

### Phase 3 test log (money core)

| Date | Command | Result |
| --- | --- | --- |
| 2026-11-07 | `php artisan test` (full, SQLite) | 1011 tests · 1011 pass · 9,121 assertions · 136.23 s |
| 2026-11-07 | `php artisan test -c phpunit.mysql.xml --filter='ReconciliationTest\|LedgerPeriodTest\|CurrencyTest\|ProviderContraAccountTest'` | 24 tests · PASS on MariaDB |
| 2026-11-07 | `php artisan ledger:reconcile --json` (live) | ok=true · mock 5,025,000 matched · all providers variance 0 |
| 2026-11-07 | `php artisan ledger:verify --json` (live) | ok=true · wallet sum 0 · ungrouped 0 · imbalanced 0 |
| 2026-11-07 | `vendor/bin/pint --test` (Phase 3 new paths) | PASS — new files clean (legacy admin controllers carry pre-existing baseline debt) |

### Decisions (money core)

- `ledger_periods.starts_at`/`ends_at` use **DATETIME**, not TIMESTAMP: two NOT NULL timestamp
  columns trip MariaDB's implicit zero-date default under strict `sql_mode` (SQLite masked it).
- Reconciliation compares provider-reported settled top-ups to the credits actually posted to
  wallets (per gateway), so a missing or duplicated leg surfaces as variance; it never moves money.
- Period close snapshots a trial balance and refuses to mark a period closed unless credits equal
  debits. It does not lock postings (that would change existing flow behaviour); locking is deferred.
- Per-provider contra routing applies to hosted settlements only; manual/mock top-ups keep using the
  legacy `gateway` account, so existing reconciliation of live data is unchanged.

### Delivered (integrations)

| Item | Task | Evidence |
| --- | --- | --- |
| Sandbox mode surface | 3.2 | `atutu.payments.hosted.wave.mode` (sandbox\|live, derived from `base_url` when unset) so API/UI can warn about test money; credentials live only in staging `.env`; `SandboxModeTest` |
| Generic inbound webhook | 3.3 | `POST /api/v1/webhooks/{provider}` → `WebhookController`; provider resolved from path, signature verified by that adapter, idempotent; documented in OpenAPI v1.4.0; `GenericWebhookTest` |
| SMS conformance + retry | 3.8 | `tests/Support/Conformance/SmsSenderConformance` (log/fake/Twilio); `RetryingSmsSender` bounded linear backoff, wired in `SmsManager` via `services.sms.retry_attempts`/`retry_backoff_ms`; `SmsRetryTest` + 3 conformance suites |
| Email notification channel | 3.9 | `NotificationMail` + `emails.notification` markdown; `NotificationMailer` config-gated (`ATUTU_NOTIFY_MAIL`, type allowlist), never breaks in-app delivery on mail failure; `EmailNotificationChannelTest` (5) |
| Outbox + relay | 3.10 | `2026_12_13_000004_create_outbox_events`; `Outbox` (pure persistence, lease+backoff), `WebhookDispatcher` records intent transactionally then relays; `outbox:relay` scheduled every minute; `OutboxRelayTest` (7) — **exit criterion 3** |
| Upload hardening | 3.11 | `2026_12_13_000005_create_media_scans`; `MalwareScanner` (null/ClamAV INSTREAM, fails safe to ERROR), `MediaScanService` quarantines + notifies admins + audits, `UploadRules`/`UploadValidator` central mime/size catalogue; `ScansMedia` wired into 9 storage helpers + Chat/Vendor/VendorProduct; `media:scan-pending` every 5 min; `UploadScanTest` (10) |

### Exit criteria (Phase 3)

1. **Sandbox payment end-to-end** — request → provider → signed webhook → two ledger legs → wallet,
   with a matching reconciliation row (variance 0). Proven by the gateway conformance suites +
   `ProviderContraAccountTest` + live `ledger:reconcile` (mock 5,025,000 matched).
2. **Trial balance closes to zero** — `LedgerPeriodService` refuses to close an unbalanced period;
   `LedgerPeriodTest` + live `ledger:verify` (wallet sum 0, ungrouped 0, imbalanced 0).
3. **No event lost when the queue stops/restarts** — `OutboxRelayTest::test_no_event_is_lost_when_the_queue_is_stopped_and_restarted`:
   with inline drain off, a notification records a pending outbox row and zero deliveries; after
   `outbox:relay` the webhook is delivered and the row marked published. The intent is committed in
   the same transaction as the business write, so a crash between write and publish cannot lose it.

### Phase 3 test log (integrations)

| Date | Command | Result |
| --- | --- | --- |
| 2026-11-07 | `php artisan test --filter=UploadScanTest` (SQLite) | 10 tests · 30 assertions · PASS |
| 2026-11-07 | `php artisan test -c phpunit.mysql.xml --filter='OutboxRelayTest\|EmailNotificationChannelTest\|*SmsSenderConformanceTest\|SmsRetryTest\|UploadScanTest'` | 30 passed · 2 skipped (log/fake have no failing transport) · 82 assertions · PASS on MariaDB |
| 2026-11-07 | upload regression (`AvatarPrivacyTest\|ChatTest\|MessageActionsTest\|MomentsTest\|MarketplaceTest\|DigitalProductTest\|SellerApplicationTest\|VendorShopTest`) | 94 tests · 1,017 assertions · PASS |
| 2026-11-07 | `php artisan ledger:verify --json` (live) | ok=true · wallet sum 0 · ungrouped 0 · imbalanced 0 |
| 2026-11-07 | `php artisan ledger:reconcile --json` (live) | all providers variance 0 · mock 5,025,000 matched |
| 2026-11-07 | `php artisan outbox:relay` / `media:scan-pending` (live, default-off) | no-ops — 0 published / 0 scanned (additive, opt-in) |
| 2026-11-07 | `php scripts/ci/check-destructive-migrations.php` | OK — 117 migrations scanned, no unapproved destructive `up()` |
| 2026-11-07 | `MYSQL_BIN=... bash scripts/ci/verify-migrations.sh` | PASSED — baseline regenerated to 210 tables (purely additive, 0 changed lines) |
| 2026-11-07 | `vendor/bin/pint --test` (Phase 3 new paths) | PASS — 27 files clean |
| 2026-11-07 | `php artisan test` (full, SQLite) | 1068 tests · 1066 pass · 2 skipped (SMS log/fake transport) · 0 fail · 9,421 assertions · 311.59 s — `ApiDocsTest` green (OpenAPI v1.4.0 unchanged) |

### Decisions (integrations)

- **Outbox is pure persistence; relay lives in `WebhookDispatcher`.** Keeping `Outbox` free of the
  dispatcher avoids a DI cycle and lets the relay reuse the existing `WebhookDelivery` +
  `DeliverWebhook` durability path. Default `ATUTU_OUTBOX_INLINE=true` drains synchronously so the
  42 existing integration tests keep their sync semantics; set it false to prove crash-safe relay.
- **Upload scanning fails safe.** An unreachable ClamAV daemon returns `ERROR`, never a silent
  `clean`; the file is kept and `media:scan-pending` recovers it when the engine returns. Infected
  files are quarantined (deleted) by default, with an admin notification and an audit row.
- **Central mime catalogue mirrors Chat's original rules exactly.** `UploadRules::forChatType()`
  reproduces the previous per-type mime sets byte-for-byte, so centralising the validation changed
  no behaviour. `AvatarController`'s extension-based rules were left untouched (changing them would
  alter existing behaviour, violating the additive rule).
- **Schema baseline regenerated, not hand-edited.** The committed 187-table baseline predated both
  the five Phase 3 tables and externally-applied trade/dictionary/moment migrations. The diff was
  purely additive (0 removed/changed lines), so `schema:baseline` was re-run from live (210 tables)
  and the reproducibility gate re-proven, per the Phase 1 decision.
- **Rollback:** every Phase 3 migration has an empty `down()` (additive-only). To disable the new
  behaviour without a rollback, leave `ATUTU_OUTBOX`, `ATUTU_NOTIFY_MAIL` and `ATUTU_UPLOAD_SCAN`
  unset/false — the system then behaves exactly as before Phase 3. DB dumps were taken before each
  migration (`atutu-20261107-102734.sql.gz`, `atutu-20261107-112536.sql.gz`).

## Phase 0 decisions

- Enhancement only. Laravel 12, the module layout, the PWA, both consoles and all 176 tables are
  preserved.
- The double-entry wallet ledger is the single money authority.
- Business Accounts (`businesses` / `business_members`) is the proposed canonical
  membership/tenant model (ADR-003, to be ratified in Phase 2).
- `/api` becomes a deprecated alias of `/api/v1` (ADR-002, Phase 2).

## Next action

Phases 1 and 3 are complete. Phase 3 made money real (sandbox end-to-end, reconciliation, period
close, currency registry) and integrations honest (SMS retry, email channel, crash-safe outbox,
upload scanning) — all additive and config-gated default-off. Phase 2 (Foundation: API
versioning/deprecation contract, ratified tenancy model ADR-003, observability baseline) and Phase 4
(Commerce proof) start only after review. Re-run the gates after any external change: `ApiDocsTest`,
`verify-migrations.sh`, `ledger:verify`.
