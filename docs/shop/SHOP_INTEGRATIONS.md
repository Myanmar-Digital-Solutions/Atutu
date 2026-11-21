# SHOP_INTEGRATIONS.md — Shared platform services used by Shop

Shop does not implement its own wallet, payment gateway, notification inbox,
audit trail or media storage. It calls the platform services below. Any new Shop
feature must integrate the same way.

## Wallet (`app/Modules/Wallet`)

| Flow | Call | Ledger reason |
| --- | --- | --- |
| Wallet checkout | `WalletService::debit($user, $order->total, WalletTransaction::REASON_PURCHASE, $order, …)` in `CheckoutService::settleWithWallet`, then `PaymentService::recordWalletCharge` | `purchase` |
| Order cancellation refund | `WalletService::credit(... REASON_REFUND ...)` only when the successful payment gateway is `wallet` | `refund` |
| Return refund | `ShopReturnService::refund` credits the wallet when the original payment was wallet (or the order has no gateway payment) | `refund` |
| Vendor earnings | `VendorEarningsService::releaseForOrder` credits each vendor's wallet after delivery/completion, reversing commission and platform fees | `vendor_sale` |
| Platform commission | `WalletService::recordPlatformFee($order)` | platform fee |

There is deliberately **one** wallet and ledger. A wallet debit is the only
thing that marks an order paid; the client cannot mark an order paid.

## Payments (`app/Modules/Payments`)

- `PaymentService::charge(...)` starts a gateway charge; `PaymentService::refund(...)`
  refunds through the original gateway. No provider is simulated as "live" in
  production: local development uses the configured mock driver.
- `HostedPaymentService` handles providers where the buyer leaves the app.
  **WavePay** is implemented: `POST /wallet/topups/wave` and
  `POST /orders/{order}/pay` with `provider=wave` create a `pending` Payment and
  return a hosted `redirect_url`. Only the signed
  `POST /payments/wave/callback` may mark it succeeded; the HMAC-SHA256 hash,
  merchant id and amount are checked before the wallet is credited or
  `CheckoutService::markPaidFromGateway` runs. Wallet credit and order
  settlement are idempotent under a row lock, so a replayed callback cannot
  double-credit. Wave exposes no refund API, so refunds are manual.
- `CheckoutService::pay` refuses payment after `payment_due_at` and refuses a
  second successful payment; payment status only changes from a trusted backend
  result (`PaymentService` or the verified hosted callback) or admin
  verification, never from a client flag.
- Each attempt is recorded as a `payments` row and an `order_events` row
  (`order.payment_attempted`), which the tracking endpoint exposes.

## Notifications (`app/Modules/Notifications`)

| Type | Recipient | Payload |
| --- | --- | --- |
| `order.placed`, `order.created` | buyer / vendor | order id, number, total |
| `order.paid`, `order.payment_attempted` | buyer | order id |
| `order.cancelled`, `order.expired` | buyer | order id, reason |
| `order.fulfillment` | buyer | order id, shipment status/carrier |
| `order.digital_ready` | buyer | order id (deep link `library`) |
| `vendor.sale` | vendor | order id, amount |
| `return.requested` | vendor | return id, order id |
| `shop.return.*` (`requested`, `approved`, `rejected`, `shipped`, `received`, `refunded`, with `_by_admin` variants) | buyer | return id, order id |
| `vendor.application_*` | applicant / admins | vendor id, status |
| `return.*` / `shop.return.*` (deep link) | mapped in `NotificationTarget` to the `order` screen with `order_id`, `return_id` | n/a |

Notifications use the shared `NotificationService::notify/notifyAdmins`; the same
call delivers the inbox row, push and websocket fan-out. New types must be added
to `NotificationTarget::forType`.

## Audit (`app/Modules/Audit`)

`AuditLogger` records admin and sensitive seller mutations, for example:

- `shop.return.requested` (buyer request, event id)
- admin return approve/reject/receive/refund
- vendor product create/update/delete, variant and gallery changes
- vendor inventory adjustments
- admin vendor approval/suspension

Audit rows carry the acting user and a compact payload (order id, refund amount,
status). They are the source of truth for "who changed what" in the admin
console.

## Integration events / webhooks (`app/Modules/Integrations`)

`CheckoutService` emits `order.created` through `IntegrationEventBridge::event`
with order id, number, user id, status, payment status and money totals. The
bridge fan-outs to configured webhooks and the integration event log. Events are
best-effort: a bridge failure must never roll back an order, so emission happens
after the order transaction commits.

## Media and files

- Product covers: public disk (`ATUTU_SHOP_IMAGE_DISK`, default `public`);
  gallery rows in `product_images` use the same storage.
- Paid digital goods (music/ebooks): private disk (`ATUTU_SHOP_DIGITAL_DISK`);
  `ProductAccessService` verifies a paid order and returns short-lived signed
  URLs (`ATUTU_SHOP_DIGITAL_URL_TTL`, default 3600 s).
- Seller NRC documents: private disk (`ATUTU_SELLER_NRC_DISK`), served to the
  owner/admin through signed URLs (`ATUTU_SELLER_NRC_URL_TTL`).

## What Shop must never do

- Add a Shop wallet, Shop refund ledger or second payment verifier.
- Accept a frontend-supplied price, total, discount or stock value.
- Mark an order paid from a client "success" response.
- Invent tracking numbers or carrier movement without a `vendor_shipments` row.
- Send notifications or push messages outside `NotificationService`.
