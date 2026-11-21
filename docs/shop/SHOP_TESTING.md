# SHOP_TESTING.md — Test coverage and verification log

Tests use PHPUnit 11.5 with SQLite `:memory:` and `RefreshDatabase`; every
migration runs on each test, so a pending MariaDB migration can still be green
here (verify the real schema separately, see `SHOP_DEPLOYMENT.md`).

## Commands

```bash
php artisan test --filter=Shop          # everything whose class/test name matches "Shop"
php artisan test --filter=ShopExperienceTest
php artisan test --filter=NotificationTest
php artisan test --filter=ApiDocsTest
php artisan test                        # full suite
```

## Results recorded on 2026-11-06

| Run | Result |
| --- | --- |
| `php artisan test --filter=Shop` | **55 passed / 639 assertions** |
| `php artisan test --filter=NotificationTest` | **6 passed / 61 assertions** |
| `php artisan test --filter=ApiDocsTest` | **4 passed / 19 assertions** |
| `php artisan test --filter=TradeV2Test` (single class) | **7 passed / 121 assertions** |
| Full suite (run 2) | 822 passed / 7,775 assertions, 2 failed |
| Full suite (run 3) | 847 passed / 7,944 assertions, 9 failed |
| Full suite (run 4, clean) | **866 passed / 8,034 assertions, 1 failed** |
| `php artisan test --filter=WavePaymentTest` | **5 passed / 38 assertions** |

The run-2 failures were:

1. `ApiDocsTest > every versioned api route is documented` — a real gap: the
   trade-v2 runtime routes and the four vendor variant/gallery routes were not in
   `docs/openapi.yaml`. Both groups are now documented and the test passes alone.
2. `AdminMingalarparPanelTest > mingalarpar console renders all tabs with filters`
   — passed alone (16/136) and in a later run; a long-suite ordering flake, not a
   Shop regression. The first full run also showed five `TradeV2Test` failures
   that all passed in isolation (7/121).

Run 3's nine `BusRoutesTest` failures (`BusRouteResource::stopDetails()` undefined)
came from `BusRoute` model/resource files being written while the single-process
suite was already running, so PHP kept the class it had loaded earlier; the class
passes 15/15 alone. Run 4 was started with no concurrent edits and reduced the
suite to one failure: `AvatarPrivacyTest > uploads are stored on the private disk`
(`Storage` private-disk assertion). It passes 6/6 alone and is the same unrelated
long-run storage flake seen in earlier passes — not a Shop regression. Treat the
Shop work as green, but repeat a clean full run on CI before release because the
repository is being edited in parallel.

## Shop test files (43 dedicated tests)

| File | Tests | Focus |
| --- | --- | --- |
| `ShopTest.php` | 12 | Catalog/visibility, cart, checkout (wallet + gateway), ownership, coupons, digital access, order cancellation, review basics. Includes a `purchase()` helper that creates a paid order for verified-review tests. |
| `ShopExperienceTest.php` | 6 | **Phase 0 + 3**: variants require an option and survive checkout; `ProductResource` exposes variants/gallery; wishlist add/list/remove; shop home sections; price/brand/condition/rating filters; unpaid orders release reserved stock after the payment window. |
| `ShopFulfillmentTest.php` | 6 | Per-shop shipping, free-shipping threshold, vendor-only shipment progress, unpaid orders cannot be fulfilled, public shop profile, admin status mirroring. |
| `ShopPostPurchaseTest.php` | 6 | Return lifecycle + refund (wallet), return/tracking owner isolation, follow/unfollow, review helpful/report rules, inventory adjustment + ledger, brands/recently-viewed/wishlist move-to-cart. |
| `VendorShopTest.php` | 13 | Seller onboarding, product CRUD, commission splits, suspended shops hidden, paid-order cancellation reverses earnings, admin fee overrides/bulk actions. |

The remaining 12 tests matched by `--filter=Shop` come from
`BusinessVendorLinkTest` (9), `SellerApplicationTest` (2) and `RewardsTest` (1)
because their test names mention shops.

## Hosted payment tests

`WavePaymentTest` (5 tests / 38 assertions) covers the WavePay hosted checkout:

- the signed payment request sent to Wave and the pending `payments` row;
- a verified callback crediting the wallet once, with a replay changing nothing;
- a forged/tampered callback rejected with 401 and no credit;
- a non-`PAYMENT_CONFIRMED` status leaving the payment failed and the wallet
  untouched;
- an order staying unpaid after checkout until the verified callback, then
  becoming `payment_status=paid` with the vendor/fulfilment side effects.

Wave's HTTP endpoint is faked with `Http::fake()` in these tests; the callback
hash is computed independently in the test. This is **not** a live sandbox test:
run the staging check in `SHOP_DEPLOYMENT.md` with real credentials before
announcing the integration.

## What is covered by tests

- Server-side pricing: sale price, variant price, "from" price, coupons,
  shipping, commission split.
- Variant identity through cart/checkout: two variants of one product, variant
  price snapshot, stock decrement on the variant.
- Payment window: unpaid order expires, stock released once, replay cannot pay.
- Ownership: 404 for another buyer's order/return, another shop's product.
- Wishlist privacy and variant lines; move-to-cart stock validation.
- Review verification, moderation, helpful votes/reports, approved-only ratings.
- Return RMA: requested → approved → shipped → received → refunded, wallet
  credit, restock, vendor/platform earning reversal.
- Notification deep link for `shop.return.*` (added this pass).
- OpenAPI route coverage and unique operation ids.

## Manual browser verification (in-app browser, local data)

Verified live at `https://10.133.69.157/Atutu/public/web/` after applying the
migrations:

- Shop home: 6 category tiles, Featured/New arrivals rails, Recently viewed.
- Shop all: 14 product cards; filter panel has price min/max, brand, rating,
  condition; `price_min=20000` returns 9 products.
- Search: typing "Lamp" shows the "Table Lamp · 22,000 ATT" suggestion and the
  filtered result.
- Product detail: sale/regular price, stock, specs, review section with
  eligibility note and empty state, related products.
- Wishlist: heart toggles to "Saved"; wishlist view lists the product.
- Cart: add-to-cart badge, variant-aware line (where applicable), remove → empty.
- Console clean except the known Reverb WebSocket connection failures (Reverb is
  not running in this environment).

Test mutations were cleaned up afterwards: the cart was emptied, the test
wishlist row was deleted (`wishlist_items` back to 0). No orders, payments or
reviews were created by the browser pass.

## Not covered / follow-ups

- No automated E2E test for the SPA; the browser checks above are manual.
- No live product has variants; variant UI is covered by feature tests only.
- Flutter `/api/v1` contract was not re-run against a device in this pass; the
  API envelope and existing fields are unchanged, and new fields are additive.
- Concurrency (parallel checkouts) is enforced by row locks but not load-tested.
