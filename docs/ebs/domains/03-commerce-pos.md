# Domain 3 — Commerce & POS

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Storefront catalog, cart, checkout, orders and returns; point-of-sale counters are the
design gap.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `products` + `product_variants` | Seller catalog; `item_id` → `market_price_items` (item master) |
| `orders` / `order_items` | Consumer marketplace orders |
| `cart_items` / `wishlist_items` | Session carts and wishlists |
| `shop_returns` | Return requests |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `pos_registers` | POS terminals per workspace/branch | `workspace_id`, `branch_id`, `name`, `status`, `opening_float` |
| `pos_shifts` | Cashier shifts with cash counts | `register_id`, `member_id`, `opened_at`, `closed_at`, `counted_cash` |
| `pos_sales` | Counter sales (fast path, no consumer account) | `workspace_id`, `shift_id`, `member_id`, `total`, `tender_type`, `document_id` (Books receipt) |
| `pos_sale_items` | Lines | `pos_sale_id`, `item_id`, `qty`, `unit_price`, `discount` |
| `pos_cash_movements` | Pay-ins/outs during a shift | `shift_id`, `kind`, `amount`, `reason` |

## 4. Rules

- Money settles through the Wallet ledger; every `pos_sales` row references a Books
  document — POS writes are transactional (sale + stock movement + ledger post).
- Prices resolve via `price_lists` with fallback to `market_price_items`.
- Promotions/coupons/discounts (Marketing domain) apply at checkout only through the
  commerce pricing service, idempotent per order via `idempotency_keys`.
- Stock impact posts `inventory_transactions` (ERP domain) — never direct stock edits.
