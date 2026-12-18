# ATUTU API & Integration Map

Phase 0 · Evidence date: 2026-11-06
Scope: every registered route surface, every external provider contract, every client-to-API
call site, and every inbound/outbound integration path.

Status vocabulary: **WORKING** · **PARTIAL** · **INCOMPLETE** · **ENHANCE** · **DESIGN-ONLY** ·
**PLANNED** · **EXTERNAL** (see `README.md`).

---

## 1. Route surface inventory

| Surface | Prefix | Routes | Middleware | Envelope |
| --- | --- | --- | --- | --- |
| Mobile/web API (v1) | `/api/v1` | 1,515 | `api`, `ApiEnvelope` | ✅ success/error envelope + `request_id` |
| Mobile/web API (legacy) | `/api` | 1,514 | `api` | ❌ raw controller response |
| Admin console | `/admin` | 785 | `web`, session, `admin` | Blade |
| Merchant portal | `/merchant` | 9 | `web`, session, `merchant` | Blade |
| Public web app | `/web` | static | — | Vanilla JS PWA |
| Realtime | `/app/` | WebSocket | Reverb auth | Broadcast channels |
| Webhooks (out) | n/a | event-driven | HMAC | `X-Atutu-Signature` |
| **Total registered routes** | — | **3,861** | — | — |

Re-counted 2026-11-19 with `php artisan route:list --json` (per-method rows, the
same unit the Phase 1 count used). The Live hub (3), Shorts (19) and Awards (15)
surfaces are inside the `/api/v1` figure.

### The dual-surface problem (HIGH)

`bootstrap/app.php` registers `routes/api.php` **twice**:

```php
->withRouting(api: __DIR__.'/../routes/api.php', ...)   // → /api

Route::middleware(['api', ApiEnvelope::class])
    ->prefix('api/v1')
    ->group(base_path('routes/api.php'));               // → /api/v1
```

Consequences:

1. Every API endpoint exists twice with **two different response shapes**. `/api/...` returns
   the controller payload directly; `/api/v1/...` wraps it in `{success, data, meta, request_id}`.
2. The member PWA calls the **legacy** surface (`API_BASE = ${BASE_PATH}/api` in
   `public/web/app.js`), so the flagship client does not consume the documented contract.
3. `ApiDocsTest` and `docs/openapi.yaml` describe `/api/v1` only. The 660 legacy routes are
   undocumented and untested for contract.
4. A response-format fix on one surface silently diverges from the other.

**This is the single highest-leverage API decision in the transformation.** Plan: keep both
surfaces, make `/api` a *deprecated alias* that internally delegates to the v1 controller with
a compatibility shim, freeze it, and migrate the PWA to `/api/v1` behind a runtime flag. No
breaking removal without a documented deprecation window.

### Route distribution by domain (from `route:list --json`)

The `/api/v1` surface splits roughly as: Shop ~120, Mingalarpar ~85, Trade 58, HireMe ~50,
Taxi ~45, Chat ~40, Wallet ~30, MiniApps ~20, Memberships ~25, Auth/Users ~25, Donations ~15,
Learning ~15, Bills ~12, Jobs ~10, Ads ~10, Business ~12, Dictionary ~6, Public services ~6,
Weather ~3, Delivery ~5.

---

## 2. Response contract

### Envelope (`app/Modules/Shared/Http/Middleware/ApiEnvelope.php`)

Success:

```json
{ "success": true, "data": {...}, "meta": {...}, "request_id": "01J..." }
```

Error:

```json
{ "success": false, "error": { "code": "...", "message": "...", "details": {...} },
  "request_id": "01J..." }
```

- Implemented as **middleware**, not a response macro — a controller that streams or returns a
  `BinaryFileResponse` bypasses it.
- `request_id` is assigned by `AssignRequestId` (prepended global middleware) and echoed in
  logs, so a client error report can be traced to a log line.
- Pagination metadata is present on list endpoints (`current_page`, `per_page`, `total`,
  `last_page`), asserted by `tests/Feature/ApiV1Test.php`.
- Versioning is **URL-path only**. No `Accept` header negotiation. Breaking change = `/api/v2`.

### Consistent, enforced behaviours

- `dedupe` alias → `DedupeRequest` middleware.
- `idempotent` alias → `Idempotency` middleware, **77 route declarations** use it.
- Throttling via ~30 named limiters defined in `AppServiceProvider`.
- JSON exception rendering through `ApiEnvelope::renderThrowable` for `/api/v1`.
- `SecurityHeaders`, `ForceHttps` appended globally.

### Inconsistencies

| Issue | Evidence |
| --- | --- |
| Two shapes (`/api` vs `/api/v1`) | §1 |
| Envelope not applied to file downloads | middleware-only design |
| Some list endpoints return bare arrays under `data` vs `{items: []}` | mixed across modules |
| Error `code` strings not centrally enumerated | ad-hoc per controller |
| No documented deprecation policy | absent from `docs/openapi.yaml` |
| Abilities not enforced | Sanctum token created with `['mobile']`, no `ability:` middleware |

---

## 3. OpenAPI contract state

| Metric | Value |
| --- | --- |
| File | `docs/openapi.yaml` (34,377 lines, 1,429 paths, 1,715 operations, contract `1.6.0`) |
| Coverage gate | `tests/Feature/ApiDocsTest.php` |
| Gate result (2026-12-18) | 8 of 8 passing — every `/api/v1` route, verb, tag and path parameter is declared |
| Missing routes | none |

The 52 undocumented routes found in Phase 0 were all *newly shipped, working*
endpoints. They have since been documented, along with the follow-up wave payment
and trade review endpoints (`/payments/wave/callback`, `/wallet/topups/wave`, three
trade review routes), and the Live hub (`/live`, `/live/{match}`,
`/live/{match}/watch`) and Shorts surface (`/shorts`, `/shorts/{short}`,
`/shorts/media/{short}`, views, likes, comments, shares, follows, tips and the
creator desk).

The Suite gap recorded here on 2026-11-19 (`/api/v1/suite/*` shipped without its entries) is
closed: the gate now compares both directions, so a documented path with no live route fails
the suite alongside an undocumented route. The one survivor of that sweep was
`/suite/accounting/documents/{document}/credit-note`, which never had a route — credit notes are
`kind: credit_note` documents created through `POST /suite/accounting/documents` — and it was
removed from the contract rather than implemented.

Caveat: this repository is being developed concurrently. The gate only stays green if every
route addition ships with its OpenAPI entry; CI now enforces that on every PR.

---

## 4. Member client integration (PWA)

`public/web/app.js` — 66,125 lines, 2.95 MB (re-counted 2026-11-19), no framework,
no bundler.

| Metric | Value |
| --- | --- |
| API base | `${BASE_PATH}/api` → **legacy surface** |
| `api()` call sites | 309 |
| Distinct literal endpoint paths | 111 |
| View branches (`case` in router) | 207 |
| History API usage | none (`pushState`/`popstate` absent) |
| Deep linking | none |
| i18n | none (`manifest.lang = en`, inline English + hard-coded Burmese strings) |

Implications for integration work:

- Any endpoint change must be checked against **111 literal paths in one 1.1 MB file** — there
  is no type system, no client SDK, no generated layer.
- Because there is no history routing, the whole app lives at one URL. Adding real routes is a
  UI change touching 207 view branches.
- 309 call sites against 111 paths means heavy reuse; a per-path compatibility test is feasible
  and should be built before switching to `/api/v1`.

### Mini App integration model

The PWA registry (`GET /api/v1/mini-apps`) returns 27 active apps ordered by `position`. But
the member UI routes each app by a hard-coded `case` switch. **A new app cannot be activated
without shipping a frontend release.** The registry is a display list, not an activation
mechanism.

---

## 5. Admin and merchant consoles

### Admin console (Blade, 785 routes, 337 views)

- Every route passes `EnsureUserIsAdmin` → `users.is_admin === true`. There is no finer
  permission. One compromised admin session owns the entire platform.
- Group sizes: shop 55, hireme 39, memberships 29, mini-apps 29, taxi 28, mingalarpar 25, and
  the remainder spread across the other modules.
- Admin actions write `audit_logs` (546 rows in dev), but only wallet, redemption and
  bill-review paths record before/after payloads.

### Merchant portal (Blade, 9 routes)

- Logs in through `merchant_users`, scoped to a single `market_merchant`.
- Capabilities: view redemptions, complete a redemption with a bill photo, view basic stats.
- No crew management, no KYB upload, no campaign tools, no menu/offer editing. These are the
  Phase 6/10/11 follow-ups already listed in `docs/implementation/progress.md`.

---

## 6. Realtime integration (Reverb)

`routes/channels.php` defines 9 private channels (re-counted 2026-11-19):

| Channel | Purpose |
| --- | --- |
| `conversation.{id}` | chat messages, typing, receipts |
| `user.{id}` | personal notifications, cross-device sync |
| `delivery.{id}` | courier state transitions |
| `taxi.ride.{id}` | ride state transitions |
| `taxi.driver.{id}` | dispatch offers |
| `hire.request.{id}` / `hire.profession.{id}` | job requests and profession broadcast |
| `event.{eventId}.live` | the second-screen wall of a bookable event's own broadcast |
| `live.{matchId}.air` | sports score and state cues — authorised through the same door as playback, so a members-only feed cannot leak its scoreboard to a guest |

The client never hardcodes the sports channel: `GET /api/v1/live/{match}` returns
`realtime_channel` and the page follows `private-` + that value only while it holds
a token.

Gaps:

- No channel authorization for module-scoped resources beyond ownership checks.
- No presence channels.
- No TURN server (`calls.turn_url => null` in `config/atutu.php`) and no E2EE, so WebRTC calls
  fail behind symmetric NAT.
- Broadcasts are fire-and-forget; there is **no outbox**, so a failed broadcast is lost.

---

## 7. Outbound integrations

| Integration | Driver | State | Evidence |
| --- | --- | --- | --- |
| SMS / OTP delivery | `SMS_DRIVER=log` | **EXTERNAL / NOT WIRED** | `App\Services\Sms\SmsSender`, log driver only in dev |
| Push (FCM) | `PUSH_DRIVER=log` | **PARTIAL** | FCM bridge exists; no credentials; `device_tokens.last_error` monitored manually |
| Email | none | **ABSENT** | No mail channel wired for product notifications |
| Payments | `ATUTU_PAYMENT_DRIVER=mock` | **EXTERNAL / MOCK ONLY** | `PaymentGatewayManager` resolves only `'mock'`; anything else throws |
| Bill payments | `BILLS_DRIVER=mock` | **EXTERNAL / MOCK ONLY** | `MockBillerGateway` |
| Weather | Open-Meteo live | **WORKING (external, no key)** | `WeatherService` calls `api.open-meteo.com/v1/forecast`, labelled sample fallback |
| TURN / WebRTC relay | none | **ABSENT** | `turn_url => null` |
| Webhooks (out) | HMAC-signed | **WORKING** | `webhook_endpoints`, `webhook_deliveries`, retry command |
| Maps / geocoding | none | **ABSENT** | Taxi/delivery use lat/lng only |
| Object storage | local private disks | **PARTIAL** | `ATUTU_MEDIA_DISK` supports S3 but defaults local |

Production guards that already exist (good):

- `AppServiceProvider` fails fast if `payments.driver=mock` and `APP_ENV=production`.
- `ATUTU_OTP_FIXED_CODE` defaults to `123456` in dev — **this must be empty in production**;
  no guard enforces that today. It is a standing auth risk.

### Provider contract rule (from the master spec, adopted)

If a provider is unavailable, ship a **documented contract + sandbox adapter**, never a fake
integration. Concretely, Phase 1 must add:

- `App\Modules\Payments\Contracts\PaymentGateway` implementations for at least one real
  provider, behind `ATUTU_PAYMENT_DRIVER`, with sandbox credentials and a conformance test.
- An `SmsSender` implementation with a conformance test covering delivery failure and retry.
- Each labelled in the UI and API as sandbox until credentials are provisioned.

---

## 8. Inbound integrations (webhooks, callbacks)

- Outbound webhooks are signed with `X-Atutu-Signature` and deduplicated by payload `id` on the
  consumer side; retries run from `routes/console.php`.
- **No inbound provider webhooks exist** — there is no `POST /api/v1/webhooks/{provider}` route
  or controller. Payment and bill providers therefore cannot call back. Today settlement is
  manual (`wallet_topup_reviews`). This must be added with the first real payment adapter.

---

## 9. Client-to-endpoint traceability

| Client | Transport | Base | Auth | Contract coverage |
| --- | --- | --- | --- | --- |
| Web PWA | HTTPS/JSON | `${BASE_PATH}/api` (legacy) | Sanctum bearer | undocumented surface |
| Flutter client (external, `.226`) | HTTPS/JSON | `/api/v1` | Sanctum bearer | partially documented |
| Admin console | server-rendered | `/admin` | session + `is_admin` | n/a |
| Merchant portal | server-rendered | `/merchant` | session + `merchant` | n/a |
| Reverb clients | WSS | `/app/` | channel auth | n/a |

The Flutter client and the web PWA talk to **different API surfaces**. Any behaviour change
must be validated against both, and against the 111 PWA paths specifically.

---

## 10. Integration risks, ranked

| # | Risk | Severity | Mitigation (additive) |
| --- | --- | --- | --- |
| 1 | Dual `/api` + `/api/v1` surfaces with divergent shapes | HIGH | Deprecated alias + runtime flag; migrate PWA to v1; contract test both |
| 2 | Route additions outrun the OpenAPI spec | ~~HIGH~~ **resolved** | Gate green; CI runs `ApiDocsTest` on every PR |
| 3 | Payments and biller are mock-only, no inbound webhooks | HIGH | Real adapter contract + sandbox + callback route |
| 4 | PWA has 309 call sites in one 1.1 MB file, no types | MEDIUM | Per-path compatibility tests before any surface switch |
| 5 | Mini app activation requires a frontend release | MEDIUM | Registry-driven launch route + capability descriptors |
| 6 | Token abilities never enforced | MEDIUM | Add `ability:` middleware per route group |
| 7 | `OTP fixed code 123456` has no production guard | MEDIUM | Add fail-fast guard alongside the payment guard |
| 8 | No inbound webhooks, no idempotency on callbacks | MEDIUM | `idempotent` middleware on provider callbacks |
| 9 | Broadcasts fire-and-forget, no outbox | LOW-MEDIUM | `outbox_events` + retry worker |
| 10 | No email channel | LOW-MEDIUM | Mail notification channel on existing Notifications module |

---

## 11. Conclusion

The API is **broad and functionally complete** for what exists (660 v1 routes, envelope,
pagination, idempotency, throttling, request tracing). The integration posture is where the
gaps are:

- **two surfaces instead of one documented one**,
- **a failing contract gate with 52 known-missing paths**,
- **mock-only money and SMS providers with no inbound callbacks**,
- **a client that cannot take a new mini app without a release**.

Every one of these is fixable additively. None requires an API rewrite: the v1 contract is
sound, and the correct move is to make `/api` a deprecated alias, close the 52-path
documentation gap, and wire real provider adapters behind the existing interfaces.
