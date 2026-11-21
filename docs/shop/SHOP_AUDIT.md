# SHOP_AUDIT.md — Existing Shop Mini App Audit

- **Project:** Atutu (Laravel 12.70.2, PHP ^8.3, XAMPP MariaDB + SQLite tests)
- **Audit date:** 2026-11-06
- **Scope:** `app/Modules/Shop`, Shop routes, `public/web` Shop screens, admin Shop console, Shop migrations/tests
- **Mode:** read-only; no files changed during the audit
- **Verification baseline:** `php artisan test --filter "ShopTest|ShopFulfillmentTest|VendorShopTest|CommerceTest|ProductDetailsTest|DigitalProductTest"` → **50 passed / 642 assertions** (30.78s)
- **Related but out of scope:** `Marketplace` (peer listings), `Mingalarpar` market (member-discount coupons), `Delivery` (courier bookings). These are separate domains and must not be merged into Shop.

---

## 1. Executive summary

The Shop module is **not a greenfield mini app**. It already implements a functioning commerce core:

- product catalog, categories, search, sorting, stock filtering
- per-user cart with stock caps
- multi-vendor checkout with per-shop shipping, automatic discounts, coupons, membership discounts, loyalty points
- wallet and saved-method payments, pay-later, cancellation with stock restoration + wallet refund
- vendor application/verification, commission split, wallet payouts, seller product management
- vendor fulfillment via per-vendor shipments with tracking numbers
- digital products (music/eBooks) with signed access
- coupon/discount admin CRUD, product/vendor/order admin CRUD, CSV exports
- Solid ownership checks (IDOR protection) on carts, orders, vendor products, payment methods
- 50 passing domain tests

The gap to the "enterprise e-commerce" target is concentrated in **customer experience and lifecycle depth**, not in the core money path:

| Area | Current maturity | Target gap |
|---|---|---|
| Catalog + search | Working, basic | No home merchandising, collections, galleries, brands, attributes, price/rating filters, suggestions |
| Variants | **Schema + model only, not wired** | No API, admin, cart, stock, or UI support |
| Cart | Working | Single-line only; no variant, selection, coupon UI, quote, or delivery options in UI |
| Checkout | Working backend | UI only name/phone/address/city/note + wallet tickbox |
| Payments | Wallet + mock gateway | No provider callbacks, COD, signature verification, real KBZPay/Wave/MMQR adapters |
| Orders | pending→processing→shipped→completed | No confirmed/packed/delivered/returned states, weak transition guards, no tracking UI |
| Returns/refunds | **Schema + models only, no routes/UI** | No customer request, vendor decision, admin queue, refund linkage |
| Wishlist | **Absent** | Entire feature missing |
| Reviews | Basic upsert, no eligibility | No verified purchase, moderation, images, votes, reports |
| Inventory | Single stock column, decrement at order | No reservations, expiry, ledger, alerts, variant stock, oversell protection beyond row locks |
| Admin | Single `is_admin` boolean | No role-based permissions, no review/return/inventory/variant/report sections |
| Analytics | Generic platform analytics only | No Shop sales/revenue/inventory/refund reports |
| Notifications | Order events exist | No dedupe/idempotency, limited targets |

**Verdict:** The Shop backend is a credible v1. It can be enhanced additively; no rebuild is required. The critical correctness issues are variants, unpaid-order stock reservation, the sale-price UI bug, and review eligibility. Those should be fixed before adding surface area.

---

## 2. Existing architecture

### 2.1 Backend

Laravel monolith organized as `app/Modules/<Module>`; Shop is a self-contained module.

```
app/Modules/Shop/
  Http/Controllers/   BusinessShopController, CartController, CatalogController,
                      OrderController, ReviewController, ShopPromotionController,
                      VendorController, VendorOrderController, VendorProductController
  Http/Resources/     Product, Category, Order, OrderItem, ProductReview, Vendor,
                      Coupon, Discount
  Models/             Product, ProductVariant, ShopCategory, CartItem, Order,
                      OrderItem, OrderEvent, Coupon, CouponRedemption, Discount,
                      ProductReview, Vendor, VendorOrder, VendorShipment,
                      ShopFollow, ShopReturnRequest, ShopReturnEvent
  Services/           CartService, CheckoutService, PricingService,
                      FulfillmentService, VendorEarningsService,
                      ProductAccessService, ShopCatalogService
  Support/            DigitalProductStorage, SellerDocumentStorage
```

Request path: `routes/api.php` → controller → service → Eloquent model → MariaDB. Money is integer ATT units, no floats. All cart catalogs are per-user and ownership is enforced manually (no Shop policies).

### 2.2 API surface (all under `/api/v1`, `auth:sanctum` unless noted)

| Method | Path | Purpose |
|---|---|---|
| GET | `/shop/categories` | Active categories, optional `type`, 300 s cache |
| GET | `/shop/products` | Catalog: `category`, `vendor`, `type`, `q`, `sort`, `in_stock`, `before_id` or `page`, `limit` |
| GET | `/shop/products/{product}` | Detail + rating aggregate |
| GET | `/shop/products/{product}/related` | Same-category fill |
| GET | `/shop/products/{product}/access` | Digital entitlement + signed URLs |
| GET | `/shop/products/{product}/reviews` | Paged reviews + summary + own review |
| POST/DELETE | `/shop/products/{product}/reviews` | Upsert/delete own review |
| GET | `/shop/library` | Owned digital items |
| GET | `/shop/coupons` | Coupons redeemable by the user |
| GET | `/shop/discounts` | Active automatic discounts |
| POST | `/shop/checkout/quote` | Price quote with `coupon_code`, `points_redeemed` |
| GET/POST/PATCH/DELETE | `/shop/cart[/{item}]` | Cart summary/add/update/remove/clear |
| GET | `/orders` | Latest 50 orders |
| POST | `/orders` | Place order (`throttle:orders`, `idempotent`) |
| GET | `/orders/{order}` | Order detail |
| POST | `/orders/{order}/cancel` | Cancel + restore + refund |
| POST | `/orders/{order}/reorder` | Re-add physical items |
| POST | `/orders/{order}/pay` | Pay later (`throttle:payments`, `idempotent`) |
| GET | `/shop/vendors/{vendor}` | Public shop profile |
| GET | `/businesses/{business}/shop` | Business-linked storefront |
| GET/POST/PATCH/DELETE | `/vendor` | Seller application/profile/logo/NRC |
| GET/POST/PATCH/DELETE | `/vendor/products[/{id}]` | Seller product CRUD + image/file upload |
| GET | `/vendor/orders[/{order}]` | Seller-scoped order list/detail |
| POST | `/vendor/orders/{order}/fulfillment` | Per-vendor shipment status/tracking |

Public (no token): `GET /shop/categories`, `/shop/products*`, `/shop/vendors/{vendor}`, `/businesses/{business}/shop` (they sit in the public route block; authenticated-only endpoints are cart/orders/reviews/coupons).

### 2.3 Member web client (`public/web`)

Single-file vanilla JS SPA (`app.js`, ~18.8k lines) with a mini-app stack. Shop stages:

| Stage | Handler | What exists |
|---|---|---|
| `shop` | `buildShop` (`app.js:5344`) | search, category chips, in-stock chip, sort, grid, load more |
| `product` | `buildProduct` (`app.js:5508`) | single image, price, stock line, qty, add to cart, share, digital access, related rail |
| `cart` | `buildCart` (`app.js:5939`) | line rows, qty, remove, clear, totals, inline checkout form |
| `orders` | `buildOrders` (`app.js:5835`) | cards with event timeline, buy again, cancel |
| `order-success` | `buildOrderSuccess` (`app.js:5995`) | number/total/status |
| `businessShop` | `buildBusinessShop` (`app.js:4829`) | business storefront grid |
| `digital-store` | `buildDigitalStore` (`app.js:17527`) | music/eBook catalog |
| `library` | `buildLibrary` (`app.js:17695`) | owned files, audio, download |
| `coupons` | `buildCoupons` (`app.js:14845`) | coupon/discount browser |

Shop entry: Mini Apps tile (`MiniAppsSeeder` line 27), dispatched through `openMiniApp`.

### 2.4 Admin console (`resources/views/admin`, session auth)

Routes live under `Route::middleware('admin')` in `routes/web.php`:

- `AdminShopController`: overview (`/admin/shop`), products (all/music/ebooks), create/edit/show, quick toggle/stock/price/duplicate, bulk dedupe, CSV export, inline category CRUD, orders list/export/detail/status.
- `AdminVendorController`: list/export/bulk/show/approve/reject/status/verification/commission/business links.
- `AdminCouponController`, `AdminDiscountController`: CRUD/toggle/export.
- `AdminModuleSettingsController` → Shop settings group (`platform_fee_percent`, currency, store name, shipping fee, max qty, registration fee, digital TTL).
- Sidebar group **Commerce** (`admin/layouts/app.blade.php:94-133`).

### 2.5 Platform services reused

- **Wallet** `WalletService::debit/credit/recordPlatformFee` with double-entry ledger; reasons `purchase`, `refund`, `vendor_sale`, `vendor_reversal`, `platform_fee`, `platform_fee_reversal`.
- **Payments** `PaymentService::charge`, `refund`, `recordWalletCharge`; `Payment`/`PaymentMethod`; gateway driver `mock` only.
- **Notifications** `NotificationService::notify`, types `order.paid`, `order.cancelled`, `order.digital_ready`, `order.fulfillment`, `vendor.sale`, `seller.application_*`; deep links via `NotificationTarget`.
- **Integrations** `IntegrationEventBridge::event('order.created', ...)` → outbound signed webhooks + push.
- **Memberships/Loyalty** membership discount + free shipping + points earn/redeem/refund.
- **Security** `AuditLogger` (`order.placed`, `order.cancelled`, `order.payment_attempted`, vendor actions).
- **Rate limiting** named limiters `orders` 10/min, `payments` 10/min, `reviews` 15/min, `media` 30/min, `idempotent` middleware.

---

## 3. Existing database inventory (Shop-relevant)

| Table | Purpose / key columns |
|---|---|
| `shop_categories` | name, slug, description, position, is_active |
| `products` | vendor_id, shop_category_id, name, slug, product_type (`physical/music/ebook`), price, sale_price, sale_ends_at, currency, stock_quantity, brand, condition, weight/dimensions, tags JSON, variant_options JSON, warranty/return policy, image_url, digital_* metadata, is_active, softDeletes |
| `product_variants` | product_id, name, options JSON, sku, price, sale_price, sale_ends_at, stock_quantity, image_url, is_active, position |
| `cart_items` | user_id, product_id, `product_variant_id` (nullable, **unused**), quantity; non-unique `(user, product, variant)` index |
| `orders` | user_id, number, status, payment_status, subtotal, shipping_fee, discounts (`discount_total`, `membership_discount`, `coupon_discount`, `shop_coupon_discount`), coupon link, points, total, currency, payment_method_id, shipping_address JSON, shipping_details JSON, note, placement/payment/cancel timestamps |
| `order_items` | order_id, `vendor_order_id` (nullable, **never populated**), product_id, `product_variant_id` (nullable, **never populated**), variant_name, name, sku, unit_price, quantity, line_total, seller/platform discount, commission_amount, vendor_amount, payout_status, meta JSON |
| `order_events` | order_id, `vendor_order_id` (nullable), status, note, actor_id, created_at |
| `vendor_orders` | **Created but unused** — no code writes/reads it |
| `vendors` | user_id, name, slug, description, logo, phone/socials, NRC, address/city, payout details, shipping_fee, free_shipping_threshold, delivery_note, status, is_verified, commission_rate |
| `vendor_shipments` | order_id, vendor_id, `vendor_order_id` (nullable), status, carrier, tracking_number, note, shipped/completed timestamps |
| `coupons` | code, type (percent/fixed), value, min_subtotal, max_discount, usage/per-user limits, used_count, applies_to (`all/category/product/vendor`), scope FK, window, is_active, issuer |
| `coupon_redemptions` | coupon_id, user_id, order_id, discount_amount; unique (coupon, order) |
| `discounts` | automatic discounts, scope, priority, window |
| `product_reviews` | product_id, user_id, rating, comment; unique (product, user); **no status/verified/images** |
| `shop_follows` | user_id, vendor_id; unique pair — **no API/UI uses it** |
| `shop_return_requests` | order/vendor_order/user/vendor, status, reason, evidence JSON, refund_amount/status, timestamps — **no API/UI/admin uses it** |
| `shop_return_events` | return request event log — **unused** |
| `business_vendor` | many-to-many shops ↔ businesses |

Supporting platform tables: `payments`, `payment_methods`, `wallet_transactions`, `wallets`, `loyalty_*`, `memberships`, `user_notifications`, `audit_logs`, `webhook_deliveries`.

### Data-model gaps

- No `wishlist`/`wishlist_items`.
- No `product_images` gallery (single `image_url`).
- No `product_brands` / `product_attributes` / attribute values.
- No `inventory_transactions`, `stock_reservations`.
- No saved `addresses`; no `shipping_methods`, `shipping_zones`, `shipping_rates`.
- No `shipments` beyond per-vendor `vendor_shipments`; no delivery-provider reference table.
- No review moderation/eligibility columns.
- No `shop_collections` / merchandising.
- `vendor_orders` and `shop_return_*` are dead schema until wired.
- `cart_items.product_variant_id` has no uniqueness constraint that includes variant, so variant-aware carts need a schema fix.

---

## 4. What works (verified by tests)

- Catalog listing/filtering by category, vendor, type, stock; sorting by newest/price/name/rating; search by name/description/SKU.
- Sale prices are applied by the backend (`PricingService`, `CheckoutService`), including expired-sale fallback.
- Cart add/update/clear, stock caps, per-user privacy.
- Checkout: transaction + `lockForUpdate`, stock validation, decrement, order + events, cart clear.
- Automatic discounts, membership discount, free shipping, coupon single-use + per-user limit + cancel restoration, loyalty points earn/redeem/refund.
- Wallet checkout and saved-method checkout; pay-later; second payment rejected; shipping charged once per shop with free-shipping threshold.
- Cancel restores stock, refunds wallet, reverses vendor earnings/platform fee.
- Vendor apply/edit/verify/suspend, commission split, payouts to vendor wallet, seller-scoped order visibility.
- Per-vendor fulfillment with status transitions, tracking, buyer notifications; admin status mirrored to shipments.
- Product image upload (vendor) and digital file access control/library.
- Admin product CRUD, order status/refund, coupon/discount CRUD, vendor bulk actions, CSV exports.
- Ownership/IDOR checks on orders, carts, payment methods, vendor products.

---

## 5. Defects and risks found

Severity: **P0** = wrong money/stock or security; **P1** = core flow broken/misleading; **P2** = missing capability; **P3** = polish/perf.

### P0 — correctness / money / stock

1. **Variants are dead end-to-end.**
   Evidence: `ProductVariant`, `Product::requiresVariant()`, `variantFor()`, `cart_items.product_variant_id`, `order_items.product_variant_id/variant_name` exist, but `grep product_variant_id` finds **no usage** outside models/migrations. `CartController` ignores variants; `CheckoutService` prices and decrements the parent product only; `ProductResource` never exposes variants; admin/UI have no variant support.
   Impact: variant stock/price/SKU cannot be sold correctly; parent-stock fallback can oversell a variant; products whose stock lives only on variants can be reported out of stock (`CartController:44`) or sold from parent stock.
2. **Unpaid orders hold stock indefinitely.** `CheckoutService::place` decrements stock when the order is created, before payment. There is no reservation expiry, no `payment_due_at`, and no job releasing abandoned unpaid orders. Stock can be permanently depleted by unpaid orders until someone cancels.
3. **Client ignores sale prices.** `app.js:5339` renders `product.price`; `app.js:5542-5548` computes the product total from `product.price`, while the server bills `effective_price` (`Product::effectivePrice()`). Customers see the pre-discount price and may pay less than shown — a trust/compliance problem.
4. **Review eligibility is not enforced.** `ReviewController::store` allows any authenticated user to review any active product. No purchase check, no `verified_purchase`, no moderation. The master prompt requires verified-purchase-only reviews.
5. **No real payment verification.** Only `wallet` and the `mock` gateway exist; there are no provider callbacks, signature verification, or idempotent callback processing. Any future KBZPay/Wave/MMQR integration must not be faked; an adapter boundary is required. Today the frontend cannot mark an order paid, which is correct, but there is no path to integrate a real provider.
6. **Idempotency is opt-in and unused by the web client.** `POST /orders` and `/orders/{id}/pay` use `idempotent`, but `public/web/app.js` never sends an `Idempotency-Key`, so double-submit protection is inert for the main client. Duplicate orders/payments are prevented only by UI button disabling.

### P1 — broken or misleading flows

7. **Checkout UI cannot use coupons or points.** The coupons screen tells users to paste a code at checkout (`app.js:14889`), but `buildCheckoutForm` (`app.js:5755-5814`) has no coupon or points input and never calls `/shop/checkout/quote`.
8. **Pay-later is unreachable from the UI.** Orders can be created unpaid and `OrderResource` exposes `can_pay`, but no screen calls `POST /orders/{id}/pay`; order cards do not show payment status.
9. **No saved payment-method selector at checkout.** Only "Pay from wallet" is offered.
10. **Shipping/address is minimal and hardcoded.** City defaults to `Yangon` (`app.js:5759`); no township, saved addresses, delivery method, instructions, or shipping breakdown despite the API returning `shipping[]` and `free_shipping`.
11. **Returns are not implemented despite schema.** No customer request, vendor decision, admin queue, or refund linkage.
12. **Order lifecycle is shallow and weakly guarded.** Only pending/processing/shipped/completed/cancelled/refunded exist; admin can jump pending→completed (`AdminShopController` status action); no confirmed/packed/out-for-delivery/delivered/failed/return states; no transition history for admin changes beyond generic events.
13. **Product detail lacks required content.** No gallery, SKU, brand, specifications, merchant block, reviews/rating display, delivery info, wishlist, or Buy Now.
14. **No shop home.** The Shop tile opens a catalog list, not a homepage with hero, featured categories/products, new arrivals, best sellers, collections, recently viewed, brands, or storefronts.

### P2 — missing capabilities

15. **No wishlist** (tables, API, UI).
16. **No recently viewed, search history, or search suggestions.**
17. **Catalog filters are thin:** backend supports category/vendor/type/q/in_stock/sort only; no price range, brand, rating, availability window, or attribute filters. No price/brand/rating UI.
18. **No product gallery/brands/attributes/collections.**
19. **No inventory ledger, reservations, low-stock alerts, adjustments, or out-of-stock automation.**
20. **No shipping methods/zones/rates or delivery time estimates.**
21. **No review moderation queue, helpful votes, reports, or review images.**
22. **No admin variants, brands, attributes, inventory, returns, shop payments/refunds, review moderation, shop reports, or audit-specific shop view.**
23. **No role-based authorization.** Admin access is a single `is_admin` boolean (`User::isAdmin()`); no Shop Manager/Product Manager/Order Manager/Inventory Manager/Customer Support/Merchant roles, no policies. Hiding buttons is not permission enforcement.
24. **Vendor payouts are read-only aggregates.** No payout release/mark-paid, batch export, or settlement report.
25. **Notifications are not deduplicated.** Repeated fulfillment changes or webhook retries can create duplicate rows; `NotificationService::notify` inserts unconditionally.

### P3 — performance / quality

26. **Order list is capped at 50** with no pagination; admin order lists are paginated but shop analytics are recomputed per request.
27. **Search uses `%term%` LIKE on `name/description/sku`** with no supporting index; leading wildcard cannot use a B-tree index.
28. **`Product::displayPrice()`** may issue a variants query per product if used in listings; currently unused.
29. **`CatalogController::show`/`ReviewController::assertVisible`** do not reject products whose vendor is suspended (only `is_active`), unlike product listings.
30. **Documentation drift:** `README.md` documents `address` while the API requires `shipping_address`; `STATE.md` says PHP 8.2 while `composer.json` requires ^8.3; OpenAPI omits some behavior (variants, returns, wishlist once added).
31. **Test gaps:** no variant tests, no returns tests, no concurrency/overselling test, no rate-limit 429 test, no duplicate-checkout test, no callback/signature tests (no callbacks exist), no minimum-wallet-balance checkout test, no price/brand/rating filter tests, no admin review/return/inventory tests. `tests/Unit` has only the example test.

---

## 6. Files requiring modification (impact map)

### Core catalog / variants
- `app/Modules/Shop/Models/Product.php` — variant-aware price/stock helpers
- `app/Modules/Shop/Models/ProductVariant.php` — validation/normalization
- `app/Modules/Shop/Models/CartItem.php` — variant relation + fillable
- `app/Modules/Shop/Http/Resources/ProductResource.php` — variants/gallery/rating/specs
- `app/Modules/Shop/Http/Controllers/CatalogController.php` — filters, home, search suggestions
- `app/Modules/Shop/Services/ShopCatalogService.php` — visible scope + eager loads
- `app/Modules/Shop/Http/Controllers/VendorProductController.php` — variant CRUD + gallery
- `app/Modules/Shop/Http/Resources/OrderItemResource.php` — variant snapshot

### Cart / pricing / checkout
- `app/Modules/Shop/Http/Controllers/CartController.php` — variant selection, selection flags
- `app/Modules/Shop/Services/CartService.php` — variant lines, payload
- `app/Modules/Shop/Services/PricingService.php` — variant price/stock, shipping methods, quote
- `app/Modules/Shop/Services/CheckoutService.php` — variant stock, reservations, idempotency, lifecycle
- `app/Modules/Shop/Http/Controllers/OrderController.php` — checkout validation, addresses, duplicate guard
- `app/Modules/Shop/Http/Controllers/ShopPromotionController.php` — quote with shipping/address options

### Orders / fulfillment / returns
- `app/Modules/Shop/Models/Order.php` — new states + transition map
- `app/Modules/Shop/Services/FulfillmentService.php` — lifecycle sync, delivery states
- `app/Modules/Shop/Models/ShopReturnRequest.php` + new service/controller — returns
- `app/Modules/Shop/Http/Controllers/OrderController.php` — tracking + return request endpoints
- `routes/api.php` — new routes

### Wishlist / reviews
- `app/Modules/Shop/Http/Controllers/ReviewController.php` — eligibility + moderation
- New `WishlistController`, `WishlistItem` model, routes
- New review vote/report endpoints if scoped

### Admin
- `app/Http/Controllers/Admin/AdminShopController.php` — state machine, variants, inventory, reviews, returns, reports
- New admin controllers: `AdminShopReturnController`, `AdminProductVariantController`, `AdminInventoryController`, `AdminShopReportController`
- `routes/web.php` — admin routes
- `resources/views/admin/shop/**` — new tabs/pages
- `resources/views/admin/layouts/app.blade.php` — navigation
- `config/settings.php` — shipping/inventory/review settings
- Role/permission migration + middleware/policies (platform-wide decision)

### Member web client
- `public/web/app.js` — shop home, product gallery/variants/reviews/wishlist, filters, checkout (coupon/points/address/method/pay-later), order detail/tracking/returns, wishlist, recently viewed, search history
- `public/web/index.html` — entry points if needed
- `public/web/styles.css` — new components
- Service worker cache version bump

### Tests / docs
- `tests/Feature/ShopTest.php`, `ShopFulfillmentTest.php`, `VendorShopTest.php`, `CommerceTest.php`, `ProductDetailsTest.php`, `DigitalProductTest.php`
- New `tests/Feature/ShopVariantsTest.php`, `ShopWishlistTest.php`, `ShopReturnsTest.php`, `ShopInventoryTest.php`, `ShopReviewModerationTest.php`, `ShopAdminRolesTest.php`
- `docs/openapi.yaml`, `README.md`, `STATE.md`, `docs/shop/*`

---

## 7. Recommended migrations (additive only; no destructive changes)

| # | Migration | Contents |
|---|---|---|
| 1 | `2026_12_08_000001_create_shop_wishlist_tables` | `wishlists` (user), `wishlist_items` (wishlist, product, variant nullable, unique triple) |
| 2 | `2026_12_08_000002_add_shop_review_moderation` | `status` (`pending/approved/rejected`), `verified_purchase`, `moderated_at/by`, `helpful_count`; new `product_review_votes`, `product_review_reports` |
| 3 | `2026_12_08_000003_add_shop_inventory` | `inventory_transactions` (product/variant, delta, reason, actor, reference), `stock_reservations` (order_item, qty, expires_at, released_at), indexes |
| 4 | `2026_12_08_000004_add_shop_variant_cart_uniqueness` | replace `(user, product)` semantics with unique `(user, product, variant)` (nullable-safe strategy for MariaDB/SQLite); backfill variant snapshot on order items |
| 5 | `2026_12_08_000005_create_shop_addresses_and_shipping` | `addresses` (user, label, name, phone, address, city/township, lat/lng, is_default), `shipping_methods`, `shipping_zones`, `shipping_rates` |
| 6 | `2026_12_08_000006_create_shop_merchandising` | `product_images`, `shop_brands`, `product_attributes`, `product_attribute_values`, `shop_collections`, `shop_collection_products`, `products.is_featured` |
| 7 | `2026_12_08_000007_add_shop_order_lifecycle` | `confirmed_at`, `packed_at`, `delivered_at`, `payment_due_at`, `stock_reserved_at`, `stock_released_at`; `order_status_histories` if separating from `order_events` |
| 8 | `2026_12_08_000008_add_shop_return_workflow` | extend `shop_return_requests` (refund payment link, evidence, policy snapshot); indexes; no drops |
| 9 | `2026_12_08_000009_add_shop_roles` | `admin_roles`/`permissions`/`role_user` **or** `users.shop_role` + gates — requires an explicit decision (platform-wide) |
| 10 | `2026_12_08_000010_add_shop_search_indexes` | composite indexes for `(is_active, vendor_id, created_at)`, `(shop_category_id, is_active, price)`, review aggregates; optional MariaDB FULLTEXT index |

Rules: every migration guarded with `Schema::hasTable/hasColumn` where the repo already follows that pattern; backfills idempotent; no drops/renames of live columns; test on SQLite and local MariaDB separately.

---

## 8. Security and reliability posture

**Already good**
- Sanctum auth + banned-user middleware on the API.
- Manual ownership checks for orders/carts/payment methods/vendor products.
- Row locking (`lockForUpdate`) around cart, products, coupons during checkout.
- Integer money; wallet double-entry ledger.
- Idempotency middleware available; rate limiters on checkout/payments/reviews/media.
- Signed/hashed digital access and private NRC storage.
- Audit logging on order/vendor actions; admin `dedupe` middleware.

**Required work**
- Enforce review eligibility and moderation (P0/P2).
- Add idempotency key to the web client (P0).
- Add stock reservations/expiry so unpaid orders cannot hold stock forever (P0).
- Introduce Shop authorization policies and role-based admin permissions (P2, backend-enforced).
- Add payment callback signature verification + idempotent callback processing before any real provider (P0 for Phase 5).
- Add notification dedupe keys for retries/status repeats (P2).
- Add delivery/return state guards and audit metadata (P1).
- Add rate-limit/abuse tests (P3).

---

## 9. Performance notes

- Catalog already caches categories 300 s and eager-loads category/vendor + review aggregates.
- Order list hard-caps at 50; introduce cursor pagination for `orders` and `vendor/orders`.
- Use cursor pagination where already used (`before_id`) consistently; admin lists can stay offset.
- Add price/rating/brand filters with proper composite indexes; avoid `%term%` leading wildcard or add MariaDB FULLTEXT.
- Overview/admin stats should be cached or pre-aggregated; today they are recomputed per request.
- Do not add heavy frontend dependencies; keep the vanilla `app.js` approach.

---

## 10. Open product decisions (must be agreed before implementation)

1. **Payment providers:** which of KBZPay / AYA Pay / WavePay / MMQR / COD are actually available with credentials? Current code has only `wallet` + `mock`. Without credentials, implement an adapter contract + sandbox/COD only; do not fake live payments.
2. **Merchant scope:** keep single-shop-per-user (current) or enable multi-merchant/marketplace-style vendors? The prompt says only if supported; current schema supports one vendor per user and many vendors per order.
3. **Admin RBAC:** platform-wide roles or a Shop-specific role column? A platform-wide permission system is a larger architectural change.
4. **Address/location data:** use free-text city/township, or import Myanmar township data? No location service exists today.
5. **Review policy:** verified-purchase-only vs open reviews with a badge; moderation before publish vs after report.
6. **Shipping model:** per-vendor flat fee (current) vs zones/methods/rates; who pays for multi-vendor orders.
7. **Returns:** full RMA workflow vs simple refund-on-cancel.
8. **Backward compatibility:** existing Flutter client consumes `/api/v1`; all new fields must be additive and existing response shapes preserved.

---

## 11. Readiness assessment

| Dimension | Rating | Note |
|---|---|---|
| Core catalog | Good | Needs merchandising/filters/variants |
| Cart | Fair | Backend solid; UI thin |
| Checkout | Fair | Backend strong; UI missing coupons/points/methods/addresses |
| Payments | Weak | Wallet + mock only; no provider/callback layer |
| Orders | Fair | Basic lifecycle; no tracking UI/returns |
| Inventory | Weak | Single column, no reservations/ledger/alerts |
| Reviews | Weak | No eligibility/moderation/media |
| Admin | Fair | CRUD works; no roles/returns/inventory/reports |
| Security | Good baseline | Policies/roles/review eligibility/callbacks needed |
| Tests | Fair | 50 green domain tests; major feature gaps untested |
| Docs | Fair | README/OpenAPI drift; no Shop-specific package |

**Conclusion:** enhance additively. Fix the five P0 issues first, then complete Phase 3 (discovery/product/variants/wishlist/reviews) before cart/checkout UI, then payments/returns/inventory/admin. See `SHOP_IMPLEMENTATION_PLAN.md`.
