# Domain 7 — ERP (Inventory, Procurement, Warehousing)

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Inventory movement truth, warehouse placement, purchasing and supplier trade flows.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `inventory_transactions` | Stock movement ledger (in/out/transfer/adjust) |
| `warehouse_slots` | Physical bin placement |
| `trade_*` family | Supplier contracts, shipments, trade directory linkage (`trade_organizations` is the public directory, not a tenant) |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `erp_suppliers` | Vendor registry — actually `accounting_parties` kind `vendor`; add procurement attributes | see `erp_supplier_profiles` |
| `erp_supplier_profiles` | Procurement attributes per party | `workspace_id`, `party_id`, `payment_terms_days`, `lead_time_days`, `rating` |
| `erp_purchase_orders` | Buy-side documents | `workspace_id`, `party_id`, `status`, `expected_at`, `document_id` (Books) |
| `erp_purchase_order_items` | Lines | `po_id`, `item_id`, `qty`, `unit_price`, `received_qty` |
| `erp_goods_receipts` | Receiving events | `po_id`, `received_at`, `member_id` |
| `erp_goods_receipt_items` | Received lines → stock | `goods_receipt_id`, `item_id`, `qty`, `slot_id` |
| `erp_stock_counts` | Cycle counting | `workspace_id`, `slot_id`/`scope`, `status` |
| `erp_stock_count_items` | Counted vs book | `stock_count_id`, `item_id`, `booked_qty`, `counted_qty` |

## 4. Rules

- Stock truth is `inventory_transactions` — every receipt/consumption/adjustment posts a
  movement in the same transaction; balances are derived, never stored as the authority.
- PO receipt is transactional: receipt rows + stock movement + (optionally) Books
  purchase document posting.
- Procurement approvals (PO above threshold) use the shared `approvals` chain.
