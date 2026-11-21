# SHOP_IMPLEMENTATION_PLAN.md — Shop Mini App Enhancement Plan

- **Baseline:** `docs/shop/SHOP_AUDIT.md` (2026-11-06)
- **Constraint:** additive enhancement only; preserve existing routes, tables, response shapes, Sanctum auth, wallet/notification/payment modules, design language, and the Flutter client contract on `/api/v1`.
- **Guiding rule:** fix correctness before adding surface area. Every phase ends with green tests, OpenAPI/README updates, and a live or documented verification.

---

## 0. Decisions required before coding

| # | Decision | Recommended default | Blocks |
|---|---|---|---|
| D1 | Real payment providers | Ship an adapter contract + COD; enable wallet now; KBZPay/Wave/MMQR only with credentials | Phase 5 |
| D2 | Merchant model | Keep one vendor per user, many vendors per order | Phase 7 |
| D3 | Admin RBAC | Add `shop_role` on users + Gates/policies for Shop sections; platform-wide RBAC later | Phase 8 |
| D4 | Address/location data | Saved addresses with free-text city/township; optional township dataset later | Phase 4 |
| D5 | Review policy | Verified purchase required; approved-after-moderation (default pending) | Phase 3 |
| D6 | Shipping model | Saved address + per-vendor method/fee; zones later | Phase 4 |
| D7 | Returns | Full RMA (request → approve → ship back → receive → refund) | Phase 6 |
| D8 | Variant scope | Physical products only; variants inherit product images | Phase 3 |

If a decision is not made, implement the recommended default and keep it configurable.

---

## 1. Phase ordering and exit criteria

| Phase | Name | Exit criteria |
|---|---|---|
| 0 | Correctness hardening | P0 bugs fixed; 50 existing tests still green; new regression tests |
| 3 | Discovery, product, variants, wishlist, reviews | Home + filters + variants + wishlist + review eligibility live; tests green |
| 4 | Cart and checkout | Coupon/points/address/method/pay-later UI + quote parity; tests green |
| 5 | Payments | Wallet + COD + provider adapter contract; callback verification only where provider exists; tests green |
| 6 | Orders, delivery, returns | Lifecycle state machine + tracking UI + return workflow (buyer/vendor/admin); tests green |
| 7 | Merchant and inventory | Variant-aware stock, reservations, inventory ledger, low-stock alerts, vendor tools |
| 8 | Admin and analytics | Roles enforced, admin sections for variants/inventory/returns/reviews/reports |
| 9 | Integration and optimization | Notifications dedupe, indexes, pagination, caching, mobile polish |
| 10 | Testing and production readiness | Full suite green; migration validation on MariaDB; docs complete |

Phases 3–8 are independently shippable. Do not start Phase 4 before Phase 0 and variant work in Phase 3 are complete.

---

## 2. Phase 0 — Correctness hardening (P0)

**Goal:** make the existing catalog/cart/checkout truthful and safe before adding features.

### 0.1 Sale-price UI
- `public/web/app.js`
  - `productCard` (`~5315`): render `product.effective_price ?? product.price`; show struck-through `price` when `on_sale`; add discount % if both prices exist.
  - `buildProduct` (`~5508`): use `effective_price` for total, quantity math, and share text; show old price/discount label.
  - `cartLine` / cart totals: prefer server line totals and totals (already returned); do not recompute from `product.price`.
  - `buildOrders` / `order-success`: trust server totals.
- Tests: add PHP-side assertion that `effective_price`/`on_sale` are present (already in `ProductResource`), and a JS-free regression is not possible in PHPUnit; verify in browser and document.

### 0.2 Variant-correct stock and price (minimum viable fix)
- `ProductResource`: expose `variants[]` (id, name, options, sku, price, sale_price, effective_price, on_sale, stock_quantity, in_stock, image_url, is_active) and `requires_variant`, `default_variant_id`.
- `CartController::store`: accept `product_variant_id`; validate it belongs to the product and is active; use variant stock/price; reject variantless add when `requiresVariant()`.
- `CartController::update`: keep variant fixed; validate against variant stock.
- `CartService`: variant-aware line totals, availability, payload (`variant` object).
- `CheckoutService::place`: resolve variant, validate stock, decrement **variant** stock (and parent stock only if the product uses parent stock), snapshot `product_variant_id`, `variant_name`, variant sku/price.
- `Product::inStock()`/`displayPrice()` already variant-aware; make listing use them consistently.
- Migration: unique cart line `(user_id, product_id, product_variant_id)`; keep existing rows working.
- Tests: add `ShopVariantsTest` (variant pricing, stock, missing selection 422, cross-product variant 422, checkout decrements variant only, cancel restores variant).

### 0.3 Unpaid-order stock reservation expiry
- Migration: `orders.payment_due_at`, `stock_reserved_at`, `stock_released_at`.
- `CheckoutService::place`: set `payment_due_at = now + config('atutu.shop.payment_timeout_minutes', 30)` when unpaid.
- New Artisan command `shop:release-abandoned-orders` (scheduled every 5 min):
  - unpaid + pending, `payment_due_at < now` → cancel, restore stock/variant stock, release coupon/points, mark `stock_released_at`, event + notification.
  - Keep wallet/mock-paid flow unaffected.
- `Order::canBeCancelled()`/UI: show "Payment due" countdown; allow cancel.
- Tests: unpaid order expires, stock restored, coupon redemption released, paid orders untouched.

### 0.4 Client idempotency
- `public/web/app.js` `api()` helper: generate and send `Idempotency-Key` for `POST` to `/orders`, `/orders/{id}/pay`, vendor mutations; reuse the key for retries of the same logical action; do not reuse across different payloads.
- Test: HTTP-level `IdempotencyTest` for `/orders` (duplicate key returns same order, one row).

### 0.5 Review eligibility (minimum)
- `ReviewController::store`: require a paid, non-cancelled/refunded order containing the product; reject otherwise 422; set `verified_purchase = true` once the column exists (Phase 3 migration lands first).
- Tests: buyer can review; non-buyer 422; duplicate upsert; cancellation removes eligibility for future reviews (existing reviews remain unless policy says otherwise).

### 0.6 Suspended-vendor consistency
- `CatalogController::show`, `ReviewController::assertVisible`, `ProductAccessService` usage: 404 when vendor is not active, matching catalog/cart behavior.

**Exit:** all P0 fixed; existing 50 tests + new tests green; no schema drops.

---

## 3. Phase 3 — Discovery, product, variants, wishlist, reviews

### 3.1 Shop home
- New `GET /shop/home` (public, authenticated optional):
  - `banners` (from existing promotions or settings; no new admin yet)
  - `categories` (featured subset)
  - `featured_products`, `new_arrivals`, `best_sellers` (order_items aggregate), `recommended` (category affinity fallback), `on_sale`
  - `recently_viewed` (from new `product_views`)
  - `popular_brands`, `top_vendors`
- New `product_views` table (user/anon session key, product, viewed_at) with unique/upsert; record on `GET /shop/products/{product}` when authenticated or `X-Device-Id` present.
- `buildShop` becomes the home; catalog moves to `shop-catalog`.
  - Keep existing `shop` stage name working for deep links/backward compatibility.
- Empty/loading/error states; no fabricated data.

### 3.2 Catalog filters and search
- Extend `GET /shop/products`: `min_price`, `max_price`, `brand`, `min_rating`, `condition`, `tag`, `sort=best_selling|rating|newest|price_asc|price_desc|recommended`.
- Add filter metadata endpoint `GET /shop/filters?category=` (price bounds, brands, conditions, availability).
- `brand` uses existing `products.brand` string first; promote to `shop_brands` only if needed.
- Client: filter sheet (price, brand, rating, availability), active filter chips, clear-all, saved sort.
- Search: debounce (exists), search history in `localStorage`, suggestions from `q` prefix (`GET /shop/search/suggestions?q=`), recent searches.
- Pagination: keep cursor `before_id` + offset hybrid; ensure stable ordering.

### 3.3 Product detail
- Add gallery: `product_images` table + vendor upload endpoints; `ProductResource.images[]`; fallback `image_url`.
- Render SKU, brand, condition, specs, merchant card (name/logo/link/follow), delivery info, rating summary/distribution, reviews list, related products, wishlist toggle, Buy Now.
- Variant selector UI (options, active variant, price, stock, image); disable add when variant out of stock; "Buy now" adds selected variant then goes to cart/checkout.
- `Post /shop/products/{id}/reviews` UI with rating stars, comment, images (if enabled), verified badge, helpful votes/report (Phase 8 moderation).

### 3.4 Wishlist
- Migration `wishlists` + `wishlist_items` (unique user/product/variant).
- API: `GET /wishlist`, `POST /wishlist` (product_id, variant_id?), `DELETE /wishlist/{item}`, `POST /wishlist/{item}/move-to-cart`, `DELETE /wishlist`.
- Enforce duplicates and availability; return product snapshot + current price/stock.
- Client: heart on cards/product, wishlist screen, move-to-cart, empty state, count badge.

### 3.5 Reviews
- Migration: `status` (pending/approved/rejected), `verified_purchase`, `moderated_at/by`, `helpful_count`; `product_review_votes`, `product_review_reports`.
- Public listing shows approved only; own pending review shown to author; aggregate excludes rejected.
- Add moderation endpoints under admin (Phase 8) and vendor-report endpoint.
- Customer "My reviews" screen (Phase 6 account).

### 3.6 Collections and brands (optional within phase)
- `shop_collections` + products; admin CRUD later; home collections if data exists.
- Brand taxonomy only if the product data needs it; otherwise keep the string field and filter on it.

**Exit:** home/filters/product/variants/wishlist/reviews usable in the browser; new tests for variants, wishlist, reviews; existing tests green.

---

## 4. Phase 4 — Cart and checkout

### 4.1 Cart
- Variant lines, item selection (`selected` boolean on `cart_items` or client-side), select all, remove selected, price recalculation from server.
- Show per-shop shipping breakdown, free-shipping threshold progress, subtotal/discount/coupon/points/total.
- Coupon input + apply/remove using `/shop/checkout/quote`; show discount breakdown.
- Points slider/input using quote (`points_max_redeemable`), redemption preview.
- Stock warnings and "remove unavailable" action.
- Persist cart server-side as today; guest cart remains unsupported (requires auth) unless a guest-session design is approved.

### 4.2 Checkout
- Saved addresses: `addresses` table, CRUD endpoints, default address; checkout address picker + inline new address.
- Contact fields name/phone/email; delivery instructions; city/township; note.
- Delivery method selection (per vendor): `shipping_methods` (`pickup`, `standard`, `express`) + rates; estimated delivery time; free-shipping conditions.
- Payment method selection: wallet, saved method, COD (if enabled), provider redirect (Phase 5).
- Final summary with all discounts, shipping, total; explicit place-order.
- Quote parity: the UI must call `POST /shop/checkout/quote` with the same payload the order will use; server recalculates independently.
- Duplicate checkout: `Idempotency-Key` + server-side cart hash guard; second submit returns the existing order.
- Order confirmation screen with tracking placeholder until Phase 6.

### 4.3 Address/delivery data
- Migration `addresses` (user, label, recipient, phone, line1/line2, city, township, postal_code, is_default, lat/lng nullable).
- Migration `shipping_methods`, `shipping_zones`, `shipping_rates` (vendor nullable = platform).
- `PricingService::shippingForLines` becomes method-aware; keep current per-vendor flat fee as `standard` default for backward compatibility.
- Admin CRUD for methods/zones in Phase 8; settings fallback now.

**Exit:** checkout can apply coupon/points, choose address/method/payment, pay now or later; totals match quote; tests for quote parity, coupon failures, address ownership, shipping method pricing, duplicate checkout.

---

## 5. Phase 5 — Payments

### 5.1 What exists
- Wallet debit + `recordWalletCharge`; saved method via `PaymentService::charge`; mock gateway. No callbacks.

### 5.2 Deliverables
- Payment adapter contract extension: `createIntent`, `confirm`, `refund`, `verifyCallback`; providers as config-driven drivers.
- COD: order placed as `payment_pending` with `payment_due_at`; mark paid on delivery confirmation; no fake success.
- Provider redirect flow for any provider with credentials: create payment transaction, return redirect/QR, verify callback server-side, idempotent transition, reconcile.
- Callback endpoint with signature verification, replay protection, and unique provider reference; never mark paid from frontend.
- `payment_transactions` table (or extend `payments`) with provider reference, status, raw payload hash, idempotency key.
- Refund service linked to a succeeded payment; refund status timeline; partial refunds if policy allows.
- Payment timeout job: expire intents, release stock via Phase 0 job.
- Wallet safeguards: transactional debit (exists), duplicate deduction prevention (idempotency key + payment row), refund via wallet service.
- Admin payment/refund views (Phase 8) and reconciliation report.

**Constraint:** do not claim provider integration until credentials and sandbox verification exist. If none, ship wallet + COD + adapter contract and document the boundary.

**Exit:** wallet/COD paths fully tested; callback verification tested with synthetic signed payloads; no order becomes paid without a trusted server-side confirmation.

---

## 6. Phase 6 — Orders, delivery, returns

### 6.1 Order lifecycle
- Define `Order::TRANSITIONS`:
  `pending → confirmed → processing → packed → shipped → out_for_delivery → delivered`; `completed` after delivery/return window; side states `cancelled`, `payment_failed`, `payment_pending`, `refund_requested`, `refunded`, `returned`.
- Central `OrderStatusService::transition($order, $to, $actor, $meta)` with allowed-map, audit event, timestamps, notification; admin/vendor endpoints use it (no arbitrary jumps).
- Keep legacy statuses readable; map existing rows; do not break Flutter clients (add fields, keep `status` values meaningful).
- `order_status_histories` (or reuse `order_events` with actor/role/source) for audit.

### 6.2 Tracking and account
- Customer order detail screen: items (variant), totals, address, payment, shipment timeline, carrier/tracking, cancel/pay/return actions.
- Order tracking endpoint `GET /orders/{order}/tracking` returning shipment events only (no fabricated carrier data).
- My orders filters (status/date), paging, search by number.
- Saved addresses screen, recently viewed, my reviews, wishlist, preferences.

### 6.3 Returns/RMA
- Wire the dead `shop_return_*` schema:
  - Customer: `POST /orders/{order}/returns` (reason, description, evidence upload, items), list/detail/cancel.
  - Vendor: list/approve/reject/receive endpoints scoped to own items.
  - Admin: queue, override, refund.
- Return state machine: requested → approved/rejected → shipped_back → received → refunded/closed.
- Refund must link to a succeeded payment/COD collection; stock restoration policy per config; no refund without valid payment reference.
- Notifications: return requested/approved/rejected/refunded; audit.
- Admin UI + customer UI.

**Exit:** lifecycle transitions enforced and tested; tracking UI works with real shipment rows; return workflow end-to-end with refund linkage.

---

## 7. Phase 7 — Merchant and inventory

- Variant admin (vendor + admin): CRUD, stock, price, SKU, image, active, position.
- Inventory ledger `inventory_transactions` for every decrement/restore/adjustment, with reason/actor/reference.
- Stock reservations for unpaid orders (Phase 0) formalized; reservation table with expiry; release job.
- Low-stock threshold per product/variant + `shop:low-stock` daily job + notifications to vendor/admin.
- Inventory adjustments endpoint + admin UI; movement report.
- Vendor payouts: release/mark-paid, batch export, settlement report; keep wallet ledger as source of truth.
- Merchant storefront improvements: search/filter/sort, follow (wire `shop_follows`), ratings, business hours if applicable.
- Merchant order processing: accept/confirm, pack, ship, cancel with reason; role checks.

**Exit:** variant stock cannot oversell under concurrency (test with parallel requests where feasible); inventory ledger reconciles to stock; low-stock alerts fire once per threshold.

---

## 8. Phase 8 — Administration and analytics

### 8.1 Authorization
- Introduce Shop roles (recommended: `shop_role` on users or `role_user`):
  `shop_super_admin`, `shop_manager`, `product_manager`, `order_manager`, `inventory_manager`, `customer_support`, `merchant`.
- Gates/policies for each Shop section; middleware on routes; backend enforcement, not UI hiding.
- Migration + seeder defaults: existing `is_admin` users become `shop_super_admin`.
- Audit every privileged action.

### 8.2 Admin sections
- Shop dashboard: sales, orders by status, products/active/low/out, customers, top sellers, recent orders, trends.
- Products: variants, gallery, brands, attributes, inventory, bulk actions, CSV.
- Orders: lifecycle transitions, payment/refund, tracking, returns queue, CSV.
- Payments/refunds: transactions, reconciliation, retry/void.
- Coupons/promotions: existing + first-order/free-shipping/campaigns if scoped.
- Shipping: methods/zones/rates.
- Merchants: verification, commission, payout release, suspension.
- Reviews: moderation queue, reports, helpful votes.
- Reports: daily/weekly/monthly/annual sales, revenue by product/category/vendor, status/payment distribution, AOV, top customers/products, low stock, inventory movement, refunds; gross vs discounts vs shipping vs refunds vs net.
- Settings: shipping, inventory, review policy, payment providers, checkout timeout.
- Audit log: Shop-filtered view.

**Exit:** every admin route has a permission test (allowed/denied); dashboards/reports reconcile to order/payment data; no direct arbitrary status mutation remains.

---

## 9. Phase 9 — Integration, performance, UX

- Notification dedupe key (type + subject + status + provider reference); no duplicate rows on retries.
- Add notification targets for order detail, returns, wishlist back-in-stock.
- Indexes: `orders (user_id, id)`, `(status, created_at)` exist; add `order_items (product_id)`, `(vendor_id, payout_status)`, `products (vendor_id, is_active, created_at)`, `(shop_category_id, is_active, price)`, `product_reviews (product_id, status, id)`; consider FULLTEXT on product name/description.
- Pagination: `orders`, `vendor/orders`, reviews, wishlist; avoid unbounded `->get()`.
- Cache: category tree, home payload, filter metadata; invalidate on admin mutations.
- Image optimization: store multiple sizes or use an image proxy; validate MIME/size (already 5 MB); strip metadata.
- Mobile UI: skeletons, empty/error states, toasts, confirmations, accessible forms, responsive grids, bottom nav where appropriate; keep no heavy dependencies.
- Security hardening: policies, rate limits for returns/reviews/wishlist, upload checks, XSS-safe rendering (text nodes, no `innerHTML` with user data), CSRF not applicable to token API, admin session CSRF already.
- Do not introduce microservices.

**Exit:** p95 catalog/order queries within budget on seeded data; no N+1 in new code; Lighthouse/mobile smoke clean.

---

## 10. Phase 10 — Testing and production readiness

### 10.1 Required tests (new)
- `ShopVariantsTest` — pricing/stock/selection/checkout/cancel.
- `ShopWishlistTest` — add/remove/duplicates/move-to-cart/availability.
- `ShopReviewsTest` — verified purchase, moderation, aggregation, votes/reports.
- `ShopCheckoutTest` — quote parity, coupon failures, points, address ownership, shipping methods, duplicate checkout, payment timeout.
- `ShopPaymentsTest` — COD, wallet, failed provider, duplicate callback, signature, refund linkage.
- `ShopOrdersTest` — every allowed/denied transition, ownership, cancellation/return.
- `ShopReturnsTest` — full RMA, refund linkage, stock policy.
- `ShopInventoryTest` — ledger, reservations, oversell race (best-effort), low-stock job.
- `ShopAdminRolesTest` — each role allowed/denied per route.
- `ShopIntegrationTest` — wallet, notifications, media, openapi.

### 10.2 Verification commands
```bash
php artisan test --filter Shop
php artisan test --filter "ShopVariants|ShopWishlist|ShopReviews"
php artisan test            # full suite
php artisan migrate:status
```
- Run migrations on a **throwaway MariaDB database** first, then local `atutu` after backup (`storage/backups/…`).
- Probe live endpoints with curl (public catalog/home; authenticated cart/checkout with a QA token).
- Browser-verify member UI and admin console; clean up QA data/tokens.
- Do not claim a test passed unless it actually ran.

### 10.3 Documentation
Create/maintain in `docs/shop/`:
- `SHOP_AUDIT.md` (done)
- `SHOP_IMPLEMENTATION_PLAN.md` (this file)
- `SHOP_ARCHITECTURE.md`
- `SHOP_DATABASE.md`
- `SHOP_API.md`
- `SHOP_INTEGRATIONS.md`
- `SHOP_SECURITY.md`
- `SHOP_TESTING.md`
- `SHOP_DEPLOYMENT.md`
- `SHOP_IMPLEMENTATION.md`
Update `README.md`, `STATE.md`, `docs/openapi.yaml`, `.env.example` in the same PR/phase as the code.

---

## 11. Backward-compatibility rules

1. Never remove/rename existing API fields; add new ones.
2. Keep `GET /shop/products`, `/shop/cart`, `/orders`, `/orders/{id}` response shapes; add nested objects (`variants`, `fulfillments`, `reviews`) without breaking keys.
3. Keep `Order.status` values readable by the existing Flutter client; introduce new states only with client fallbacks.
4. Keep wallet and payments as the only money movers; do not create a Shop wallet.
5. Keep `products.image_url` as the cover fallback when galleries are added.
6. Keep per-vendor flat shipping as the default method when methods/zones are introduced.
7. No destructive migrations; backfill and guard.
8. Reuse `shop_follows`, `shop_return_*`, `vendor_orders` only after wiring them; otherwise leave untouched.

---

## 12. Immediate next slice (recommended)

**Phase 0 + Phase 3.1-3.4**, because they fix the trust-breaking display bug and unlock the customer journey:

1. Sale-price display + variant-aware cart/checkout/resource (P0).
2. Wishlist backend + UI.
3. Shop home + filters + search suggestions/history.
4. Product detail gallery/variants/reviews display.
5. Review eligibility + moderation schema.
6. Tests + OpenAPI/README.

Do **not** start Phase 5 provider work until D1 is answered; do **not** start Phase 8 RBAC until D3 is answered.

---

## 13. Implementation status — 2026-11-06

Shipped in this pass (all additive; no destructive migrations):

- **Phase 0 / 3 (shared with the parallel Shop session):** sale-price display, variants
  through cart/checkout/resource, `shop/home`, `shop/products/suggestions`, wishlist,
  catalog filters (`brand`, `condition`, `rating_min`, `featured`, `on_sale`), review
  moderation columns, `products.is_featured`, product gallery images, order stock
  reservations with expiry release.
- **Discovery gaps:** `GET shop/brands`, standalone `GET shop/recently-viewed`,
  `POST shop/wishlist/{product}/move-to-cart`.
- **Phase 4 (post-purchase):** `orders/{order}/tracking`,
  `orders/{order}/returns`, buyer `shop/returns*`, vendor `vendor/returns*`,
  admin `admin/shop/returns*`, per-vendor RMA with line-item partial returns,
  server-computed refunds, restock and earnings reversal.
- **Phase 6 (seller tooling):** inventory ledger (`inventory_transactions` written at
  checkout reservation, cancel/expiry release, return restock and manual adjustment),
  `vendor/inventory*`, `vendor/analytics`.
- **Phase 3.5 (reviews):** helpful votes, abuse reports, my-reviews feed, rating
  distribution, review images.
- **Phase 7 (engagement):** vendor follow/unfollow + following feed.

Migrations added (guarded, SQLite + MariaDB safe):
`2026_12_08_000004_enhance_product_reviews`, `2026_12_08_000005_create_shop_return_items`.

Tests: `tests/Feature/ShopExperienceTest.php` (parallel session) and
`tests/Feature/ShopPostPurchaseTest.php` (6 tests, 96 assertions). Full Shop filter:
`php artisan test --filter='Shop'` → 55 passed / 639 assertions.

Docs: `docs/shop/SHOP_API.md`, `docs/openapi.yaml` (discovery, wishlist move-to-cart,
review votes/reports, returns, tracking, follows, vendor inventory/analytics, admin
returns, `ShopReturnId` parameter), `STATE.md`.

Still open: `/shop/products/{product}` should expose the caller's `my_helpful` on the
detail payload (reviews list already does); payment-provider refund callbacks remain
manual for partially refunded gateways; admin review UI for reported reviews.
