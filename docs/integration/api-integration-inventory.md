# Frontend ↔ API Integration Inventory

Base URLs: `https://10.133.69.157/Atutu/api/v1` (production-shape) and `/api` (alias).
Envelope: `{ "success": bool, "message": string, "data": ..., "meta": ... }` via `ApiEnvelope`.

## Public browsing (no token; token personalises)

| UI need | Endpoint | Notes |
| --- | --- | --- |
| Home feed | `GET /mingalarpar/market/home` | categories, featured/new/trending/expiring/nearby, featured merchants |
| Category tree | `GET /mingalarpar/market/categories` | nested children, available counts |
| Category page | `GET /mingalarpar/market/categories/{slug}` | includes parent/children |
| Category offers | `GET /mingalarpar/market/categories/{slug}/offers` | filters + pagination |
| Offer list | `GET /mingalarpar/market/offers` | `q,category,merchant,discount_type,featured,requires_membership,min_discount,location_id,ends_before,latitude,longitude,radius_km,sort,page,limit` |
| Offer detail | `GET /mingalarpar/market/offers/{slug}` | increments `view_count` |
| Merchants | `GET /mingalarpar/market/merchants` | `q,category,featured,page,limit` |
| Merchant detail | `GET /mingalarpar/market/merchants/{slug}` | locations + offers |
| Merchant offers | `GET /mingalarpar/market/merchants/{slug}/offers` | |
| Merchant branches | `GET /mingalarpar/market/merchants/{slug}/locations` | hours included |
| Search | `GET /mingalarpar/market/search` | offers + categories + merchants + meta |
| Suggestions | `GET /mingalarpar/market/search/suggestions?q=` | min 2 chars |

## Member (auth:sanctum)

| UI need | Endpoint | Status |
| --- | --- | --- |
| Eligibility | `GET /mingalarpar/market/offers/{id}/eligibility` | live |
| Redeem | `POST /mingalarpar/market/offers/{id}/redeem` | live, idempotent, throttled |
| My coupons (raw) | `GET /mingalarpar/market/redemptions` | live, `status,page,limit` |
| Coupon detail | `GET /mingalarpar/market/redemptions/{reference}` | live |
| Cancel coupon | `POST /mingalarpar/market/redemptions/{reference}/cancel` | live |
| Wallet (grouped) | `GET /mingalarpar/market/wallet` | **new in this iteration** |
| Favorites | `GET/POST /mingalarpar/market/favorites`, `DELETE .../{offer}` | live |
| Recently viewed | `GET /mingalarpar/market/recently-viewed` | **new** |
| Savings | `GET /mingalarpar/market/savings` | extended with monthly/category/merchant |
| Legacy card overview | `GET /mingalarpar/overview` | live |
| Buy card | `POST /mingalarpar/cards` | wallet-funded |
| Membership QR | `POST /mingalarpar/cards/{card}/qr` | short-lived signed token |

## Merchant (auth, merchant-scoped)

| UI need | Endpoint |
| --- | --- |
| Dashboard KPIs | `GET /mingalarpar/market/merchant/stats` |
| Profile read/update | `GET/PUT /mingalarpar/market/merchant/profile` |
| Branches CRUD | `GET/POST/PATCH/DELETE /mingalarpar/market/merchant/locations[/{id}]` |
| Offers CRUD + submit | `GET/POST /...offers`, `PATCH/DELETE /...offers/{id}`, `POST /...offers/{id}/submit` |
| Redemptions | `GET /...redemptions` |
| Validate coupon | `POST /...redemptions/validate` |
| Complete redemption | `POST /...redemptions/{reference}/complete` |
| Void | `POST /...redemptions/{reference}/void` |

## Admin (admin middleware)

`/mingalarpar/admin/market/{stats,categories,merchants,offers,redemptions}` with approval,
review, feature and status actions; `/admin/mingalarpar` Blade console mirrors it.

## Integration rules enforced

1. Eligibility, discount and savings are server-authoritative.
2. Never send a savings amount from the client.
3. Coupon display uses the `token` (QR) or `code` (manual); both validated server-side.
4. Image URLs from `MarketOfferImageStorage` are signed and time-limited.
5. All list calls use `limit` ≤ 50 and surface `meta.has_more`.

## Known contract gaps

- Merchant crew endpoints and KYB document upload do not exist yet.
- No campaign/merchandising endpoints.
- No push/email notification preference endpoints specific to Mingalarpar.
