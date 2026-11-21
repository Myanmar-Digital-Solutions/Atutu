# Current Architecture (as audited)

## Runtime topology

```
Flutter client (external)        Web SPA public/web/           Admin Blade /admin/*
        |                              |                          Merchant Blade /merchant/*
        |  Bearer token (Sanctum)      |  Bearer token                  |  Session
        +------------------------------+--------------------------------+
                                       |
                              Laravel 12 (Apache/XAMPP)
                       /api/* and /api/v1/* (same routes file)
                                       |
            +--------------------------+---------------------------+
            |                          |                           |
        MariaDB `atutu`          Queue / Scheduler            Filesystem
   (mingalarpar_market_*,       (offers, coupons,        (offer media via
    legacy mingalarpar_*)        hire, ads, business)     MarketOfferImageStorage)
                                       |
                                  Reverb (WebSocket)
```

## Layering in practice

- **Presentation**: `public/web` (vanilla JS), `resources/views/admin/*` + `public/admin.css`,
  `resources/views/merchant/*`.
- **API**: `routes/api.php` (single large file), controllers under `app/Modules/<Module>/Http`.
- **Application/domain**: `app/Modules/<Module>/Services`; explicit state machines in
  HireMe/Trade; market uses service + model scopes.
- **Data access**: Eloquent models, query scopes (`available`, `approved`, `active`, `current`).
- **Cross-cutting**: `ApiEnvelope`, idempotency, audit log, notification service, rate limiters
  (`mingalarpar-redeem` 10/min, `mingalarpar-validate` 60/min, `user-api`, `payments`).

## Mingalarpar market request flow

```
Member ─GET /market/home──────────────► MarketCatalogController ─► MarketCatalogService
                                                                     (Eloquent, resources)
Member ─GET /offers/{id}/eligibility──► MarketOfferController ───► MarketEligibilityService
                                                                     (card, tier rank, limits)
Member ─POST /offers/{id}/redeem──────► MarketOfferController ───► MarketRedemptionService
        (throttle:mingalarpar-redeem, idempotent)                    DB txn + FOR UPDATE
                                                                     ULID ref + token hash
                                                                     coupon code + event
Merchant ─POST /merchant/redemptions/validate ─► MarketMerchantController ─► validateCoupon
Merchant ─POST /.../{ref}/complete ────────────►                          ─► complete
                                                                     discount rules, ledger,
                                                                     savings totals, notify
```

## Conventions that must be preserved

1. Module folders `app/Modules/<Module>/{Models,Services,Http,Console,...}`.
2. Additive migrations; backups before MariaDB runs.
3. JSON envelope `{success,message,data,meta}` produced by `ApiEnvelope`; market controllers
   already emit `data`/`meta` and rely on the middleware for the rest.
4. Tests on SQLite `:memory:` using `RefreshDatabase`, `Sanctum::actingAs`.
5. Both `/api` and `/api/v1` prefixes must remain working (tests use `/api`).
6. Existing routes, Blade consoles and the web SPA must keep working while features are added.

## Known architectural debt

- `routes/api.php` is monolithic (~1.1k lines) and mixes all modules.
- No repository layer (acceptable; query logic lives in services/scopes).
- `MarketCatalogService::nearbyCollection()` hydrates every available offer in PHP.
- Generic membership plans and Mingalarpar tiers are parallel concepts with no shared
  entitlement interface yet.
- Localization is not structured; strings are inline in controllers/Blade/JS.
