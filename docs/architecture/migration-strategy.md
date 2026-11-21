# Migration Strategy

## Ground rules

1. **Additive only.** No table drops, no column renames, no data resets in existing modules.
2. **Backup first.** Before any MariaDB migration run:
   `mysqldump -u root atutu > storage/backups/atutu-before-<change>-<date>.sql`.
3. **Tests first on SQLite, then verify on MariaDB.** SQLite `:memory:` applies all migrations,
   but does not catch MariaDB limits (64-char index names, generated columns, CHECK support).
   After every migration, run `php artisan migrate:status` and inspect the real schema.
4. **Dual API prefix.** Existing tests and consumers use `/api/...`; new clients use `/api/v1`.
   Both are registered from `routes/api.php` in `bootstrap/app.php`; do not remove either.
5. **No breaking response changes.** Add fields; remove/rename only with a documented contract
   change and frontend update.

## Current baseline

- Laravel 12.70.2, PHP 8.2.12, MariaDB `atutu`.
- `2026_11_29_000001_create_mingalarpar_market_tables` is **Ran** (14 tables).
- Legacy Mingalarpar tables and services remain in place.
- Test suite: ~688 tests / 6.4k assertions on SQLite.

## Phase mapping for new work

| Change | Migration | Rollback |
| --- | --- | --- |
| Recently viewed offers | new `create_mingalarpar_market_offer_views` | `dropIfExists` |
| Wallet aggregation | none (reads existing coupons/redemptions) | n/a |
| Savings analytics | none (reads savings ledger); optional indexes only | drop index |
| Merchant crew API | none (`merchant_users` exists); optional audit only | n/a |
| KYB documents | new `create_mingalarpar_market_merchant_documents` | `dropIfExists` |
| Campaigns | new `create_mingalarpar_market_campaigns` (+ pivot) | `dropIfExists` |
| Localization | no schema change | n/a |

## Execution checklist per migration

1. Write migration with explicit index names under 64 characters.
2. Run `php artisan migrate` locally; confirm `Ran`.
3. Run `php artisan test --filter <Module>`.
4. Inspect `SHOW CREATE TABLE` for the new tables.
5. Update `docs/openapi.yaml`, `README.md`, `STATE.md` and `docs/implementation/progress.md`.
6. Back up before any staging/production run.

## Frontend migration

The SPA keeps its vanilla JS architecture and mini-app router. New marketplace views are added
as new `view.name` cases in `renderMini()` and new builders in `app.js`; no framework or build
step is introduced. The legacy Mingalarpar card mini-app stays as-is; marketplace entry points
are additive.
