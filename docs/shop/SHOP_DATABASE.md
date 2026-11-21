# SHOP_DATABASE.md — Shop schema

All Shop tables are additive within the existing `atutu` database. Migrations
never drop or rewrite production data on the forward path; `down()` exists for
rollback but is not part of normal deployment. Money columns are `BIGINT` integer
ATT unless noted.

## Migration order

| Migration | Purpose | Status on local MariaDB |
| --- | --- | --- |
| `2026_11_04_000004_create_shop_tables` | `shop_categories`, `products`, `cart_items`, `orders`, `order_items`, `order_events` | Ran |
| `2026_11_04_000017_create_product_reviews_table` | `product_reviews` | Ran |
| `2026_11_05_000002_add_shop_profile_fields_to_vendors` | vendor shop profile columns | Ran |
| `2026_11_11_000001_add_manual_payment_reviews` | manual payment review columns | Ran |
| `2026_12_03_000001_enhance_shop_marketplace` | `product_variants`, `vendor_orders`, `shop_follows`, `shop_return_requests`, `shop_return_events`, marketplace columns | Ran |
| `2026_12_08_000001_enhance_shop_experience` | **Phase 0 + 3**: variant-aware cart identity, payment window, review moderation/verified, `is_featured`, `product_images`, `wishlist_items`, `product_views`, catalog indexes | Ran (2026-11-06) |
| `2026_12_08_000003_allow_shop_returns_without_vendor_order` | `shop_return_requests.vendor_order_id` nullable (platform items) | Ran |
| `2026_12_08_000004_enhance_product_reviews` | `product_reviews.images`, `product_review_votes`, `product_review_reports` | Ran |
| `2026_12_08_000005_create_shop_return_items` | `shop_return_items`, ledger link `inventory_transactions.shop_return_request_id` | Ran |

Before applying the batch locally, the database was dumped to
`storage/backups/atutu-before-shop-phase0-20261106.sql` (mysqldump,
`--single-transaction --no-tablespaces`). See `SHOP_DEPLOYMENT.md`.

## Tables added or changed by `2026_12_08_000001_enhance_shop_experience`

### `cart_items` (changed)

| Column | Type | Notes |
| --- | --- | --- |
| `variant_key` | `VARCHAR(32) NOT NULL DEFAULT ''` | Stable cart identity per variant. `''` = no variant (or the product has no variants). Backfilled from `product_variant_id`. |

Indexes: unique `cart_items_user_product_variant_unique (user_id, product_id, variant_key)`.
The old unique `(user_id, product_id)` was replaced by a plain index, so two
variants of the same product can coexist in one cart. The key intentionally uses
the string `''` rather than NULL because MySQL/MariaDB unique indexes accept
multiple NULLs and would allow duplicate "no variant" rows.

### `orders` (changed)

| Column | Type | Notes |
| --- | --- | --- |
| `payment_due_at` | timestamp, nullable | End of the stock reservation window (`atutu.shop.payment_window_minutes`, default 60). |
| `stock_reserved_at` | timestamp, nullable | Set once when checkout reserves stock. |
| `stock_released_at` | timestamp, nullable | Set once when the reservation is released; guards against double-releasing. |

Index `orders_unpaid_due_index (status, payment_status, payment_due_at)` backs
`shop:release-abandoned-orders`.

### `product_reviews` (changed)

| Column | Type | Notes |
| --- | --- | --- |
| `status` | `VARCHAR(20) DEFAULT 'approved'` | `pending|approved|rejected`. Existing rows stay approved. |
| `verified_purchase` | boolean, default false | True when the reviewer has a paid order containing the product. |
| `moderated_at` | timestamp, nullable | |
| `moderated_by` | FK `users.id`, nullable, `nullOnDelete` | |
| `images` | JSON, nullable | Added by `2026_12_08_000004`. |

Index `product_reviews_product_status_index (product_id, status, id)`.

### `products` (changed)

| Column | Type | Notes |
| --- | --- | --- |
| `is_featured` | boolean, default false | Drives the "Featured" rail; index `products_featured_index (is_featured, is_active)`. |

### `product_images` (new)

`id`, `product_id` (FK cascade), `url` (500), `alt` (200, nullable), `position`
(int), timestamps. Index `(product_id, position)`. Covers are stored on
`products.image_url`; this table is the gallery.

### `wishlist_items` (new)

`id`, `user_id` (FK cascade), `product_id` (FK cascade),
`product_variant_id` (FK `product_variants`, nullable, `nullOnDelete`),
`variant_key` (`VARCHAR(32) DEFAULT ''`), timestamps.
Unique `wishlist_user_product_variant_unique (user_id, product_id, variant_key)`,
index `(product_id, created_at)`.

### `product_views` (new)

`id`, `user_id` (FK cascade, nullable), `product_id` (FK cascade),
`viewed_at`, timestamps. Unique `(user_id, product_id)`; index
`(product_id, viewed_at)`. `GET shop/products/{product}` upserts one row per
authenticated viewer, so "recently viewed" is one entry per product.

### Catalog indexes

- `products_catalog_filter_index (is_active, vendor_id, shop_category_id, product_type)`
- `products_brand_index (brand)`

## Tables added or changed by `2026_12_17_*` (account and checkout enhancement)

### `user_addresses` (new)

Saved delivery addresses per customer: `label`, `name`, `phone`, `address`,
`city`, `region`, `postal_code`, `is_default`. `orders.shipping_address_id`
references it with `nullOnDelete`, while the immutable snapshot remains in
`orders.shipping_address` so deleting an address never rewrites order history.

### `coupons` (changed)

`members_only` boolean (default `false`) with `(members_only, is_active)` index.
Member-only coupons are filtered by `PricingService::availableCoupons` and
rejected in `applyCoupon` for customers without an active membership.

### `orders` (changed)

`shipping_address_id` nullable foreign key; `make_order`-style tests that use
`shipping_address{}` keep working because the snapshot is still required unless a
saved address is selected.

## Existing tables relevant to this work

- `product_variants` — per-variant price/sale/stock/image/position, unique SKU
  index, cascade with the product.
- `vendor_orders` — one row per `(order, vendor)`, payout/commission/release
  timestamps.
- `order_items` — immutable snapshots: `unit_price`, `quantity`, `line_total`,
  `variant_name`, `meta.payable`, `vendor_order_id`.
- `product_review_votes`, `product_review_reports` — unique per `(review, user)`.
- `inventory_transactions` — ledger with `type` (`reservation|sale|restock|adjustment|cancellation|return`),
  variant id and optional `shop_return_request_id`.
- `shop_return_requests`, `shop_return_items`, `shop_return_events` — RMA header,
  per-item refund shares, timeline.

## Data notes

- No live product has variants in the local database, so variant UI is exercised
  by tests only. The schema and API support it end to end; creating a variant
  requires no further migration.
- `product_views.user_id` is nullable for future anonymous tracking, but the
  current controller only records authenticated views.
- Test runs use SQLite `:memory:`; MariaDB specifics (index-name length, JSON,
  NULL uniqueness) are verified separately — see `SHOP_DEPLOYMENT.md`.
