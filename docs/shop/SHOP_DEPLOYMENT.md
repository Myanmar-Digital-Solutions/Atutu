# SHOP_DEPLOYMENT.md — Applying the Shop enhancement safely

## Prerequisites

- PHP 8.3+ for production per `composer.json` (`"php": "^8.3"`). The local XAMPP
  box runs PHP 8.2.12 with the installed vendor tree; do not deploy on 8.2.
- MariaDB 10.4+ (JSON columns, long index names, `change()` support).
- A queue worker if `QUEUE_CONNECTION` is not `sync`.
- The scheduler running `php artisan schedule:work` (or cron `* * * * * php artisan schedule:run`).

## 1. Back up the database first

The local enhancement was applied after a full dump:

```bash
mysqldump -u root --no-tablespaces --single-transaction atutu \
  > storage/backups/atutu-before-shop-phase0-20261106.sql
```

On staging/production take an equivalent dump (or snapshot) and verify the file
size before running migrations. Do not run `migrate:fresh` or `db:wipe` on a
database with live orders.

## 2. Apply migrations

```bash
php artisan migrate:status          # confirm which Shop migrations are pending
php artisan migrate --force         # non-interactive; review status first
```

Expected Shop migrations (all additive on the forward path):

```
2026_11_04_000004_create_shop_tables            (already ran if shop is live)
2026_11_04_000017_create_product_reviews_table
2026_11_05_000002_add_shop_profile_fields_to_vendors
2026_11_11_000001_add_manual_payment_reviews
2026_12_03_000001_enhance_shop_marketplace
2026_12_08_000001_enhance_shop_experience       <- Phase 0 + 3
2026_12_08_000003_allow_shop_returns_without_vendor_order
2026_12_08_000004_enhance_product_reviews
2026_12_08_000005_create_shop_return_items
```

`2026_12_08_000001` backfills `cart_items.variant_key` before adding the unique
index. It is safe to re-run: every step checks for existing columns/tables.

Verify on MariaDB (tests run on SQLite and do not catch MariaDB-only issues):

```sql
SHOW COLUMNS FROM cart_items LIKE 'variant_key';
SHOW INDEX FROM cart_items WHERE Key_name = 'cart_items_user_product_variant_unique';
SHOW COLUMNS FROM orders LIKE 'payment_due_at';
SHOW COLUMNS FROM product_reviews LIKE 'status';
SHOW TABLES LIKE 'wishlist_items';
SHOW TABLES LIKE 'product_views';
SHOW TABLES LIKE 'product_images';
```

## 3. Configure environment

`.env.example` carries the new keys (do not commit real secrets):

| Variable | Default | Meaning |
| --- | --- | --- |
| `ATUTU_SHOP_PAYMENT_WINDOW_MINUTES` | 60 | Unpaid orders reserve stock for this long. |
| `ATUTU_SHOP_REVIEW_MODERATION` | false | New reviews need approval before counting. |
| `ATUTU_SHOP_RETURN_WINDOW_DAYS` | 7 | Return eligibility window (0 = no limit). |
| `ATUTU_SHOP_LOW_STOCK_THRESHOLD` | 5 | Low-stock badge in seller inventory. |
| `ATUTU_SHOP_IMAGE_DISK` | public | Product covers/gallery disk. |
| `ATUTU_SHOP_DIGITAL_DISK` | local | Paid music/ebook files (private). |
| `ATUTU_SHOP_DIGITAL_URL_TTL` | 3600 | Signed download URL lifetime (seconds). |
| `ATUTU_SHOP_DIGITAL_MAX_KB` | 102400 | Max digital upload size. |
| `ATUTU_PLATFORM_FEE_PERCENT` | 10 | Default commission (admin can override). |
| `ATUTU_SELLER_REGISTRATION_FEE` | 30000 | One-time seller fee. |
| `ATUTU_SELLER_NRC_DISK` / `_URL_TTL` | local / 900 | Private NRC documents. |
| `ATUTU_WAVE_ENABLED` | false | Enable WavePay hosted checkout. |
| `ATUTU_WAVE_BASE_URL` | `https://testpayments.wavemoney.io:8107` | Wave test host until production credentials are issued. |
| `ATUTU_WAVE_MERCHANT_ID` / `_SECRET` | – | Wave merchant credentials (staging only in `.env`). |
| `ATUTU_WAVE_FRONTEND_RESULT_URL` / `_BACKEND_RESULT_URL` | – | Public HTTPS return page and callback URL (port 443, CA-issued certificate). |
| `ATUTU_WAVE_TTL` | 600 | Wave payment request lifetime (Wave caps it at 600s). |

Then:

```bash
php artisan config:clear
php artisan cache:clear          # catalog category cache keys are versioned
php artisan route:clear
php artisan view:clear
php artisan storage:link         # if product covers are served from /storage
```

## 4. Scheduler

`routes/console.php` registers:

```php
Schedule::command('shop:release-abandoned-orders')->everyFiveMinutes()->withoutOverlapping();
```

Without a running scheduler, abandoned checkouts keep stock reserved forever and
`orders.payment_due_at` orders are never released. Confirm with:

```bash
php artisan schedule:list | grep shop
php artisan shop:release-abandoned-orders   # safe to run manually; prints cancelled count
```

## 5. Deploy the client assets

`public/web/index.html` references `app.js`/`styles.css` with a cache-busting
query; bump it when deploying client changes, and bump the service-worker shell
cache version in `public/web/sw.js` (or the equivalent registration) so installed
PWAs pick up the new Shop screens. Server-rendered admin/merchant pages need no
asset step beyond `view:clear`.

## 6. Smoke checks after deploy

Authenticated (Sanctum token) unless noted:

```bash
curl -s -H "Authorization: Bearer $TOKEN" https://<host>/api/v1/shop/home
curl -s -H "Authorization: Bearer $TOKEN" "https://<host>/api/v1/shop/products?price_min=20000&on_sale=1&limit=5"
curl -s -H "Authorization: Bearer $TOKEN" https://<host>/api/v1/shop/wishlist
curl -s -H "Authorization: Bearer $TOKEN" https://<host>/api/v1/shop/products/1
```

- `shop/home` must include `categories`, `featured`, `new_arrivals`,
  `best_sellers`, `on_sale`, `top_vendors`, `recently_viewed`.
- Product JSON must include `effective_price`, `on_sale`, `requires_variant`,
  `variants`, `images`; existing fields (`price`, `stock_quantity`, …) stay.
- A suspended vendor's product id must return 404.
- `POST /api/v1/orders` without an `Idempotency-Key` still works (the middleware
  is optional); with a key, replaying the same body returns the same order.

Run `php artisan test --filter=Shop` in the target checkout (SQLite) and, where
possible, re-run a real wallet purchase on staging before announcing.

### Wave staging check

With `ATUTU_WAVE_ENABLED=true` and the sandbox credentials set on staging:

```bash
curl -s -X POST https://<staging>/api/v1/wallet/topups/wave \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"amount":1000}'
```

- Expect `202`, `payment.status=pending`, and a Wave `redirect_url`.
- Complete the payment on Wave's test page. Wave must reach
  `POST /api/v1/payments/wave/callback`; the wallet is credited only after the
  hash verifies and only once. Replaying the same callback must not add money.
- A forged hash, the wrong merchant id or a mismatched amount must not settle.
- If Wave cannot reach the callback, check that the URL is public HTTPS on port
  443 with a CA-issued certificate; Wave rejects self-signed certificates.

## 7. Rollback

The migrations have `down()` methods but rolling back
`2026_12_08_000001` drops the new Shop tables and columns (wishlist, gallery,
views, payment window, review statuses). That is destructive to user data:

- Prefer a forward fix; restore from the dump only if the batch itself broke.
- If you must roll back, stop the scheduler and queue worker first, then
  `php artisan migrate:rollback --step=N` with `N` matching the batch, and
  restore the dump's Shop tables if buyers already used wishlist/reviews.

## 8. Operational notes

- Payment provider credentials are unchanged by this work; local uses the mock
  driver. Verify the production driver and callback URL before enabling checkout.
- Reverb websocket failures in the browser console are expected when Reverb is
  not running; they do not affect REST Shop flows.
- Disk ownership: the web server must be able to write to
  `storage/app/public` (covers/gallery) and `storage/app/private` (digital files,
  NRC documents).
- Category responses are cached for `atutu.cache.catalog_categories_ttl`
  (default 300 s). After changing category visibility, wait or clear cache.
