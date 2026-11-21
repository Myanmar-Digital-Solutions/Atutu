# SHOP_ARCHITECTURE.md — Shop module structure

The Shop module is a self-contained slice of the modular monolith under
`app/Modules/Shop`. It owns the catalog, cart, checkout, orders, fulfillment,
returns, reviews, vendors and seller operations, and reuses the platform's shared
services for auth, wallet, payments, notifications, audit and media. There is no
separate Shop wallet and no second notification pipeline.

## Request flow

```
Flutter app / public/web SPA
        │  Authorization: Bearer <Sanctum token>
        ▼
routes/api.php (prefix /api and /api/v1)
        │  throttle:orders | throttle:reviews | idempotent
        ▼
Shop Controllers (thin; validation + authorization + resource mapping)
        ▼
Shop Services (transactions, money, stock, state machines)
        ▼
Eloquent models ──► MariaDB
        │
        ├─► WalletService (wallet payments, refunds, commission)
        ├─► PaymentService (gateway charge/refund; verification via callbacks)
        ├─► NotificationService (buyer/vendor/admin notifications)
        ├─► AuditLogger (admin and vendor mutations)
        └─► IntegrationEventBridge (outbound events/webhooks)
```

Controllers never trust client prices, totals, stock or payment status. Every
amount is recomputed from the product/variant rows at checkout and snapshotted
onto `order_items`; refunds recompute from those snapshots.

## Layer inventory

| Layer | Files |
| --- | --- |
| Console | `Console/Commands/ReleaseAbandonedOrders.php` (`shop:release-abandoned-orders`) |
| Controllers | `CatalogController`, `ShopHomeController`, `CartController`, `WishlistController`, `OrderController`, `OrderTrackingController`, `ReturnController`, `ReviewController`, `MyReviewController`, `ReviewInteractionController`, `ShopFollowController`, `VendorController`, `VendorProductController`, `VendorOrderController`, `VendorInventoryController`, `VendorAnalyticsController`, `VendorReturnController`, `AdminReturnController`, `ShopPromotionController`, `BusinessShopController` |
| Services | `ShopCatalogService` (visibility, sorting, rating aggregates), `CartService` (variant-aware lines), `PricingService` (effective price, coupons, shipping), `CheckoutService` (place/pay/cancel/expire/stock release), `FulfillmentService` (per-vendor shipments), `InventoryService` (ledger), `ShopReturnService` (RMA lifecycle, refunds), `VendorEarningsService` (commission/payout), `ProductAccessService` (digital entitlements + signed URLs) |
| Models | `Product`, `ProductVariant`, `ProductImage`, `ProductView`, `ShopCategory`, `CartItem`, `WishlistItem`, `Order`, `OrderItem`, `OrderEvent`, `VendorOrder`, `VendorShipment`, `Vendor`, `ProductReview`, `ProductReviewVote`, `ProductReviewReport`, `ShopFollow`, `Coupon`, `CouponRedemption`, `Discount`, `InventoryTransaction`, `ShopReturnRequest`, `ShopReturnItem`, `ShopReturnEvent` |
| Resources | `ProductResource`, `ProductReviewResource`, `CategoryResource`, `OrderResource`, `OrderItemResource`, `VendorResource`, `CouponResource`, `DiscountResource`, `ShopReturnResource` |
| Storage | `Support/DigitalProductStorage` (private disk, signed URLs), `Support/SellerDocumentStorage` (private NRC documents) |

## Visibility rules

The single source of truth for "can a buyer see/order this product" is
`ShopCatalogService::visibleProducts()`:

- `products.is_active = true`;
- `vendor_id = null` (platform product) **or** the vendor is active — suspended,
  pending and rejected vendors disappear from catalog, wishlist, home rails,
  suggestions and product detail (404, not 403, to avoid existence leaks).

`CatalogController::categories` applies the same vendor predicate to product
counts, and `Product::scopeActive` covers the product flag. (Category visibility
is enforced through the admin UI, not the buyer scope.) The category cache key
includes the product type so `type=music|ebook` counts never mix.

## Money and stock invariants

- All money is integer ATT. Percentages (commission, discounts) are applied with
  integer math and rounded once at the boundary.
- A product's sell price is `Product::effectivePrice()`: active variant price →
  product sale price inside `sale_ends_at` → base price. Variants fall back to
  the product price when their own price is null. Client `effective_price` and
  `on_sale` come from this method, never from the browser.
- Checkout locks product/variant rows (`lockForUpdate`), reserves stock,
  snapshots unit price and payable amount into `order_items`, creates one
  `vendor_orders` row per vendor plus per-vendor shipments, and starts the
  payment window (`orders.payment_due_at`, `stock_reserved_at`).
- Unpaid orders past the window are cancelled by `shop:release-abandoned-orders`
  (every five minutes, `withoutOverlapping`), which releases stock once and
  records `stock_released_at`. Payment re-checks the window, so a late callback
  cannot pay an expired order.
- Cancellation and expiry write `inventory_transactions` rows; return refunds
  restock physical items and reverse vendor/platform earnings.

## Client surfaces

| Surface | Location | Notes |
| --- | --- | --- |
| Member SPA | `public/web/app.js`, `public/web/styles.css` | Vanilla JS; views `shop`, `shop-home`, `product`, `cart`, `orders`, `wishlist`. Server data is rendered as-is (escaped through `h()/textContent`); the client never computes prices that are submitted back. |
| Seller console | `/merchant/shop/*` (vendor product CRUD, variants, gallery, inventory, analytics, returns) | Blade + session auth using the shared admin CSS. |
| Admin console | `/admin/shop/*`, `/admin/shop/returns`, settings at `/admin/modules/settings?module=shop` | Blade; every mutation is audit-logged. |

The member SPA keeps no price cache: cart/checkout totals always come from the
API. A stale cart display can be wrong, but the order is priced server-side.

## Deliberate non-goals

- No separate Shop wallet or ledger account; wallet balance and transactions are
  the platform's.
- No fabricated tracking: `orders/{order}/tracking` only returns real
  `vendor_shipments` and `order_events` rows.
- No client-asserted payment success: wallet payments debit through
  `WalletService`, gateway payments are confirmed by `PaymentService` callbacks
  or admin verification, never by a "success" flag from the frontend.
