# SHOP_IMPLEMENTATION.md — What changed in this pass

Scope chosen by the owner: **Phase 0 (P0 correctness) + Phase 3 (customer
experience)**, on top of the existing Shop module. This is an enhancement, not a
rebuild: no route names, response envelopes or database rows were renamed, and
existing Flutter clients keep their `/api/v1` contract. New fields are additive.

## Phase 0 — correctness

| Requirement | Implementation | Where |
| --- | --- | --- |
| Sale-price display must match what the server charges | `Product::effectivePrice()` / `isOnSale()`; `ProductResource` exposes `effective_price`, `display_price`, `on_sale`; the SPA renders those fields and a strikethrough list price. | `Models/Product.php`, `Http/Resources/ProductResource.php`, `public/web/app.js` |
| Variants must work end to end | `ProductVariant` price/sale/stock; cart identity `variant_key`; `CartService`, `PricingService`, `CheckoutService` variant-aware; order snapshots `variant_name`; seller endpoints to create/update/delete variants. | `database/migrations/2026_12_08_000001…`, `Services/*`, `Http/Controllers/VendorProductController.php` |
| Unpaid orders must not hold stock forever | `orders.payment_due_at`, `stock_reserved_at`, `stock_released_at`; `shop:release-abandoned-orders` every 5 min with `withoutOverlapping`; pay refuses expired orders; release is idempotent. | `Services/CheckoutService.php`, `Console/Commands/ReleaseAbandonedOrders.php`, `routes/console.php` |
| Duplicate submissions must not duplicate orders/payments | `HandleIdempotencyKey` on `POST orders`, `POST orders/{order}/pay`; 8–128 char key, body hash, replay with `Idempotency-Replayed`, 409 while in flight, 422 on body mismatch. The SPA sends a key on every auth write. | `app/Modules/Shared/Http/Middleware/HandleIdempotencyKey.php`, `routes/api.php`, `public/web/app.js` |
| Reviews must be real and moderated | Verified-purchase check (paid order containing the product), `status`/`verified_purchase`/`moderated_at`/`moderated_by`, approved-only ratings and `rating_min`, optional moderation, helpful votes and reports, images. | `Http/Controllers/ReviewController.php`, `MyReviewController`, `ReviewInteractionController`, `Models/ProductReview.php` |
| Suspended vendors must 404, not leak | `ShopCatalogService::visibleProducts()` requires active products and an active vendor (or a platform product); catalog, home, wishlist, suggestions, related and product detail all use it, and category counts apply the same vendor predicate. | `Services/ShopCatalogService.php`, `Http/Controllers/CatalogController.php` |

## Phase 3 — customer experience

| Feature | API | Client |
| --- | --- | --- |
| Shop home | `GET shop/home` (categories, featured, new arrivals, best sellers, on sale, top vendors, recently viewed) | `shop-home` view with category tiles, search, rails, vendor tiles |
| Wishlist | `GET/POST/DELETE shop/wishlist`, `DELETE shop/wishlist/{product}`, `POST shop/wishlist/{product}/move-to-cart` | Heart overlay on cards and product page; wishlist grid with clear-all and move-to-cart |
| Filters and search | `GET shop/products` with `q`, `category`, `vendor`, `type`, `price_min/max`, `brand`, `rating_min`, `condition`, `featured`, `on_sale`, `in_stock`, sorts; `GET shop/products/suggestions`; `GET shop/brands` | Toolbar chips (In stock / On sale / Featured / Filters), advanced panel, debounced suggestions, recent searches in `localStorage` |
| Product detail | `GET shop/products/{product}` (variants, images, rating, viewer tracking), `GET …/reviews`, `GET …/related` | Gallery + thumbnails, variant chips with per-variant price/stock, sale row, specs, merchant card, review section and form |
| Reviews UI | `GET/POST/DELETE shop/products/{product}/reviews`, `GET shop/my-reviews` | Star picker, verified badge, pending-moderation note, eligibility message |
| Recently viewed | `GET shop/recently-viewed`, `product_views` upsert on detail view | Rail on Shop home |
| Pay now | `POST orders/{order}/pay` (idempotent) | Pay-from-wallet button on unpaid orders plus deadline notice |

## Files touched (high level)

- Migration: `2026_12_08_000001_enhance_shop_experience.php` (+ the later
  `…000003`, `…000004`, `…000005` return/review migrations already in place).
- Models: `Product`, `ProductVariant`, `ProductImage`, `ProductView`,
  `WishlistItem`, `CartItem`, `Order`, `OrderItem`, `ProductReview`.
- Services: `ShopCatalogService`, `CartService`, `PricingService`,
  `CheckoutService`, `ProductAccessService`, `ShopReturnService` (notification
  payloads).
- Controllers: `CatalogController`, `ShopHomeController`, `WishlistController`,
  `ReviewController`, `MyReviewController`, `ReviewInteractionController`,
  `OrderController`, `VendorProductController`.
- Resources: `ProductResource`, `ProductReviewResource`, `OrderResource`,
  `OrderItemResource`.
- Routes: `routes/api.php` (shop home, suggestions, wishlist, reviews, vendor
  variants/gallery), `routes/console.php` (release command).
- Config: `config/atutu.php` (`payment_window_minutes`, `review_moderation`,
  `return_window_days`, `low_stock_threshold`, disks/TTLs), `.env.example`.
- Notifications: `NotificationTarget` maps `return.*` and `shop.return.*` to the
  `order` screen with `order_id` + `return_id`.
- Client: `public/web/app.js`, `public/web/styles.css`, `index.html` asset
  version, `sw.js` shell cache.
- Docs: this folder, `docs/openapi.yaml` (Shop fields/filters, vendor
  variants/gallery, trade-v2 runtime routes), `README.md`, `STATE.md`.

## Data notes

- Local database backup before migration:
  `storage/backups/atutu-before-shop-phase0-20261106.sql`.
- Seven pending migrations were applied on 2026-11-06, including the Shop batch
  and `2026_11_21_000001_create_trade_v2_tables`.
- No product in the local database has variants. Variant pricing, cart identity,
  checkout stock and gallery rendering are proven by `ShopExperienceTest`
  (6 tests) and the API contract; a live demo needs a seller to add variants
  first.
- Browser verification created one wishlist row and one cart line; both were
  removed afterwards.

## Hosted payments — WavePay (added after Phase 0 + 3)

| Piece | Where |
| --- | --- |
| Contract + driver | `HostedPaymentGateway`, `Drivers/WavePaymentGateway` (HMAC-SHA256 request/callback signing, no invented success), `HostedPaymentGatewayManager` |
| Orchestration | `Services/HostedPaymentService` — creates a `pending` `payments` row, starts the provider payment, verifies callbacks, credits the wallet once, settles orders through `CheckoutService::markPaidFromGateway` |
| Wallet API | `POST /wallet/topups/wave` → `202` with `payment` + `redirect_url` |
| Shop API | `POST /orders/{order}/pay` with `provider=wave` → `202` with `payment` + `redirect_url` |
| Callback | `POST /payments/wave/callback` (public, signature-verified, rate-limited); only `PAYMENT_CONFIRMED` settles |
| Config | `config/atutu.php` → `payments.hosted.wave`; `.env.example` carries the staging keys |
| Tests | `WavePaymentTest` 5/38 (HTTP faked, independent signatures) |

The order success side effects were extracted into
`CheckoutService::markPaidFromGateway()` so the existing saved-method path and
the hosted callback share one idempotent implementation. KBZPay direct, CB Pay,
AYA Pay and UAB Pay remain unintegrated; adding one means implementing the
`HostedPaymentGateway` contract and its callback signature rules.

## Not done (later phases)

Phase 4 (cart/checkout UI beyond what existed), Phase 5 (real payment provider
onboarding), Phase 6 (returns UI polish — backend exists), Phase 7 (merchant
workflow polish — inventory/analytics API exists), Phase 8 (admin RBAC beyond
`is_admin`), Phase 9 (caching/CDN/media optimization), Phase 10 (production
hardening and load tests). Track them in `docs/shop/SHOP_IMPLEMENTATION_PLAN.md`.
