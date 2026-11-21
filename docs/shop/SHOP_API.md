# SHOP_API.md — Shop endpoints added for the enterprise enhancement

Base prefix: `/api/v1` (the legacy `/api` alias is registered for the same routes).
All endpoints below require a Sanctum bearer token. Money values are integers in the
shop currency (`config('atutu.shop.currency')`, default `ATT`).

## Discovery

| Method | Path | Notes |
| --- | --- | --- |
| GET | `shop/home` | `categories`, `featured`, `new_arrivals`, `best_sellers`, `on_sale`, `top_vendors` (with `is_verified`/`business_plan`), `recently_viewed`, `for_you`, `buy_again`, `account`. |
| GET | `shop/account` | Shop account strip: `membership`, `loyalty` (points, tier, next tier), `coupons` (member-only filtered), `seller` (vendor + business plan entitlements/usage). |
| GET | `shop/recommendations?limit=8` | `for_you[]` and `buy_again[]` product lists based on view and purchase history. |
| GET | `shop/brands?limit=40` | `data[] = {name, products_count}` from visible products. |
| GET | `shop/recently-viewed?limit=10` | Most recently viewed visible products for the caller. |
| GET | `shop/products/suggestions?q=&limit=6` | Type-ahead products + categories. |
| POST | `shop/products/{product}` view tracking | Recorded automatically by `GET shop/products/{product}`. |

Catalog filtering (`GET shop/products`) supports `category`, `vendor`, `type`, `q`,
`sort` (`newest|price_asc|price_desc|name|rating`), `in_stock`, `price_min`, `price_max`,
`brand`, `rating_min`, `condition`, `featured`, `on_sale`, `before_id`, `page`, `limit`.

## Address book and checkout

| Method | Path | Notes |
| --- | --- | --- |
| GET | `addresses` | Caller's saved addresses, default first. |
| POST | `addresses` | `{label?, name, phone, address, city?, region?, postal_code?, is_default?}`. The first address becomes default automatically. |
| PATCH | `addresses/{address}` | Same fields, partial. Clearing the default promotes another address. |
| DELETE | `addresses/{address}` | Promotes another address when the default is removed. |
| POST | `addresses/{address}/default` | Marks this address as the checkout default. |
| POST | `orders` | Accepts `shipping_address_id` (saved address snapshot), `shipping_address{}` plus `save_address: true`, `payment_method_id`, `use_wallet`, `coupon_code`, `points_redeemed`. |

Member-only coupons (`coupons.members_only`) are hidden from `shop/coupons` and rejected by
`shop/checkout/quote` / `orders` for non-members.

## Coupons

| Method | Path | Notes |
| --- | --- | --- |
| GET | `shop/coupons?status=&with_cart=1` | Customer wallet. `status` is `available` (default), `used`, `expired`, `upcoming`, `paused` or `all`; `meta.counts` holds every bucket. `with_cart=1` adds `cart_eligible` / `cart_reason`. |
| POST | `shop/coupons/validate` | `{coupon_code, points_redeemed?, fulfillment_type?}`. Always `200`; `data.valid`, `data.reason` and `data.message` explain the outcome. `cart_checked` is false when the cart is empty. |
| GET | `shop/coupons/best` | `fulfillment_type?`. Returns the coupon with the largest discount for the current cart, or `data: null`. |
| GET | `vendor/coupons?status=` | Seller's own vendor-issued coupons with `redemptions_count`, redemption totals and bucket counts. |
| POST | `vendor/coupons` | Creates a seller coupon. The server forces `issuer=vendor`, `applies_to=vendor` and the caller's `vendor_id`. |
| PUT/PATCH | `vendor/coupons/{coupon}` | Partial update; `usage_limit` cannot drop below `used_count`. Only the owning seller can edit (403/404 otherwise). |
| POST | `vendor/coupons/{coupon}/toggle` | Pause or reactivate an owned coupon. |
| DELETE | `vendor/coupons/{coupon}` | Deletes a coupon with no redemption history; otherwise `422` asks the seller to pause it. |

Coupon payloads expose `issuer` / `issuer_label`, `scope_label` / `scope_name`,
`vendor`, `remaining_uses`, `used_by_you`, `user_status`, `can_redeem` and
`unavailable_reason` / `unavailable_message`. Rule failures use these reason
codes: `invalid_code`, `inactive`, `not_started`, `expired`, `usage_limit`,
`user_limit`, `members_only`, `min_spend`, `not_applicable`,
`seller_unavailable`.

Checkout re-validates the coupon after taking a row lock, re-checks the per-user
limit and increments `used_count` atomically. Cancelling an order deletes its
redemption and restores the counter. Admins can duplicate a coupon, bulk
activate/pause codes, and deleting a coupon with history pauses it instead.

## Wishlist

| Method | Path | Notes |
| --- | --- | --- |
| GET | `shop/wishlist` | Hides deleted/unpublished products and suspended vendors. |
| POST | `shop/wishlist` | `{product_id, product_variant_id?}`; 201 when newly added. |
| DELETE | `shop/wishlist/{product}?variant=` | Removes one line (variant key `''` when no variant). |
| DELETE | `shop/wishlist` | Clears the list. |
| POST | `shop/wishlist/{product}/move-to-cart` | `{variant?, product_variant_id?, quantity?}`; validates stock, upserts the cart line, removes the wishlist line, returns the cart payload. 404 when the line is absent. |

## Reviews

| Method | Path | Notes |
| --- | --- | --- |
| GET | `shop/products/{product}/reviews` | Adds `rating_distribution {5..1}`, `helpful_count`, `my_helpful`, `images`; only approved reviews are returned. |
| POST | `shop/products/{product}/reviews` | Verified buyers only; `{rating, comment?, images?[]}`. |
| GET | `shop/my-reviews?status=&before_id=&limit=` | Caller's reviews with moderation `summary`. |
| POST | `shop/reviews/{review}/helpful` | 201 when the vote is new; 422 for your own review. |
| DELETE | `shop/reviews/{review}/helpful` | Removes the vote. |
| POST | `shop/reviews/{review}/report` | `{reason: spam|abuse|off_topic|other, note?}`; 201 when new. |

## Vendors / following

| Method | Path | Notes |
| --- | --- | --- |
| GET | `shop/following` | Followed vendors with `followers_count` and `products_count`. |
| POST | `shop/vendors/{vendor}/follow` | Active vendors only; 201 first time, 200 on repeat. |
| DELETE | `shop/vendors/{vendor}/follow` | Idempotent. |

## Orders, tracking and returns

| Method | Path | Notes |
| --- | --- | --- |
| GET | `orders/{order}/tracking` | Owner only. `timeline` from `order_events`, `shipments` from `vendor_shipments` (never fabricated), `returns`, `can_cancel`, `can_request_return`, `return_window_days`, `return_window_ends_at`. |
| GET | `orders/{order}/returns` | Returns linked to the order. |
| POST | `orders/{order}/returns` | `{items:[{order_item_id, quantity}], reason, description?, evidence?[]}`. Paid physical items only, within `ATUTU_SHOP_RETURN_WINDOW_DAYS` (default 7). One request per vendor; platform items produce a `vendor_id = null` request. Refund is computed from `order_items.meta.payable` prorated by quantity. |
| GET | `shop/returns?status=&before_id=&limit=` | Caller's returns, newest first. |
| GET | `shop/returns/{return}` | Owner only (404 otherwise). |
| POST | `shop/returns/{return}/cancel` | Allowed while `requested` or `approved`. |
| POST | `shop/returns/{return}/ship` | `{tracking_number}`; allowed once approved. |

Return lifecycle: `requested → approved → shipped → received → refunded`, plus
`rejected` and `cancelled`. Every transition writes a `shop_return_events` row and a
buyer notification.

| POST | `orders/{order}/pay` | `{payment_method_id?}`, `{use_wallet:true}`, or `{provider:"wave"}`. Hosted checkout returns `202` with `payment` plus `redirect_url`; the order stays unpaid until the signed provider callback. Rejects paid, cancelled and payment-window-expired orders. Send `Idempotency-Key`. |
| POST | `orders` | Place an order from the cart. Send `Idempotency-Key` to make retries safe. |
| POST | `wallet/topups/wave` | `{amount}`; returns `202` with a pending `payment` and `redirect_url` (wallet endpoint, listed here for the checkout flow). |
| POST | `payments/wave/callback` | Public provider callback (no bearer token). Verified by HMAC-SHA256; `PAYMENT_CONFIRMED` settles, replays are idempotent. |

## Vendor operations

| Method | Path | Notes |
| --- | --- | --- |
| POST | `vendor/products/{product}/variants` | `{name, options?, sku?, price?, sale_price?, sale_ends_at?, stock_quantity?, image_url?, is_active?, position?}`. Digital products cannot have variants. |
| PATCH | `vendor/products/{product}/variants/{variant}` | Same fields; `sale_price` must be below the regular price. |
| DELETE | `vendor/products/{product}/variants/{variant}` | Returns the updated product payload. |
| POST | `vendor/products/{product}/images` | Multipart `image` (JPEG/PNG/WebP, max 5 MB) + optional `alt`; adds a gallery row. |
| DELETE | `vendor/products/{product}/images/{image}` | Removes one gallery row; clears the cover if it pointed at the same URL. |
| GET | `vendor/returns?status=` | Returns addressed to the caller's shop. |
| GET | `vendor/returns/{return}` | 404 when the return belongs to another shop. |
| POST | `vendor/returns/{return}/approve` | `{note?}`. |
| POST | `vendor/returns/{return}/reject` | `{note}` required. |
| POST | `vendor/returns/{return}/receive` | Allowed from `approved` or `shipped`. |
| GET | `vendor/inventory?q=&stock=in_stock|low_stock|out_of_stock&page=&limit=` | Stock overview + `summary`. |
| GET | `vendor/products/{product}/inventory` | Stock plus the latest 20 ledger rows. |
| POST | `vendor/products/{product}/inventory` | `{quantity, product_variant_id?, reason?, note?}` — absolute stock, staged audit row. |
| GET | `vendor/products/{product}/inventory/history?before_id=&limit=` | Paged ledger. |
| GET | `vendor/analytics?days=7|30|90` | `summary` (gross, revenue, commission, orders, items_sold, growth, pending payout, wallet balance, returns, low stock), `daily`, `top_products`. |

Inventory ledger (`inventory_transactions`) is written for: `reservation` at checkout
(stock reserved), `cancellation` on cancel/expiry release, `return` when a refund restocks
an item, and `adjustment` for vendor stock edits. Types are exposed as
`reservation|sale|restock|adjustment|cancellation|return`.

## Admin operations

Admin routes require `users.is_admin` (403 `admin_only` otherwise) and are audited via
`AuditLogger`.

| Method | Path | Notes |
| --- | --- | --- |
| GET | `admin/shop/returns?status=&vendor_id=&q=&before_id=&limit=` | Marketplace-wide list + per-status `summary`. |
| GET | `admin/shop/returns/{return}` | Detail. |
| POST | `admin/shop/returns/{return}/approve` | Approve platform items or override a vendor. |
| POST | `admin/shop/returns/{return}/receive` | Mark received. |
| POST | `admin/shop/returns/{return}/reject` | `{note}` required. |
| POST | `admin/shop/returns/{return}/refund` | `{amount?, note?}`. Uses the original payment channel: wallet refunds credit the wallet, gateway refunds call `PaymentService::refund`; then restocks physical items and reverses vendor/platform earnings. |

## Idempotency

`POST orders` and `POST orders/{order}/pay` accept an `Idempotency-Key` header
(8–128 chars, `A-Za-z0-9._:-`). A completed key replays the stored response with
`Idempotency-Replayed: true`; reusing a key with a different body returns 422; a
concurrent duplicate returns 409. The web SPA sends a UUID key on every
authenticated write.

## Guarantees

- Ownership isolation: buyers get 404 for other users' orders/returns; vendors get 404
  for other shops' products/returns.
- Prices/refunds are always computed server-side from `order_items` snapshots; client
  values are never trusted.
- Refunds are idempotent (`refund_status` guard) and never exceed the return's
  `refund_amount`.
- Stock is reserved at checkout, released on cancel/expiry, and restocked on return
  refund; ledger rows let vendors and admins audit every movement.
