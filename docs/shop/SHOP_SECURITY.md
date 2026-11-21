# SHOP_SECURITY.md — Shop threat model and controls

The Shop module treats the mobile app and web SPA as untrusted input. The
controls below are enforced server-side and covered by feature tests.

## Authentication and authorization

- Every Shop endpoint is behind `auth:sanctum` (plus banned-user rejection, last-seen
  touch and `throttle:user-api`). There is no anonymous catalog endpoint; visibility
  rules below still prevent buyers from discovering hidden products.
- Ownership is enforced with 404, not 403, when a resource belongs to another
  user or shop: orders, returns, wishlist lines, cart lines, vendor products,
  vendor orders and vendor returns. This avoids leaking resource existence.
- Admin routes require `users.is_admin`; non-admins get 403 `admin_only`. Admin
  mutations are audit-logged with the acting user and a compact payload.
- Vendor routes resolve the caller's own `Vendor`; a vendor can never touch
  another shop's product, variant, gallery image, inventory or return. Product
  and variant ids are checked against the parent product to prevent cross-shop
  id juggling.

## Price, discount and payment integrity

- The client never submits prices, totals, discounts, shipping or payment
  status. `CheckoutService::place` recomputes every line from the locked
  product/variant row, applies coupons and shipping server-side, and stores the
  snapshot on `order_items` and `order.meta`.
- Wallet payment debits through `WalletService::debit` inside the same
  transaction that marks the order paid. A wallet failure rolls the order back.
- Gateway payment is only confirmed by `PaymentService` (callback/verification)
  or admin action. `CheckoutService::pay` refuses:
  - orders that are already paid or cancelled;
  - orders past `payment_due_at` (the stock reservation window);
  - a second successful payment for the same order.
- Hosted WavePay callbacks are authenticated by an HMAC-SHA256 signature over
  the status, merchant, order, amount, callback URL, reference, payer MSISDN,
  transaction ids and request time, using `hash_equals`. The callback also
  checks the configured merchant id and the exact payment amount before
  settling; only `PAYMENT_CONFIRMED` is success. Settlement is transactionally
  idempotent, and Wave requires a public HTTPS callback on port 443 with a
  CA-issued certificate, so the local self-signed host cannot receive it.
- Refunds use the original channel: wallet credit for wallet orders,
  `PaymentService::refund` for gateway orders. Platform returns with no recorded
  payment refund to the wallet. `refund_status` makes refunds idempotent and the
  amount is capped by the server-computed `refund_amount`.

## Stock integrity

- Cart lines and product/variant rows are read with `lockForUpdate` inside the
  checkout transaction. A line is rejected when the requested quantity exceeds
  the live stock, so concurrent checkouts cannot oversell.
- Stock is decremented once at reservation, released once on cancel/expiry
  (`stock_released_at` guard), and restocked only when a physical return is
  refunded. Inventory movements are written to `inventory_transactions`.
- `shop:release-abandoned-orders` runs every five minutes with
  `withoutOverlapping`; it re-locks each order before releasing stock.

## Reviews and abuse

- Reviews require a paid order containing the product (verified purchase);
  the server ignores any client `verified_purchase` flag.
- One review per user per product (unique key); helpful votes and reports are
  one per user per review.
- `atutu.shop.review_moderation` (default off) puts new reviews in `pending`
  until admin approval; only approved reviews affect ratings and the catalog
  `rating_min` filter.
- `throttle:reviews` limits review writes; report reasons are a fixed enum.

## Input validation and uploads

- All payloads use Laravel validation with explicit bounds (quantity, rating,
  price, evidence array size, image count). Money is integer and range-checked.
- Product cover/gallery uploads: JPEG/PNG/WebP only, max 5 MB, stored on the
  public disk; the previous cover file is deleted when replaced.
- Seller NRC documents and paid digital files live on the private disk. Digital
  files are served through short-lived signed URLs after an entitlement check;
  NRC files only to the owner and admins.
- The SPA builds DOM with `h()`/`textContent` for server strings (no `innerHTML`
  for product names/comments), so buyer-supplied text cannot inject script.

## Idempotency and replay

`HandleIdempotencyKey` (alias `idempotent`) protects order creation,
order payment, return creation, trade writes and other money-affecting POSTs:

- Requires an `Idempotency-Key` header of 8–128 characters
  (`A-Za-z0-9._:-`); an invalid key returns a 422 validation error.
- Scope is the request path plus the authenticated user; the request body hash
  is stored. A completed key replays the stored response (status code + body)
  with `Idempotency-Replayed: true` instead of creating a duplicate.
- A concurrent duplicate key is rejected with 409 while the first request is in
  flight; a key reused with a different body is rejected with 422.

## Rate limiting

| Limiter | Default | Applies to |
| --- | --- | --- |
| `orders` | 10/min | `POST orders`, return creation, checkout quote |
| `payments` | 10/min | payment endpoints, quote acceptance |
| `reviews` | 15/min | review create, report |
| `media` | config | product image/gallery/digital uploads |
| `trade-writes` | config | trade organization/RFQ/quote writes |

## Privacy

- Wishlists, recently viewed products, reviews, returns and orders are scoped to
  the authenticated user; another user's id cannot be supplied to read them.
- Suspended, pending and rejected vendors and their products are invisible in
  every buyer surface (404 on direct product access).
- Notifications are private per recipient; a notification can only be opened or
  deleted by its owner.

## Known gaps (documented, not hidden)

- Local development uses the mock payment driver; real gateway verification must
  be configured before production (`SHOP_DEPLOYMENT.md`).
- No product with variants exists in the local database, so variant pricing/stock
  is proven by feature tests and API probes, not by a live buyer click-through.
- The member SPA has no automated end-to-end suite; Shop screens are verified
  manually in the in-app browser (`SHOP_TESTING.md`).
- `product_views` accepts anonymous rows at schema level (nullable user), but the
  controller only records authenticated views today.
