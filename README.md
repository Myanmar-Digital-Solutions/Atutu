# Atutu Backend

Laravel 12 API for the Atutu Flutter app: phone OTP authentication, profiles,
direct and group messaging with read state, contact matching, WebRTC call
signalling over Laravel Reverb, install/device tracking, payments and wallet,
shop with cart and orders, moments, in-app notifications, reports and an
admin analytics console.

## Vision

> လူသားတွေအားလုံးဟာ သူဟာသူအလုပ်လုပ် ပြီး ပိုက်ဆံရှာ...
> Atutu မှာတော့ ဘာ ချွင်းချက်မှမရှိဘဲ အတူတကွလုပ်ဆောင်မည်...
> ပိုက်ဆံရှာ၊ ပညာရှာ၊ အလုပ်ရှာ၊ etc...

Everyone else works alone and earns alone. In Atutu, with no exception,
everyone works together — to earn, to learn, to find work, and more.

Every module here exists to close one of those loops *between people*, not to
hand a single person a better tool. Full strategy, personas and roadmap:
[docs/vision/ATUTU_VISION.md](docs/vision/ATUTU_VISION.md). Burmese landing and
onboarding copy: [docs/vision/LANDING_COPY_MM.md](docs/vision/LANDING_COPY_MM.md).

## Stack

- PHP 8.2+, Laravel 12
- Laravel Sanctum bearer tokens
- Laravel Reverb (Pusher protocol) for realtime events
- MySQL by default; SQLite is supported and used by the test suite
- PHPUnit feature/unit tests

## Setup

```bash
composer install
cp .env.example .env        # skip when .env already exists
php artisan key:generate
# Create the database named in .env (default: atutu), then:
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8000
```

The seeder projects the mini-app manifests into the launcher. After changing a
manifest on an existing database, re-run that projection:
`php artisan mini-apps:discover --sync` (drop `--sync` to only report drift).

Start the realtime server in a second terminal:

```bash
php artisan reverb:start
```

On this XAMPP box use `powershell -File scripts/ops/reverb-service.ps1` instead:
it restarts Reverb if it dies, and `-Install` registers it to start at logon.
An unsupervised `reverb:start` in a terminal that closes is the single most
common reason calls stop working.

In `local`, OTP codes are written to `storage/logs/sms.log`, exposed as
`debug_code` in the OTP response, and logged. The app uses these demo accounts
after seeding: `+959100000001` (`@aung`) and `+959100000002` (`@su`).

To skip SMS entirely, set `ATUTU_OTP_FIXED_CODE=123456`. That code is then
accepted for any phone number in every environment, so unset it before going
live.

### Environment highlights

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_URL` | `http://127.0.0.1:8000` | Base URL |
| `DB_CONNECTION` | `mysql` | `mysql` or `sqlite` |
| `BROADCAST_CONNECTION` | `reverb` | Realtime broadcaster |
| `REVERB_APP_KEY` | `atutu-key` | Must match the Flutter `REVERB_APP_KEY` |
| `REVERB_HOST` / `REVERB_PORT` | `127.0.0.1` / `8080` | Reverb endpoint |
| `REVERB_SERVER_PORT` | `8080` | Port Reverb listens on; must match the `/app/` proxy |
| `ATUTU_CALL_STUN_URLS` | Google STUN | Comma/newline-separated, sent to clients as ICE servers |
| `ATUTU_CALL_TURN_URL` | – | Required for calls across NAT/mobile data |
| `ATUTU_CALL_FORCE_RELAY` | `false` | Force `iceTransportPolicy: relay` for every call |
| `ATUTU_CALL_RECORDING` | `false` | Offer the record control and accept the uploads; Admin > Calls writes the same key |
| `ATUTU_CALL_RECORDING_RETENTION_DAYS` | `30` | Days a finished capture keeps its audio; the row survives as `expired` |
| `ATUTU_CALL_RECORDING_UPLOAD_GRACE` | `60` | Minutes after a stop that an upload is still accepted |
| `ATUTU_CALL_RECORDING_MAX_MB` | `200` | Largest capture the server stores |
| `ATUTU_CALL_RECORDING_DISK` | `local` | Private disk holding the audio, streamed by `GET /call-recordings/{recording}/file` |
| `SMS_DRIVER` | `log` | SMS gateway driver |
| `ATUTU_DEFAULT_COUNTRY_CODE` | `95` | Expands local `09…` numbers |
| `ATUTU_OTP_TTL` | `300` | Code lifetime in seconds |
| `ATUTU_OTP_RESEND_COOLDOWN` | `60` | Minimum seconds between sends |
| `ATUTU_OTP_MAX_ATTEMPTS` | `5` | Wrong-code attempts per code |
| `ATUTU_OTP_FIXED_CODE` | – | Temporary fixed code accepted for any phone |
| `ATUTU_PAYMENT_DRIVER` | `mock` | Payment gateway (`mock` settles locally) |
| `ATUTU_CURRENCY` | `ATT` | Base currency override for payments, wallet and shop |
| `ATUTU_DEFAULT_COUNTRY` | `MM` | Market used when a request carries no country hint |
| `ATUTU_DEFAULT_LOCALE` | `en` | Fallback locale when `Accept-Language` is unsupported |
| `ATUTU_FX_ALLOW_INVERSE` | `true` | Derive missing FX pairs from the stored inverse |
| `ATUTU_WALLET_MIN_TOPUP` | `1000` | Minimum wallet top-up |
| `ATUTU_WALLET_MAX_TOPUP` | `5000000` | Maximum wallet top-up |
| `ATUTU_WALLET_TRANSFER_MIN` | `100` | Minimum P2P transfer |
| `ATUTU_WALLET_TRANSFER_MAX` | `5000000` | Maximum P2P transfer |
| `ATUTU_WALLET_TRANSFER_EXPIRY_HOURS` | `24` | Hours before an unaccepted transfer is auto-returned |
| `ATUTU_WALLET_WITHDRAW_MIN` | `1000` | Minimum wallet withdrawal |
| `ATUTU_WALLET_WITHDRAW_MAX` | `5000000` | Maximum wallet withdrawal |
| `ATUTU_WALLET_MIN_BALANCE` | `10000` | Locked wallet balance that can never be withdrawn |
| `ATUTU_WALLET_PAY_CODE_TTL` | `3600` | Seconds an AtutuPay QR code stays valid |
| `ATUTU_WALLET_RED_PACKET_MIN` | `100` | Minimum red packet total |
| `ATUTU_WALLET_RED_PACKET_MAX` | `5000000` | Maximum red packet total |
| `ATUTU_WALLET_RED_PACKET_MAX_COUNT` | `100` | Maximum packets per red packet |
| `ATUTU_WALLET_RED_PACKET_EXPIRY_HOURS` | `24` | Hours before unclaimed red packets refund |
| `ATUTU_SHOP_SHIPPING_FEE` | `0` | Flat shipping fee added at checkout |
| `ATUTU_SHOP_MAX_QUANTITY` | `99` | Max quantity per cart line |
| `ATUTU_PLATFORM_FEE_PERCENT` | `10` | Default platform fee (%) on seller sales (editable in Settings → Shop) |
| `ATUTU_RESELLER_COMMISSION_BPS` | `1000` | Default cut a shop offers a reseller, in basis points (2%–40% allowed) |
| `ATUTU_RESELLER_MONTHLY_CAP` | `250000` | Commission a member may be paid in a month before the rest waits for an admin |
| `ATUTU_RESELLER_REQUIRE_APPROVAL` | `true` | New reseller programmes need an admin ok before members can sell them |
| `ATUTU_BUSINESS_AUTO_RENEW` | `true` | Auto-renew business plans by default |
| `ATUTU_BUSINESS_RENEW_AHEAD_DAYS` | `3` | Charge renewals this many days before expiry |
| `ATUTU_BUSINESS_MAX_RENEWAL_FAILURES` | `3` | Failed auto-renew attempts before switching auto-renew off |
| `ATUTU_BUSINESS_PRORATION` | `true` | Credit unused time when switching plans |
| `ATUTU_BUSINESS_BROADCAST_RECENT_DAYS` | `30` | Window for the recent-buyers broadcast segment |
| `ATUTU_BUSINESS_BROADCAST_TOP_BUYERS` | `100` | Size of the top-buyers segment |
| `ATUTU_BUSINESS_BROADCAST_RECIPIENTS` | `1000` | Maximum recipients per broadcast |
| `ATUTU_BUSINESS_BROADCAST_SCHEDULE_DAYS` | `60` | How far ahead a broadcast can be scheduled |
| `ATUTU_LOYALTY_POINT_VALUE` | `1` | Currency value of one loyalty point |
| `ATUTU_LOYALTY_EARN_AMOUNT` | `1000` | Spend required to earn points |
| `ATUTU_LOYALTY_POINTS_PER_AMOUNT` | `1` | Points awarded per earn block |
| `ATUTU_LOYALTY_MAX_REDEEM_PERCENT` | `50` | Max share of an order payable with points |
| `ATUTU_DONATION_MIN` | `500` | Minimum one-off donation amount |
| `ATUTU_DONATION_MAX` | `5000000` | Maximum one-off donation amount |
| `ATUTU_DONATION_LIST_LIMIT` | `20` | Campaigns returned per page |
| `ATUTU_DONATION_RECEIPT_PREFIX` | `DON` | Receipt reference prefix (`DON-YYYYMMDD-XXXXXXXX`) |
| `ATUTU_DONATION_THANKS` | `true` | Send a thank-you notification with the receipt |
| `ATUTU_DONATION_MILESTONES` | `true` | Notify donors at 50% and 100% of the goal |
| `ATUTU_DONATION_RECURRING` | `true` | Enable recurring donation plans |
| `ATUTU_DONATION_RECURRING_MIN` | `500` | Minimum recurring amount |
| `ATUTU_DONATION_RECURRING_MAX` | `5000000` | Maximum recurring amount |
| `ATUTU_DONATION_RECURRING_MAX_PLANS` | `5` | Active plans allowed per donor |
| `ATUTU_DONATION_RECURRING_MAX_FAILURES` | `3` | Failed attempts before a plan pauses |
| `ATUTU_DONATION_RECURRING_BATCH` | `200` | Plans processed per scheduler run |
| `ATUTU_BOOKINGS_ENABLED` | `true` | Mount the stays catalogue and booking API |
| `ATUTU_BOOKINGS_CURRENCY` | `ATUTU_CURRENCY` | Currency for stay quotes and receipts |
| `ATUTU_BOOKINGS_SEARCH_LIMIT` | `20` | Default page size for stay search |
| `ATUTU_BOOKINGS_MAX_NIGHTS` | `30` | Longest stay a member can book |
| `ATUTU_BOOKINGS_MAX_ROOMS` | `5` | Rooms per stay booking |
| `ATUTU_BOOKINGS_MAX_GUESTS` | `20` | Guests per stay booking |
| `ATUTU_BOOKINGS_ADVANCE_DAYS` | `365` | How far ahead check-in can be |
| `ATUTU_BOOKINGS_PLATFORM_FEE_BPS` | `1200` | Platform share of a completed stay |
| `ATUTU_BOOKINGS_SERVICE_FEE_BPS` | `0` | Guest service fee added to the quote |
| `ATUTU_BOOKINGS_TAX_BPS` | `0` | Tax added to the quote |
| `ATUTU_TICKETS_ENABLED` | `true` | Mount the events catalogue and ticketing API |
| `ATUTU_TICKETS_CURRENCY` | `ATUTU_CURRENCY` | Currency for ticket orders |
| `ATUTU_TICKETS_SEARCH_LIMIT` | `20` | Default page size for event search |
| `ATUTU_TICKETS_MAX_PER_ORDER` | `10` | Ticket types per order |
| `ATUTU_TICKETS_PLATFORM_FEE_BPS` | `800` | Platform share of ticket sales at settlement |
| `ATUTU_TICKETS_SERVICE_FEE_BPS` | `0` | Buyer service fee per ticket |
| `ATUTU_TICKETS_REFUND_FULL_HOURS` | `72` | Full refund window before the event |
| `ATUTU_TICKETS_REFUND_PARTIAL_HOURS` | `24` | Partial refund window before the event |
| `ATUTU_TICKETS_REFUND_PARTIAL_BPS` | `5000` | Refund share inside the partial window |
| `ATUTU_BOOKING_WRITES_PER_MINUTE` | `15` | Booking write throttle per member |
| `ATUTU_BOOKING_SEARCH_PER_MINUTE` | `60` | Public stays/events search throttle |
| `ATUTU_TICKET_WRITES_PER_MINUTE` | `10` | Ticket write throttle per member |
| `ATUTU_MOMENT_BODY_MAX` | `2000` | Maximum characters in a moment caption |
| `ATUTU_MOMENT_COMMENT_MAX` | `1000` | Maximum characters in a comment |
| `ATUTU_MOMENT_MAX_IMAGES` | `9` | Photos allowed per moment |
| `ATUTU_DEVICE_EVENT_BATCH` | `100` | Max events per tracking batch |
| `PUSH_DRIVER` | `log` | Push driver (`log` or `fcm`) |
| `FCM_CREDENTIALS_PATH` | – | Service-account JSON path for FCM HTTP v1 |
| `FCM_CREDENTIALS_JSON` | – | Inline service-account JSON (wins over the path) |
| `AI_DRIVER` | `gemini` | AI provider — `gemini`, `openai`, `anthropic`, `groq`, `mistral`, `deepseek`, `xai`, `ollama` or `disabled`, editable in Settings → Integrations |
| `{PREFIX}_API_KEY` | – | Provider key, one of `GEMINI_`, `OPENAI_`, `ANTHROPIC_`, `GROQ_`, `MISTRAL_`, `DEEPSEEK_`, `XAI_`, `OLLAMA_` (stored encrypted when saved in Settings) |
| `{PREFIX}_MODEL` | per provider | Model id asked of that provider: `gemini-3.8-flash`, `gpt-5.4-mini`, `claude-sonnet-4-6`, `openai/gpt-oss-120b`, `mistral-small-latest`, `deepseek-chat`, `grok-4-fast`, `llama3.1` |
| `{PREFIX}_BASE_URL` | vendor endpoint | Request endpoint — point at a proxy in a supported region when the server is blocked |
| `{PREFIX}_TIMEOUT` | `30` | Per-provider request timeout in seconds |
| `ATUTU_AI_LAYOUT_ENABLED` | `false` | Let the scheduler ask the AI provider for layouts (Settings → Integrations) |
| `ATUTU_AI_LAYOUT_APPLY` | `false` | Write accepted layouts onto records instead of storing suggestions only |
| `ATUTU_AI_LAYOUT_AUTO_QUEUE` | `false` | Auto-queue featured businesses and upcoming showtimes that lack a layout |
| `ATUTU_AI_LAYOUT_MAX_PER_RUN` | `6` | AI calls the layout run may spend |
| `ATUTU_AI_LAYOUT_QUEUE_PER_TARGET` | `10` | Subjects discovered per target per run |
| `WEBHOOK_ENDPOINTS` | `[]` | JSON array of outbound webhooks (`url`, `secret`, `events?`) |
| `CORS_ALLOWED_ORIGINS` | `*` | Comma-separated browser origins |

Never reuse the example Reverb secret or enable `APP_DEBUG` in production.

## Tests

```bash
php artisan test
```

Tests run on in-memory SQLite. Reverb, MySQL, and a real SMS provider are not
required. There are feature tests for OTP flows, profile/search, conversations,
message pagination and idempotency, unread counts, contacts, calls, broadcast
channel authorization, device installs and events, payments and wallet
ledgering, shop cart/checkout/refunds, coupons and automatic discounts,
membership plans and loyalty points, business account plans/add-ons, renewals,
proration, broadcasts and analytics, moments visibility and interactions,
notifications, reports/moderation, offline sync and delivery receipts, push
preferences and FCM token pruning, health readiness, webhook retry, job sharing
and referral rewards, work teams, awards editions through to a sealed reveal, the
live sports hub and its per-viewer playback door, the shorts feed and its
audience-checked media route, and every admin console page.

## Conventions

- The canonical API is `/api/v1` and accepts/returns JSON. Success responses
  use `{ "success": true, "data": ..., "meta": { ... } }`; errors use
  `{ "success": false, "error": { "code", "message", "details" } }`. The full
  contract lives in [docs/openapi.yaml](docs/openapi.yaml).
- The legacy `/api` prefix remains available without the envelope for older app
  builds. New clients should use `/api/v1`; the Flutter client can be pointed
  at either prefix with `--dart-define=API_BASE_URL=...`.
- Authenticated routes need `Authorization: Bearer <token>`.
- Validation failures return `422` with
  `error.code = validation_error` and field messages in
  `error.details.<field>[0]`.
- `204 No Content` responses have an empty body.
- Timestamps are ISO-8601 UTC strings.
- Phone numbers are normalized to E.164. Local Myanmar numbers such as
  `09 555 000 111` become `+959555000111`.
- Market-scoped requests may send `X-Atutu-Country` (ISO-3166 alpha-2) and
  `X-Atutu-City` (city slug). Without them the market comes from the profile,
  then the phone dial code, then `ATUTU_DEFAULT_COUNTRY`.
- Lists return `data: [...]` with pagination flags in `meta`; single resources
  return the object as `data`.
- Message pages are chronological (oldest to newest) and load backwards using
  `before_id`; catch-up queries use `after_id` (or `/messages/sync`).
- Writes are idempotent where retries are expected (`client_id` on messages,
  direct-conversation creation).

### Terminology

User-facing copy follows one vocabulary across the member app, admin console,
merchant/partner portals and docs: **Member**, **Creator**, **Contribution**,
**Rewards** (points), **Earnings** (money), **Business**, **Voice input**,
**Live** (UI) vs **Realtime** (connection layer), **Search**, and **User base**
(aggregate metric only). The full rules and the banned variants live in
[docs/atutu/TERMINOLOGY.md](docs/atutu/TERMINOLOGY.md). API fields, database
columns, route paths and code identifiers keep their existing names.

### Rate limits

| Limiter | Limit |
| --- | --- |
| OTP request | 5/min per IP, 5 per 15 min per phone, 60 s cooldown |
| OTP verify | 20 per 10 min per IP + phone |
| Public API (health, install) | 120/min per IP |
| Public catalogues (weather, markets, prices, directory) | 240/min per IP |
| Authenticated API | 240/min per user |
| Send message | 60/min per user |
| Device event batches | 120/min per user |
| Payments and top-ups | 10/min per user |
| Order creation | 10/min per user |
| Job shares and team writes | 30/min per user |
| Moments writes | 30/min per user |
| Report submissions | 10/min per user |

### Caching and deprecation

Public catalogue routes (`weather`, `markets`, `market`, `public-services`,
`prices`, `currencies`, `donation-campaigns`, `stays`, `events`, `dining`,
`cinema`, `tours`, `wellness`, `mingalarpar/market`, `job-shares/{token}`)
send `ETag`, `Vary` and a `Cache-Control` policy with
`stale-while-revalidate`. Repeat requests with a matching `If-None-Match`
receive `304 Not Modified` with an empty body. Health checks and authenticated
responses remain `no-store`.

Legacy `/api` responses also carry `Deprecation`, `Sunset`, `Link` and
`Warning` headers pointing at `/api/v1`. Set `ATUTU_LEGACY_API_DEPRECATED=false`
to suppress them.

## Authentication

The examples below show the legacy `/api` payloads. Under `/api/v1` the same
payload is wrapped as `{ "success": true, "data": <payload> }`.

### `POST /api/auth/otp/request`

```json
{ "phone": "09 555 000 111" }
```

```json
{ "expires_in": 300, "debug_code": "123456" }
```

`debug_code` is only present in `local` when using the log SMS driver.

### `POST /api/auth/otp/verify`

```json
{ "phone": "09 555 000 111", "code": "123456" }
```

```json
{
  "token": "1|...",
  "is_new": true,
  "user": { "id": 11, "name": null, "phone": "+959555000111", "username": null, "avatar_url": null, "last_seen_at": "2026-11-03T15:58:06+00:00" }
}
```

### `POST /api/auth/logout`

Revokes the current bearer token.

## Profile and discovery

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/me` | – | User (with private settings) |
| `PATCH` | `/api/me` | `name?`, `username?`, `about?`, `date_of_birth?`, `gender?`, `location?`, `website?`, `discoverable?`, `message_privacy?`, `call_privacy?`, `last_seen_visibility?`, `profile_photo_visibility?`, `read_receipts?`, `push_notifications?`, `push_previews?` | User |
| `GET` | `/api/users/search?q=` | – | User or `404` |
| `GET` | `/api/users/{id}` | – | User plus `is_blocked`, `is_blocked_by`, `can_message`, `can_call` |

`q` accepts a phone number (normalized), `@username`, exact username, or a name
prefix. Usernames are lowercase, 3–30 characters (`[a-z0-9_]`), and unique.
Authenticated requests refresh `last_seen_at` at most once a minute.

Profile fields:

- `about` – 160-character bio; `location` – 100 characters; `website` – a valid
  URL up to 255 characters.
- `date_of_birth` – `Y-m-d`, before today and not before 1900.
- `gender` – `male`, `female`, `other`, or `prefer_not_to_say`.
- `profile_photo_visibility` and `last_seen_visibility` – `everyone`,
  `contacts`, or `nobody`. `message_privacy` and `call_privacy` use the same
  values to gate new conversations and calls.
- `read_receipts` – boolean; only returned to the owner.
- `push_notifications` – master push switch; `push_previews` controls whether
  message text appears in notifications. Both are owner-only and default to on.

Anyone signed in can view another member's approved profile details (`about`,
birthday, gender, location, website, verified badge, join date). Phone, email,
and privacy settings stay private to the owner; blocked or deactivated profiles
return the block flags or `404` as appropriate. Send `null` for an optional
field to clear it. Sending an empty string also clears it.

Admins can grant a verified badge, force logout, ban/unban, and export a user's
data from the Blade admin panel (`/admin/users/{id}`); every action is written to
`audit_logs`.

## Notifications

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/notifications` | `state=all\|unread\|read`, `group=all\|money\|work\|social\|travel\|services\|system`, `type`, `before_id`, `limit`, `with_counts=1` |
| `GET` | `/api/notifications/counts` | Whole-inbox tallies per group and per type |
| `GET` | `/api/notifications/unread-count` | Badge count |
| `GET` | `/api/notifications/{id}` | Opens one notification and marks it read |
| `POST` | `/api/notifications/{id}/read` | Marks one notification read |
| `POST` | `/api/notifications/read-all` | Optional `group` or `type` scopes the sweep |
| `DELETE` | `/api/notifications/{id}` | Removes one notification |

Each notification carries `type`, `group`, `target.screen` and `target.params`
so clients can deep-link to the linked screen. The PWA groups the inbox into
Money, Work, Social, Travel, Services and System chips, shows unread badges from
`/notifications/counts`, and keeps the badge in sync from the
`private-user.{id}` Reverb channel. Push payloads embed the same `target` as
JSON so tapping a system notification opens the right screen.

## Admin panel

`/admin` is a session-authenticated Blade area for staff accounts
(`users.is_admin`). Highlights:

- **Users** – filter by status (`active`, `banned`, `verified`, `deactivated`)
  and search by name, phone, username, email, bio, or location. The detail page
  shows profile details, privacy preferences, sessions, push devices, blocks,
  conversations, contacts, recent calls/messages, and the audit trail.
- **Actions** – export a JSON bundle (`GET /admin/users/{id}/export`), toggle
  verification, force logout, and ban/unban. Tokens and browser sessions are
  revoked on ban and force logout.
- **Analytics** – growth, DAU, installs, revenue, order/payment status mix and
  top products for a 7/14/30/90-day window.
- **Devices** – search installs by user, model or install id; filter claimed,
  anonymous and uninstalled devices; inspect the event ledger.
- **Moments** – review active and removed posts, audiences and reminders; remove
  or restore a moment and notify its author.
- **Reports** – triage the open queue, resolve or dismiss a report, optionally
  delete the reported moment or ban the reported account, and notify the
  reporter.
- **Mingalarpar** – member cards, catalogue categories (CRUD with parent,
  ordering, visibility and home-screen flags), market merchants (review queue,
  detail page with branches/offers/redemptions, approve/reject/suspend/
  reactivate), market offers (detail page with terms, discount window, media,
  approve/reject/suspend and feature toggle) and the cross-merchant redemption
  ledger with per-redemption coupon/timeline detail and CSV export. Every
  write is audit-logged and notifies the affected member or merchant.
- **Shop** – product and category CRUD, order search, status updates and
  cancellation (stock release + wallet refund), and payment refunds.
- **Promotions & membership** – coupon and automatic discount CRUD (scope,
  limits, date windows), membership plan CRUD with pause/activate, duplicate,
  display-order moves and bulk updates, subscriber search, cancellation, comped
  grants, paid-day extensions, wallet refunds, force-expiry and auto-renew
  toggles, a renewal queue (7/14/30/60-day windows with value at risk), revenue
  by plan and billing cycle, growth/churn reports, and manual loyalty point
  adjustments with an audit trail.
- **Wallets** – balances, ledger entries, and manual credit/debit adjustments
  with an audit trail and user notification.
- **Bills** – mobile top-ups, data packages and utility bills (`BillProvider`,
  `BillProduct`, `BillPayment`). Payments debit the wallet inside the same
  transaction, save the account for next time and notify the member; utilities
  are re-looked up server-side so the charged total always matches the biller.
  `ATUTU_BILLER_DRIVER=mock` keeps the gateway deterministic locally. Admins
  manage the catalogue at `/admin/bills`: an overview of provider/product/payment
  totals and daily paid volume, provider and product visibility toggles at
  `/admin/bills/providers`, and a searchable payment ledger with CSV export at
  `/admin/bills/payments`.
- **Weather & alerts** – `/admin/weather` shows the forecast provider status,
  cached city list and alert thresholds; a **Weather & alerts** settings group
  (`/admin/weather/settings`) overrides `weather.*` runtime config (sample
  fallback, default city, cache/timeout values, rain/wind/heat/flood thresholds).
- **Dictionary** – English–Myanmar entries at `/admin/dictionary/entries` with
  create/edit/delete, featured toggle, bulk feature/unfeature/delete, quality
  filters (missing example/pronunciation/part of speech/synonyms), a source
  filter (curated, illustrated, atutu, engmyan, ornagai), CSV import (word,
  myanmar, definition and optional pronunciation/category/synonyms/featured
  columns, 5,000-row cap) and filtered CSV export. The overview shows six stat
  cards (entries, categories, favourites, quiz plays, curated, illustrated) plus
  an entries-by-source breakdown; the entry list flags curated rows and rows with
  illustrations, and definitions accept up to 20,000 characters of rich HTML.
  `/admin/dictionary/favorites` ranks the most-saved words,
  `/admin/dictionary/quiz` tracks plays, accuracy and top learners, and
  `/admin/dictionary/duplicates` groups repeated word + Myanmar pairs for cleanup.
- **Market prices** – daily commodity boards for bananas, cigarettes, snacks,
  fuel, gold and more at `/admin/market-prices`. The overview totals items,
  categories, quotes and pending reports; the item page supports create/edit/
  delete, category, unit, keywords, featured flag, visibility toggles, a per-item
  quote currency and a "quoted with a sell side" flag, CSV import
  (5,000-row cap) and export. The quote ledger at `/admin/market-prices/quotes`
  filters by status, source, region, item and date, exports CSV (sell price and
  reading clock included), and lets admins publish a price — buy and sell, with an
  optional intraday `recorded_at` that has to fall on the same market day — or
  approve/reject/delete crowd reports (rejections keep a
  reason). `/admin/market-prices/alerts` lists member alerts with pause state and
  removal. The **Market prices** settings group (`/admin/market-prices/settings`)
  overrides `market_prices.*` (enable, default region, review requirement, history
  window, nearby radius, report bounds).
- **Public services** – service guides at `/admin/public-services/services`
  (category, fees, required documents, ordered steps, office link, visibility,
  featured flag, CSV export) and the offices they point at under
  `/admin/public-services/offices` (address, township/city, contact, opening
  hours, map coordinates, CSV export). Deleting an office unassigns its services.
- **Notifications** – inspect the platform feed, filter by group/type/state,
  review per-group counts and broadcast an announcement to all active users or a
  single account. The **Delivery** tab shows channel readiness, device reach,
  recent push failures and the busiest notification types.
- **Live sports** – `/admin/live` filters the card by keyword, sport and status, and
  opens one fixture at `/admin/live/matches/{id}`. **New fixture** takes title,
  optional Burmese title, sport, competition, stage, both contestants, venue, city,
  timezone, kickoff and end, cover image, an optional linked bookable event and a
  status. A second panel sets who may watch (`free`/`members`) and where the picture
  comes from (`feed_url`/`replay_url`, https only, `feed_kind`
  `youtube`/`facebook`/`hls`/`embed`, `broadcaster_name`). Publishing refuses a
  match with no kickoff or no feed. Per match the console moves the status, posts a
  score with a result note, features the row on the hub and deletes it.
- **Shorts** – `/admin/shorts` lists clips with their counters and hides or
  restores one (`hidden_at` + `hidden_reason`, never a delete),
  `/admin/shorts/creators` ranks creators, and `/admin/shorts/{id}/media` streams
  the file through the server so a reviewer sees exactly what a member would.
- **Awards** – `/admin/awards` edits editions, categories and nominees, opens and
  closes rounds, enters jury scores, sets the reveal mode and reveals sealed
  results.
- **System health** – run the same checks as `GET /api/health` from the console,
  with queue depth, scheduler heartbeat and recent failed jobs.
- **Webhooks** – filter outbound deliveries by status, event, or endpoint,
  inspect attempt counts and error bodies, and re-queue failed deliveries. Every
  retry is audited.
- **Settings** – grouped runtime settings stored in the `settings` table.

Staff accounts (`/me` → `is_admin`) also get an **Admin console** entry in the web
app sidebar (`public/web/`) plus an *Open admin console* button under *Staff tools*
in the profile panel. Both link to `{base}/admin` and are hidden for regular
members; the console itself still requires a separate admin session login.

Business users linked to an active Mingalarpar partner (`/me` →
`is_mingalarpar_partner`) get a **Partner console** entry in the same sidebar.
It shows today's visits, discount given and member savings against the partner's
limits, then offers *Redeem a card* (paste a member QR, quote the discount over
`POST /api/mingalarpar/partner/quote`, confirm with `POST /api/mingalarpar/partner/redeem`)
and *Redemptions* (recent visits with a void action for mistakes). The entry is
hidden for members and admins without a partner account.

## Mobile & Bills

The **Mobile & Bills** mini app (`public/web/`) tops up Myanmar mobile numbers,
sells data packages and pays internet, electricity and water bills from the
wallet. Providers are seeded by `BillProvidersSeeder` (MPT, ATOM, Ooredoo,
Mytel, MPT Fibre, 5BB, Global Net, YESC, MESC, YCDC Water, MCDC Water).

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/bills` | – | `{currency, wallet, groups, data_packages, saved_accounts, recent_payments}` |
| `GET` | `/api/bills/providers/{id}` | – | `{provider, topup_products, data_products, saved_accounts, wallet}` |
| `POST` | `/api/bills/quotes` | `provider_id`, `account_number`, `product_id?` or `amount?` | `{provider, quote, wallet}` |
| `GET` | `/api/bills/payments` | `before_id?`, `limit?` | `{data, has_more, currency}` |
| `POST` | `/api/bills/payments` | `provider_id`, `account_number`, `product_id?`, `amount?`, `nickname?` | `201 {payment, wallet}` |
| `GET` | `/api/bills/payments/{id}` | – | `{payment}` |
| `GET` | `/api/bills/accounts` | – | `{data: BillAccount[]}` |
| `POST` | `/api/bills/accounts` | `provider_id`, `account_number`, `nickname?` | `201 {account}` |
| `DELETE` | `/api/bills/accounts/{id}` | – | `204` |

Mobile numbers are normalised to `+959…` from `09…`, `959…` or `+959…`.
Utility bills (`internet`, `electricity`, `water`) are quoted by account number
through the biller gateway; at payment time the bill is looked up again and the
client amount is ignored. Each payment writes a `bill_payment` wallet ledger
entry against the `bill_clearing` system account and sends a `bill.paid`
notification (`bills` deep link). Locally `ATUTU_BILLER_DRIVER=mock` derives a
stable bill from `crc32(provider:account)`.

## Conversations and messages

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/conversations` | – | `{data: Conversation[]}` |
| `POST` | `/api/conversations` | `user_id` | Conversation (`201`, or `200` if it already exists) |
| `GET` | `/api/conversations/{id}/messages` | `before_id?`, `after_id?`, `limit?` (1–100) | `{data: Message[], has_more, next_after_id?}` |
| `POST` | `/api/conversations/{id}/messages` | `body`, `client_id?` | Message (`201`; retry with the same `client_id` returns `200`) |
| `POST` | `/api/conversations/{id}/read` | – | `{last_read_message_id, unread_count: 0}` |
| `POST` | `/api/conversations/{id}/delivered` | `message_id?` | `{last_delivered_message_id}` |
| `GET` | `/api/messages/sync` | `after_id?`, `since?`, `limit?` (1–200) | `{messages, has_more, next_after_id, server_time, deleted?, conversations?}` |

```json
// Conversation
{
  "id": 3,
  "type": "direct",
  "peer": { "id": 5, "name": "Aung Aung", "username": "aung", "avatar_url": null, "about": "Hello", "is_verified": false, "last_seen_at": "..." },
  "last_message": { "id": 2, "conversation_id": 3, "body": "Mingalaba", "type": "text", "client_id": "…", "sender": { "...": "User" }, "created_at": "..." },
  "last_message_at": "...",
  "unread_count": 1,
  "updated_at": "..."
}
```

Only participants can read or write a conversation (`403` otherwise). Sending
marks the thread read for the sender; recipients' `unread_count` counts peer
messages after their `last_read_message_id`.

### Offline catch-up

The Flutter client keeps a drift outbox and a global message cursor. On
reconnect it calls `GET /api/messages/sync?after_id=<last id>` (optionally with
`since=<last sync time>`), which returns messages across **every** conversation
in ascending id order, so the client can apply them in one transaction without
paging each thread. Responses include `has_more` and `next_after_id`; keep
calling until `has_more` is false. With `since`, the bundle also includes soft
deleted message ids and conversations whose state changed after that timestamp.

Per-thread pagination also accepts `after_id` (ascending, cannot be combined
with `before_id`). Fetching messages — through either endpoint — silently
advances the caller's `last_delivered_message_id`.

### Delivery and read receipts

`POST /conversations/{id}/delivered` records that the device received messages,
defaulting to the newest message in the thread. Both delivery and read markers
are per-user (`conversation_user.last_delivered_message_id` /
`last_read_message_id`) and are surfaced on the conversation payload:

| Field | Meaning |
| --- | --- |
| `last_delivered_message_id` | Highest message the caller's device acknowledged |
| `peer_last_delivered_message_id` | Direct chats; `null` when the peer hides read receipts |
| `all_delivered_message_id` | Groups; the lowest delivered marker among participants who share receipts |
| `last_read_message_id`, `peer_last_read_message_id`, `all_read_message_id` | Read equivalents |

Receipt events are broadcast only when the caller has `read_receipts` enabled.

## Contacts

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `POST` | `/api/contacts/sync` | `contacts: [{name?, phones: string[]}]` | `{synced, matched, users[]}` |
| `GET` | `/api/contacts` | – | `{data: Contact[]}` |

Sync replaces the caller's address book mirror, normalizes local numbers, and
matches entries to existing Atutu accounts.

## Calls

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `POST` | `/api/conversations/{id}/calls` | `media` (`audio`/`video`)?, `network_type`? | Call (`201`) |
| `GET` | `/api/calls/{id}` | – | Call |
| `POST` | `/api/calls/{id}/accept` | `network_type`? | Call |
| `POST` | `/api/calls/{id}/reject` | – | Call |
| `POST` | `/api/calls/{id}/signal` | `type` (`offer`/`answer`/`ice`/`path`), `payload`, `to_user_id`? | `204` |
| `POST` | `/api/calls/{id}/end` | – | Call |
| `GET` | `/api/calls/ice-credentials` | – | `{ice_servers, ice_transport_policy, expires_at, ttl}` |

Calls work in direct and group chats. A group call is one call row plus a
`call_participants` roster with `invited`/`joined`/`declined`/`left` statuses.
The caller is joined immediately; every other member is invited and can accept
or decline independently. Clients build a full mesh, sending SDP/ICE over
`signal` with `to_user_id` so offers are delivered to a single participant.
Ringing calls expire after 90 seconds, and busy users receive
`409 {code: "busy"}`. When the last invitee declines or only one participant
remains joined, the call ends automatically.

Nothing in this section is enough on its own to make a call connect. A browser
only exposes `getUserMedia` on a secure origin, an https page cannot open a
`ws://` socket, and `GET /api/app/config` advertises a port-less
`wss://<host>` that only works if the web server proxies `/app/` to Reverb.
The proxy, the certificate, a supervised Reverb process and the TURN env keys
are therefore part of the feature — see
[`docs/calls-https-fix.md`](docs/calls-https-fix.md), and run
`scripts/ops/local-dev-tls.sh` plus `scripts/ops/reverb-service.ps1` after any
XAMPP upgrade or host/IP change.

Every call also carries a description of where its media travelled:
`media_path` (`lan` / `same_nat` / `remote` / `unknown`), `path_source`
(`candidates` / `egress` / `device` / `stats`), `over_wifi` and the derived
`is_wifi_call`. `app/Modules/Calls/Support/CallPath.php` builds it from four
sources of evidence — the host candidates inside the SDP, the egress address of
each participant's requests, the last address the platform saw for a callee who
has not acted yet, and what a client reports about its interface and the
candidate pair `getStats()` selected — and no raw address is ever stored, only a
keyed digest of a /24 or /64. A `path` signal updates the label and is not
relayed to the peer. Calls remain unbilled and this never changes how a call
connects; the full rule, precedence and the client contract are in
[`docs/calls-media-path.md`](docs/calls-media-path.md).

### Crossing a network boundary (TURN)

Signalling is only half of a call. Peers behind symmetric NAT — most mobile networks —
need a relay, and a permanent relay password inside a shipped app bundle is a metered
resource anyone with the APK can spend. So `GET /api/v1/calls/ice-credentials` mints a
short-lived pair in the shape coturn accepts under `use-auth-secret`
(`"<unix-expiry>:user-<id>"` plus `base64(HMAC-SHA1(realm_secret, username))`), while
`GET /api/v1/app/config` keeps advertising STUN and a `relay_available` flag but hands an
anonymous reader no credential. A relay configured with only `ATUTU_CALL_TURN_USERNAME` /
`_PASSWORD` still works exactly as before, so existing deployments need no client change.

`app/Modules/Calls/Support/TurnCredentials.php` owns the minting; `ATUTU_CALL_TURN_SECRET`
(or Admin → Settings → Calls → WebRTC relays) switches a deployment to rotating
credentials, and `ATUTU_CALL_TURN_TTL` (60–86400s, default 3600) sets the lifetime.
`scripts/ops/turn-relay.sh` provisions the relay host itself — it has to be a machine with
a public address, since its job is to be reachable from both phones. The runbook, the three
configuration modes and what remains unverified are in
[`docs/calls-relay.md`](docs/calls-relay.md).

The web client is wired to it: `loadCallRelay()` in `public/web/app.js` fetches the pair once per
call before media is requested, `callIceServers()` prefers it over the `app/config` bootstrap, and
`keepCallRelayFresh()` re-mints inside the last two minutes of a credential's life and adds it to
the live peers through `RTCPeerConnection.addIceServer()`. The Flutter client does the same:
`CallConfig.relayAvailable` comes from `relay_available`, `AtutuApi.callRelayCredentials()` fetches
the pair, and `call_controller.dart:_createPeerConnection()` awaits `_relayIce()` before it builds a
peer, falling back to the bootstrap servers when there is no relay or the mint fails.

The ring side of a call is served by `SendPushOnCallStarted`, which now asks FCM for the
`calls` notification channel, a `call-<id>` collapse key so a retry does not stack three
banners, and a `ttl` equal to the ringing timeout so an unanswered call cannot wake a phone
minutes after it ended.

Call recording is built and **switched off**. Atutu calls are peer-to-peer WebRTC with no
SFU, so the server never sees the media: a participant's device captures, and the platform
only ever receives a finished file. That shapes the whole surface —
`POST /api/calls/{call}/recordings` starts a capture, `POST /api/call-recordings/{recording}/stop`
ends it, `POST`/`GET /api/call-recordings/{recording}/file` uploads and reads back the audio,
`DELETE /api/call-recordings/{recording}` removes it, `GET /api/call-recordings/meta` answers
whether the platform has recording at all together with the size and time bounds a capture has
to respect, and `GET /api/call-recordings/owed` lists the captures a device still owes bytes
for — and all eight paths answer under `/api/v1` too.
`app/Modules/Calls/Services/CallRecordingService.php` owns the rules;
`CallRecordingServiceProvider` mounts `routes/call-recordings.php` so the feature needed no
edit to `routes/api.php`.

The consent rule is notice plus a veto, not permission. Anyone joined to the call may start a
recording without asking, everyone on it is told the moment it starts (`call.recording.started`,
named with who pressed the button), and **any** participant may stop it — `stop_reason` keeps
`participant` when someone who did not start it ended it, which is the record of an objection.
Requiring mutual consent instead would hand one person a veto over a colleague's own record of
a conversation they were in. Upload is restricted to the recorder, so nobody can plant a
recording that never happened, and both participants can always read what they were part of.
Retention is `php artisan calls:prune-recordings`, scheduled hourly: it closes captures whose
device never came back and deletes the bytes of anything past its window, but keeps the row as
`expired` — deleting it would erase that a person was recorded. A capture also closes when the
call itself ends, whether a member hung up or `calls:expire-stale` force-ended it: `CallEnded`,
which both paths already dispatch, reaches `CloseLiveRecordingsOnCallEnd`, so neither caller had
to learn recording exists. That close sends the row to `pending`, not `unavailable`, because the
audio is still sitting on the recorder's device and its upload window outlives the call.

Both clients capture, and both obey the same three rules: everyone in the call sees the notice,
anyone may end it, and the bytes are delivered after the call. The web shell
(`public/web/app.js`) mixes the local track and every remote track through one `AudioContext`
into a `MediaRecorder` (`opus` in `.webm`), shows a red pill in the call header, and holds an
undelivered capture in IndexedDB (`atutu-call-captures`) until it can be uploaded. The Flutter
app records on **Android only**: `record` with `AudioSource.voiceCommunication` is the one path
that hands a third-party recorder both sides of a call, iOS cannot, so the control is not offered
there instead of offering a file that is missing half the conversation. A finished capture goes
into the app's documents under `call-recordings/` beside a `queue.json` manifest, so a phone that
dies mid-upload finds its own work again through `/call-recordings/owed`.

Nothing is *enabled* yet. The `recording` block ships in `config/atutu.php` with `enabled` false,
and while it is false every one of the gated endpoints answers `404`, so clients see the surface as
absent rather than forbidden, and `/call-recordings/meta` answers `enabled: false`, which is what
hides the control before a finger finds the `404`. Reading and deleting a file that was already
uploaded are the exception: opting out stops new captures, it does not lock a person out of audio
that already holds their voice. To switch it on, set `ATUTU_CALL_RECORDING=true` — or flip
Admin > Calls, which writes the same key — and run the pending `call_recordings` migration. The
window (`retention_days` 30), the upload grace (`upload_grace_minutes` 60), the size ceiling
(`max_mb` 200) and the private `disk` sit beside it, each with an `ATUTU_CALL_RECORDING_*` default.
Check the law of each territory you operate in before enabling it — a
one-sided notice is what Atutu implements, and some jurisdictions require both sides' consent.

## Devices and install tracking

Every app install gets a stable `install_id` (generated by the client) and an
`uninstall_secret` returned only once. The secret lets the app report an
uninstall after the user has signed out.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `POST` | `/api/devices/install` | `install_id`, `platform` (`android`/`ios`/`web`), `device_name?`, `device_model?`, `manufacturer?`, `os_version?`, `app_version?`, `app_build?`, `locale?`, `timezone?`, `is_tablet?`, `push_token?`, `latitude?`, `longitude?`, `accuracy?` | Device (`201` on first install, `200` on refresh) |
| `POST` | `/api/devices/uninstall` | `install_id`, `uninstall_secret` | `204` (also `204` when the install is unknown) |
| `GET` | `/api/devices` | – | `{data: Device[]}` (active installs for the caller) |
| `POST` | `/api/devices/claim` | `install_id` | Device (with `uninstall_secret`) |
| `POST` | `/api/devices/heartbeat` | `install_id`, `app_version?`, `app_build?`, `os_version?`, `push_token?` | Device |
| `POST` | `/api/devices/events` | `install_id`, `events: [{name, properties?, occurred_at?}]` (max 100) | `{accepted}` |
| `POST` | `/api/devices/locations` | `install_id`, `locations: [{screen?, latitude, longitude, accuracy?, captured_at?}]` (max 50) | `{accepted}` |
| `DELETE` | `/api/devices/{id}` | – | `204` (unlinks the install and clears its push token) |

Install and uninstall are public so a logged-out app can still register. The
`uninstall_secret` is never returned on a plain refresh and never stored in a
readable push row. Anonymous installs cannot steal a push token from a claimed
device owned by another account. Events are stored in `device_events` with the
owning user, IP address and timestamp; future timestamps beyond five minutes are
clamped to now. `install`, `login`, `reinstall`, `app_updated`, `unclaim` and
`uninstall` are recorded automatically, and each one carries a snapshot of the
device profile (platform, model, manufacturer, OS, app version and build,
locale, timezone, tablet flag) as it was at that moment.

An installer may attach `latitude`/`longitude` (and optional `accuracy`) to the
install request to record where the app was first set up. Both coordinates must
arrive together or the request fails validation. The ping is stored in
`device_locations` with `screen` set to `install` — which keeps it out of the
ordinary screen-tracking aggregates — and mirrored into the install event's
properties, so the setup place survives location pruning. On a re-install after
an uninstall the same field records a second `install` ping.

## Payments and wallet

Money is stored as whole integer units of `ATUTU_CURRENCY` (ATT by default).
Card numbers and CVVs are sent to the gateway for tokenization and are never
persisted; only the gateway token, brand, last four digits and expiry are stored.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/payment-methods` | – | `{data: PaymentMethod[]}` |
| `POST` | `/api/payment-methods` | `type` (`card`/`mobile_wallet`/`bank`), card or wallet fields, `is_default?` | PaymentMethod (`201`) |
| `PATCH` | `/api/payment-methods/{id}` | `holder_name?`, `is_default?` | PaymentMethod |
| `DELETE` | `/api/payment-methods/{id}` | – | `204` (method is revoked; a default is promoted) |
| `POST` | `/api/payment-methods/{id}/default` | – | PaymentMethod |
| `GET` | `/api/payments` | – | `{data: Payment[]}` (the caller's payments) |
| `GET` | `/api/wallet` | – | Overview: `balance`, `available_balance`, `withdrawable`, `reserved_balance`, `min_balance`, `pending_*`, totals, `statistics`, `account`, `pin_set`, `recent` |
| `GET` | `/api/wallet/transactions` | `before_id?`, `limit?`, `q?`, `direction?`, `reason?`, `status?`, `from?`, `to?`, `min_amount?`, `max_amount?` | `{data, has_more, balance, currency, totals}` |
| `GET` | `/api/wallet/transactions/{id}` | – | `{transaction, receipt}` (owner only) |
| `GET` | `/api/wallet/transactions/{id}/receipt` | – | `{receipt, wallet}` (owner only) |
| `GET` | `/api/wallet/pending` | – | `{wallet, top_ups, withdrawals}` awaiting review |
| `GET` | `/api/wallet/deposit-options` | – | `{currency, min_amount, max_amount, methods, providers, requires_receipt}` |
| `GET` | `/api/wallet/deposits` | `before_id?`, `limit?`, `status?` | `{data, has_more}` manual deposits |
| `POST` | `/api/wallet/deposits` | `amount`, `provider` or `payment_method_id`, `receipt` (image), `sender_name?`, `sender_phone?`, `transaction_reference?`, `paid_at?` | `202 {wallet, deposit, pending: true}` |
| `GET` | `/api/wallet/deposits/{id}` | – | `{deposit, instructions}` |
| `GET` | `/api/wallet/deposits/{id}/receipt` | – | Uploaded receipt image (owner only) |
| `POST` | `/api/wallet/deposits/{id}/cancel` | – | `{wallet, deposit}` (pending only) |
| `POST` | `/api/wallet/topups` | `amount`, `payment_method_id` | `201 {wallet, payment, transaction}` (card) |
| `GET` | `/api/wallet/withdrawals` | `before_id?`, `limit?`, `status?` | `{data, has_more}` |
| `POST` | `/api/wallet/withdrawals/quote` | `amount`, `payment_method_id` | `{quote}` (fee, net amount, available balance) |
| `POST` | `/api/wallet/withdrawals` | `amount`, `payment_method_id`, `pin?` | `201 {wallet, withdrawal, transaction}` |
| `GET` | `/api/wallet/withdrawals/{id}` | – | WalletWithdrawal (owner only) |
| `POST` | `/api/wallet/withdrawals/{id}/cancel` | – | `{wallet, withdrawal}` (refunds the hold) |
| `GET` | `/api/wallet/pay-code` | – | `{token, payload, expires_at, user, wallet_number}` |
| `POST` | `/api/wallet/pay-code/resolve` | `token` or `code` | `{user, wallet_number}` |
| `POST` | `/api/wallet/qr/resolve` | `payload` (`atutu://pay/…`, a wallet number or username) | `{user, wallet_number, is_self}` |
| `POST` | `/api/wallet/pay` | `token`, `amount`, `note?`, `pin?` | `201 {wallet, transfer, fee}` (QR payment) |
| `GET` | `/api/wallet/pin` | – | `{pin_set, set_at}` |
| `POST` | `/api/wallet/pin` | `pin`, `current_pin?` | Set or change the transaction PIN |
| `DELETE` | `/api/wallet/pin` | `pin` | Remove the transaction PIN |
| `GET` | `/api/wallet/transfers` | `before_id?`, `limit?`, `direction?`, `status?` | `{data, has_more, wallet}` |
| `POST` | `/api/wallet/transfers/resolve` | `recipient` (username, phone or 16-digit wallet number) | `{recipient, wallet_number}` |
| `POST` | `/api/wallet/transfers/instant` | `recipient_id` or `recipient`, `amount`, `note?`, `pin?` | `201 {wallet, transfer, fee}` |
| `POST` | `/api/wallet/transfers` | `recipient_id`, `amount`, `note?`, `conversation_id?`, `pin?` | `201 {transfer, message}` (held in escrow) |
| `GET` | `/api/wallet/transfers/{id}` | – | WalletTransfer (participants only) |
| `POST` | `/api/wallet/transfers/{id}/accept` | – | `{transfer, message}` (sender is notified) |
| `POST` | `/api/wallet/transfers/{id}/return` | – | `{transfer, message}` (returns escrow) |
| `POST` | `/api/conversations/{id}/red-packets` | `total_amount`, `count`, `greeting?`, `type` (`lucky`/`equal`) | `201 {red_packet, message}` |
| `GET` | `/api/red-packets/{id}` | – | RedPacket with claims |
| `POST` | `/api/red-packets/{id}/claim` | – | `{claim, red_packet}` |
| `GET` | `/api/red-packets/{id}/claims` | – | `{data: Claim[]}` |

Card payloads accept `card_number`, `holder_name`, `exp_month`, `exp_year`,
`cvv`; mobile wallets accept `provider` and `wallet_phone`; bank transfers
accept `account_number`. The first method becomes the default automatically.

The gateway abstraction lives in `app/Modules/Payments` (`PaymentGateway`
contract, `MockPaymentGateway`, `PaymentGatewayManager`, `PaymentService`).
`ATUTU_PAYMENT_DRIVER=mock` settles deterministically; pass
`metadata.simulate_failure = true` when charging to exercise declines. Set a
different driver and implement the contract for a live provider.

Hosted checkout providers use a separate `HostedPaymentGateway` contract
because the buyer leaves the app and the result arrives by callback. One
provider is implemented:

- **WavePay (Pay with Wave)** — set `ATUTU_WAVE_ENABLED=true`, the merchant id,
  the HMAC secret and the public callback/return URLs. `POST /api/wallet/topups/wave`
  and `POST /api/orders/{order}/pay` with `provider=wave` return `202` plus a
  `redirect_url`. The wallet/order is **not** credited until
  `POST /api/payments/wave/callback` verifies the HMAC-SHA256 signature, the
  merchant id and the amount; replays are idempotent and a non-
  `PAYMENT_CONFIRMED` status never settles. Wave refunds are not exposed by its
  documented API, so a refund must be handled with Wave support and recorded
  manually.

**Integration status (verified, not assumed).** The implemented channels are:

- card top-ups through the mock gateway (`ATUTU_PAYMENT_DRIVER=mock`), which
  must not be enabled in production unless `ATUTU_ALLOW_MOCK_PAYMENTS=true` is
  set deliberately for a demo;
- WavePay hosted checkout (staging/test host by default) for wallet top-ups and
  Shop orders, once credentials and callback URLs are configured;
- manual bank/mobile-wallet deposits to the accounts in
  `config('atutu.payments.receive_accounts')` (KBZPay and KBZ Bank by default).
  The user uploads a receipt, the deposit stays `pending`, and an administrator
  approves it with `WalletService::approveTopUp()`. Approval credits the wallet
  exactly once inside a locked transaction.

KBZPay direct, AYA Bank, CB Bank and UAB are **not integrated** beyond the
manual receipt flow. No settlement or callback verification exists for them, so
they are deliberately absent from `receive_accounts` and `POST /api/wallet/deposits`
returns 422 for any provider that is not configured.

Wallet top-ups debit the gateway and credit the ledger in one transaction.
Every credit/debit writes a `wallet_transactions` row with `balance_after`,
reason (`topup`, `purchase`, `refund`, `adjustment`, `payout`) and an optional
polymorphic reference. Debits lock the wallet row and reject insufficient
balances; top-ups are clamped to `ATUTU_WALLET_MIN_TOPUP`…
`ATUTU_WALLET_MAX_TOPUP`.

Every wallet also keeps a locked reserve of `ATUTU_WALLET_MIN_BALANCE`
(10,000 A by default). Withdrawals can only take the balance above that
reserve, so a payout request is rejected once it would leave less than the
minimum behind. `GET /api/wallet` reports the reserve as `min_balance` and the
payable amount as `withdrawable`.

Peer transfers move funds into escrow immediately and attach a `transfer`
message to the conversation when `conversation_id` is supplied. The recipient
accepts to settle or returns to refund; `wallet:expire` runs every minute and
returns unaccepted transfers after `ATUTU_WALLET_TRANSFER_EXPIRY_HOURS`.
Status changes are broadcast as `message.updated`. The
`POST /api/wallet/transfers/instant` endpoint settles debit and credit in one
transaction instead of holding funds in escrow.

A transaction PIN is optional. When the user sets one (`POST /api/wallet/pin`,
stored only as a bcrypt hash), every outgoing path — withdrawals, escrow
transfers, instant transfers and QR payments — requires the correct `pin` and
returns 422 `pin` otherwise. Attempts are rate limited. Administrators can
freeze an account (`WalletService::freeze()`); a frozen wallet rejects all
debits and transfers with 422 `wallet` while approved deposits and other credits
continue to arrive. Fees configured through `ATUTU_WALLET_*_FEE_*` are charged
as their own double-entry ledger group to platform revenue, so
`wallet_transactions` remains the single source of truth for every balance.

### Unified settlement

Every successful or failed payment is recorded once in `payment_settlements`
with its module key, module event, the handler that posted the ledger legs, the
commission and any handler details. `PaymentObserver` drives the recording, so
a replayed provider callback or a later refund never posts the same legs twice;
`HostedPaymentService` writes quietly and settles after the handler completes.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/settlements` | The caller's settlements (`module?`, `status?`, `page?`, `limit?`) |
| `GET` | `/api/settlements/{id}` | One settlement with its payment (owner only) |
| `GET` | `/api/admin/settlements` | Admin list with `meta.summary` (`q?`, `module?`, `status?`, `from?`, `to?`) |
| `GET` | `/api/admin/settlements/summary` | Totals and breakdowns by module and status |
| `GET` | `/api/admin/settlements/export` | CSV export (audited) |
| `GET` | `/api/admin/settlements/{id}` | Admin detail |
| `POST` | `/api/admin/settlements/{id}/retry` | Re-run the handler for a failed settlement |
| `GET` | `/api/pointbid/transactions/{id}/settlement` | Settlement for a PointBid private sale |

Settlement emits the module events catalogued under `x-integration-events` in
`docs/openapi.yaml` (`order.settled`, `hire.invoice_settled`,
`pointbid.transaction_settled`, `taxi.ride_settled`, `trade.order_settled`, …)
plus `<module>.refunded` and `<module>.settlement_failed` variants, so webhook
subscribers see the outcome of every payable subject.

AtutuPay QR codes are HMAC-signed and time limited
(`ATUTU_WALLET_PAY_CODE_TTL`); `atutu://pay/<token>` payloads scan directly
into `POST /api/wallet/pay`. Red packets debit the sender up front and refund
unclaimed balances after `ATUTU_WALLET_RED_PACKET_EXPIRY_HOURS`. Sender,
recipient and claimer all receive wallet ledger entries, so balances always
reconcile from `wallet_transactions`.

## Jobs: sharing, referrals and work teams

Job postings can be shared with a personal or team link. The link carries a
26-character token (`job_shares.uuid`); an application that arrives through the
token is attributed to the sharer, and a confirmed hire pays a referral reward
from platform revenue into the wallet ledger (`job_referral_reward`).

| Method | Path | Purpose |
| --- | --- | --- |
| `POST` | `/api/jobs/{job}/share` | Create a share (`channel`, `note`, optional `team_id`) |
| `GET` | `/api/jobs/shares/mine` | Caller's shares with clicks, applications, hires and reward totals |
| `GET` | `/api/job-shares/{token}` | Public deep-link preview; increments the click counter |
| `POST` | `/api/jobs/{job}/apply` | Accepts `share_token` to attribute the application |

Reward rules:

- Paid once per application (`unique(job_application_id, user_id)`), only on the
  transition to `hired`, never for self-referrals or when the employer shared
  their own posting.
- Personal share: the sharer receives `ATUTU_JOB_REFERRAL_REWARD` (5,000 ATT by
  default). Team share where the hired applicant is an active member: the
  applicant receives `ATUTU_JOB_REFERRAL_TEAM_BPS` (40% by default) and the
  sharer the rest.
- `ATUTU_JOB_REFERRAL_MONTHLY_CAP` (50,000 ATT by default) limits total rewards
  per user per calendar month; the sharer is notified when a reward is capped.
  `ATUTU_JOB_REFERRAL_ENABLED=false` disables payouts without disabling shares.
- The reward row and wallet transaction are written in one DB transaction. The
  ledger counterparty is `platform_revenue`, so `sum(wallets.balance)` stays at
  zero. Reversing an un-hire is an admin adjustment (no automatic reversal yet).

### Work teams

A team is a crew with one owner and up to `ATUTU_JOB_TEAM_MAX_MEMBERS` (50 by
default) active members. Members join with the team invite code and can share
jobs into the team feed.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/job-teams` | Discover active crews (`q`, `profession`, `city`, `verified`, `available`, `sort`) |
| `GET` | `/api/job-teams/mine` | Teams the caller belongs to |
| `POST` | `/api/job-teams` | Create a team; the caller becomes owner |
| `POST` | `/api/job-teams/join` | Join with `invite_code` |
| `GET` | `/api/job-teams/{team}` | Team, active members, payout weights and the latest 20 shares |
| `GET` | `/api/job-teams/slug/{slug}` | Public crew profile plus published reviews |
| `PATCH` | `/api/job-teams/{team}` | Owner updates profile, rates, skills, visibility or `is_active` |
| `POST` | `/api/job-teams/{team}/leave` | Member leaves (the owner cannot leave) |
| `PATCH` | `/api/job-teams/{team}/members/{user}` | Owner updates payout `payout_bps` (0–10000), title or visibility |
| `DELETE` | `/api/job-teams/{team}/members/{user}` | Owner removes a member |
| `GET` | `/api/job-teams/{team}/shares` | Team feed (active members only) |
| `GET` | `/api/job-teams/{team}/dashboard` | Crew summary for a member |
| `GET` | `/api/job-teams/{team}/earnings` | Payout audit for one crew |
| `GET` | `/api/job-teams/earnings/mine` | The caller's crew payout shares |
| `GET` | `/api/job-teams/{team}/reviews` | Published crew reviews |
| `GET` | `/api/job-teams/{team}/engagements` | Crew job applications and HireMe bids |
| `POST` | `/api/job-teams/{team}/jobs/{job}/apply` | Apply to a job as one crew |
| `POST` | `/api/job-teams/{team}/hire-requests/{serviceRequest}/bids` | Bid on a HireMe request as one crew |
| `GET` | `/api/engagements/mine` | Crew work visible to the caller |
| `GET` | `/api/engagements/{engagement}` | Engagement detail with earnings |
| `POST` | `/api/engagements/{engagement}/withdraw` | Withdraw a crew application or bid |
| `POST` | `/api/engagements/{engagement}/review` | Employer reviews completed crew work |

The invite code is returned only to active members. Deactivated teams disappear
from discovery and reject new joins; existing members can still read the feed.
Team shares are personal shares with `team_id` set, so the same attribution and
reward rules apply.

A crew engagement snapshots its payout plan in basis points when the
application or bid is created; the lead always takes the remainder so the plan
totals 10000. On settlement the net payout is split into member wallets under
`REASON_TEAM_EARNING` (clearing account `hire_clearing`) and recorded in
`job_team_earnings` (unique on invoice + user). Crew invoices carry `team_id`.
Reviews refresh cached `rating_avg`/`reviews_count`; crews also cache
`completed_engagements` and `total_earnings`. Job applications expose `team`
and `team_engagement` so employers can see the crew behind an applicant.

## Jobs: company pages, Easy Apply, discovery and pipeline (v3)

The Jobs module reads like LinkedIn: postings belong to a followable **company
page**, applying sends the member's **Atutu profile + resume** with screening
answers instead of a blank form, search is **faceted** with a recommended feed
and saved searches, and employers work in an **application pipeline**.

Migrations: `2027_01_16_000001_create_job_company_tables`,
`2027_01_16_000002_create_job_candidate_tables`,
`2027_01_16_000003_create_job_screening_tables`.

### Company pages

`job_companies` is the employer entity behind a posting. `job_postings` keeps
its free-text `company` for display and fills `job_company_id` on publish through
`JobCompanyService::resolve()`: a posting attached to a Mini Apps business reuses
that business's page, then the slug and a case-insensitive name are matched, and
only a genuinely new employer creates a page — so old postings stay intact and
duplicate names never split a company. Branding is a logo and a cover image
(`POST /jobs/companies/{company}/media`, `kind=logo|cover`); logos served to the
member client use temporary URLs (`ATUTU_JOB_COMPANY_URL_TTL`, 6h default).
Followers are `job_company_follows` with a `notify` flag, and a new live posting
notifies them only while `notify` is on and
`ATUTU_JOB_COMPANY_NOTIFY_FOLLOWERS` is true. Pages link to a Mini Apps
`business` when created from one, so a business owner (or any vendor of that
business) manages the page; otherwise the creator manages it. Admins moderate
pages from **Jobs → Companies** (hide/publish, verify badge, audited).

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/jobs/companies` | Search pages (`q`, `industry`, `size`, `following`, `sort=name\|jobs\|followers`) |
| `GET` | `/api/jobs/companies/mine` | Pages the caller manages |
| `GET` | `/api/jobs/companies/{company}` | Page: about, specialties, social proof, locations, similar companies, open postings |
| `PATCH` | `/api/jobs/companies/{company}` | Update page (manager only) |
| `POST` | `/api/jobs/companies/{company}/media` | Upload logo or cover |
| `POST` / `DELETE` | `/api/jobs/companies/{company}/follow` | Follow / unfollow (`notify`) |
| `GET` | `/api/jobs/companies/{company}/followers` | Follower list for the manager |
| `GET` | `/api/jobs/companies/{company}/postings` | Paged postings (`location` filter) with `meta.has_more` |

### Candidate profile and Easy Apply

Every member has one `job_candidate_profile` (headline, location, about, skills,
salary expectations, `open_to_work`, `is_discoverable`) plus
`job_candidate_experiences` and `job_candidate_educations`, and a resume stored
on the private `local` disk (`ATUTU_JOB_RESUME_MAX_KB`, 5 MB default;
`ATUTU_JOB_RESUME_URL_TTL`, 15 min signed URLs). Applying with `easy_apply`
attaches that profile instead of a cover letter; employers see the snapshot only
on the application record. Screening questions live on the posting
(`GET`/`PUT /jobs/{job}/questions`, up to `ATUTU_JOB_MAX_SCREENING_QUESTIONS` =
8; types `text`, `choice`, `yes_no`) and answers are stored per application.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` / `PATCH` | `/api/jobs/profile` | Candidate profile + lists; `PATCH` returns `meta.categories` etc. |
| `GET` / `POST` / `DELETE` | `/api/jobs/profile/resume` | Resume metadata, upload (multipart), remove |
| `POST` / `PATCH` / `DELETE` | `/api/jobs/profile/experiences[/{id}]` | Work history |
| `POST` / `PATCH` / `DELETE` | `/api/jobs/profile/educations[/{id}]` | Education |
| `GET` | `/api/jobs/{job}/questions` | Screening questions + `meta.enabled` |
| `PUT` | `/api/jobs/{job}/questions` | Replace questions (employer) |
| `POST` | `/api/jobs/{job}/apply` | Accepts `answers[{question_id,value}]` and `certificate_ids[]` |
| `GET` | `/api/jobs/candidates` | Recruiter talent search (`q`, `skill`, `location`, `category`, `type`, `workplace`, `has_resume`) — requires at least one posting, never returns resumes |
| `GET` | `/api/jobs/candidates/{member}` | One discoverable profile, resume stripped |

### Discovery, recommendations and saved searches

`GET /jobs/meta` carries the facet vocabulary. `GET /jobs` filters on
`workplace`, `seniority`, `company_id`, `posted` (1/7/14/30 days),
`salary_min`, `easy_apply`, `following` (companies you follow) and
`exclude_applied`. `GET /jobs/recommended` scores a candidate pool
(`ATUTU_JOB_RECOMMEND_POOL` = 120 inside `ATUTU_JOB_RECOMMEND_WINDOW_DAYS` = 30)
by skills, category, workplace, location and salary against the profile,
excludes postings already seen or applied to, and returns a `reason` per card.
Saved searches are `job_saved_searches` storing a `filter_rules` JSON blob, a
`notify` flag and `last_seen_at`; `POST /jobs/searches/{search}/seen` clears the
"new since you looked" counter that `GET /jobs/searches/{search}/results`
reports.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/jobs/meta` | Enumerations, facets and Easy Apply limits in `data` |
| `GET` | `/api/jobs/recommended` | Personalised feed with match reasons |
| `GET` / `POST` | `/api/jobs/searches` | List / save a search (up to `ATUTU_JOB_SAVED_SEARCH_LIMIT` = 20) |
| `PATCH` / `DELETE` | `/api/jobs/searches/{search}` | Rename, toggle alerts, delete |
| `GET` | `/api/jobs/searches/{search}/results` | New matches + `meta.search` |
| `POST` | `/api/jobs/searches/{search}/seen` | Mark results seen |

### Recruiter pipeline

`GET /jobs/{job}/pipeline` renders the board (Applied → Screening → Shortlisted
→ Interviewed → Offer → Hired) plus totals and engagement insights; the same
rows are available as a list. Moving a stage is
`POST /jobs/applications/{application}/stage` with an optional note (written to
the timeline), `PATCH .../annotate` edits tags (`ATUTU_JOB_MAX_TAGS` = 10) and
`POST .../chat` posts a message (note length `ATUTU_JOB_MESSAGE_NOTE_MAX`).
Social proof is on both sides: the company page shows "also working here"
members, and the pipeline reports open-to-work viewers.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/jobs/{job}/pipeline` | Columns, cards, totals, insights |
| `POST` | `/api/jobs/applications/{application}/stage` | Move stage (audited timeline + note) |
| `PATCH` | `/api/jobs/applications/{application}/annotate` | Tags and rating |
| `POST` | `/api/jobs/applications/{application}/chat` | Employer note / message |
| `GET` | `/api/jobs/{job}/insights` | Views, viewers, applicant velocity |

Member web client (`public/web/app.js`) screens: `job-profile`, `job-company`,
`job-pipeline`, `job-search-results` (plus the existing job board, posting,
apply and application screens). Full contracts are in `docs/openapi.yaml`.

## Income universe and universal discovery

Every member can earn through the ecosystem's many marketplaces. The income
universe is one ledger-backed view over all of them: it never invents balances,
it only groups the wallet reasons that already exist. The same endpoints power
the member hub, the high-earner leaderboard, the opt-in public income profile
and the admin console.

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/income/summary` | Lifetime/period income, growth, streams, monthly trend and recent payouts |
| `GET` | `/api/income/leaderboard` | Public high earners (`period`, `category`, `limit`) plus the caller's rank |
| `GET` | `/api/income/opportunities` | Which earning streams the caller can switch on and what each paid in the last 30 days |
| `GET` | `/api/income/profile` | The caller's income profile and the stream catalog |
| `PATCH` | `/api/income/profile` | Update headline, streams, monthly goal, currency, visibility and amount display |
| `GET` | `/api/discover` | One search across every marketplace (`q`, `group`, `types`, `limit`) |
| `GET` | `/api/go/overview` | The on-the-go cockpit: money today, work waiting on the member, doors to earn |

Seven income streams are derived from the ledger (reversal debits are
subtracted so refunded payouts do not inflate income):

| Stream | Ledger reasons |
| --- | --- |
| `work` – Work & HireMe | HireMe settlements |
| `crew` – Crew payouts | Crew settlements and their reversals |
| `business` – Business sales | Shop sales, reseller commissions, trade escrow releases, PointBid private sales |
| `creator` – Creator income | Royalties, music royalties/tips, course earnings |
| `services` – Services & gigs | Stays, tickets, dining, cinema, tours, wellness, taxi and found-and-lost rewards |
| `rewards` – Rewards & referrals | Job referral rewards |
| `investment` – Savings & interest | Savings interest |

`GET /api/income/summary` returns `{currency, balance, profile, totals,
categories, monthly, recent}`. `totals` carries `lifetime`, `this_month`,
`last_month`, `last_30_days`, `trailing_12_months`, `growth_bps`,
`income_sources`, `payouts`, `monthly_goal`, `goal_progress_bps` and `tier`;
`categories` is the per-stream breakdown with share in basis points;
`monthly` is the trailing six-month history.

Tiers come from `config/atutu.economy.tiers` (trailing-12-month net income):
`starter` 0, `earner` 100,000, `professional` 500,000, `high` 2,000,000,
`elite` 10,000,000 ATT. Labels, thresholds and ordering are configurable.

### Income profiles and privacy

`income_profiles` is opt-in. A profile is visible to others only when
`is_public` is true, and leaderboard amounts are shown only when
`show_amounts` is true (the member always sees their own amount). Private
profiles never appear on the leaderboard, but a member still sees their own
rank. Public names fall back from display name to `@username` (or business
name in search), never to the member's phone number. Admins can flip both
switches from the economy console; each change is audited. `PATCH /api/income/profile` validates the stream keys against the
catalog, rejects negative goals and unknown currencies.

### Universal discovery

`GET /api/discover` searches twelve ecosystem types in one request and returns
them grouped, plus a catalog of the groups for building filter chips. An empty
`q` returns the catalog only, which the PWA preloads for its idle suggestions.

| Group | Types |
| --- | --- |
| `work` – Work & people | `job`, `crew`, `professional` |
| `business` – Business & shopping | `business`, `product`, `listing` |
| `learn` – Learning | `course` |
| `places` – Places & experiences | `event`, `stay`, `tour`, `wellness` |
| `creator` – Creators | `artist` |

`types` accepts a comma-separated list and wins over `group`; unknown types are
ignored and fall back to every type. `limit` is 1–10 per type
(`ATUTU_DISCOVER_LIMIT`, 5 by default). Every type respects its own module's
visibility rules (published jobs, approved professionals, active businesses,
visible products/listings, published courses, upcoming events, and so on), so
search never exposes drafts or hidden rows.

Configuration: `ATUTU_ECONOMY_CURRENCY` (defaults to `ATUTU_CURRENCY` or ATT),
`ATUTU_INCOME_LEADERBOARD_LIMIT` (20) and `ATUTU_DISCOVER_LIMIT` (5). The admin
console lives at `/admin/economy` with profile moderation and CSV exports for
profiles and per-stream earnings. In the PWA the hub is the `income` mini app,
with screens for the leaderboard and public profile plus the global
"Search everything" entry on home and the empty search state.

### On the Go cockpit

Earning on a phone is not one app at a time — a member may have a shop order to
pack, a hire job to reach, an offer to answer and a payout to approve before
lunch. `GET /api/go/overview` (the `go` mini app, screen `go`) gathers that into
one call instead of making the client poll five modules. It reads, it never
writes: every number comes from the wallet ledger and every action links to the
screen that already handles it.

| Block | Where it comes from | What it holds |
| --- | --- | --- |
| `roles` | `GoService::roles()` | seller / professional / employer / trader / courier hats, each from the row that grants it |
| `money` | `IncomeService::categoryTotals()` + wallet | today, this month, pending payout and withdrawals waiting on admin |
| `actions` | HireMe, Shop, Delivery, Marketplace, Jobs | work waiting on the member, priority first, with `screen` and `params` to open it |
| `quick` | the member's missing hats | doors that set up an earning app (sell, sell for a cut, offer a service, post work, cash out) |
| `streams` | `IncomeService::opportunities()` | the same seven ways to earn the income hub shows |

The tile line uses the two light queries `queue()` (rows waiting now, shown as a
count badge) and `monthEarned()` (this month's net), so a launcher render never
runs the whole aggregate. A member with nothing on holds no empty dashboard:
`actions` is empty and `quick` and `streams` carry the doors instead.

## Shop

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/shop/categories` | – | `{data: Category[]}` |
| `GET` | `/api/shop/products` | `category?` (id or slug), `vendor?` (id or slug), `q?`, `type?`, `sort?`, `in_stock?`, `price_min?`, `price_max?`, `brand?`, `rating_min?`, `condition?`, `featured?`, `on_sale?`, `before_id?`, `page?`, `limit?` | `{data: Product[], has_more}` |
| `GET` | `/api/shop/products/{id}` | – | Product |
| `GET` | `/api/shop/vendors/{vendor}` | – | Public shop profile plus up to 50 active products |
| `GET` | `/api/shop/cart` | – | Cart with line totals |
| `POST` | `/api/shop/cart` | `product_id`, `quantity?` | Cart line (`201`) |
| `PATCH` | `/api/shop/cart/{item}` | `quantity` | Cart line |
| `DELETE` | `/api/shop/cart/{item}` | – | `204` |
| `DELETE` | `/api/shop/cart` | – | `204` (clears the cart) |
| `GET` | `/api/orders` | – | `{data: Order[]}` (latest 50) |
| `POST` | `/api/orders` | `shipping_address{name,phone,address,city}`, `use_wallet?`, `payment_method_id?`, `note?`, `coupon_code?`, `points_redeemed?` | Order (`201`, plus `payment` when charged) |
| `GET` | `/api/orders/{id}` | – | Order with items and events |
| `POST` | `/api/orders/{id}/cancel` | – | Order (stock released, wallet refunded when paid) |
| `POST` | `/api/orders/{id}/pay` | `use_wallet?`, `payment_method_id?` | Order plus `payment` |

Checkout locks cart lines and products, verifies stock, decrements inventory,
clears the cart and records an order event. Cart quantities are capped by stock
and `ATUTU_SHOP_MAX_QUANTITY`. Orders can be cancelled while pending or
processing; cancellation restores stock and refunds wallet-funded orders. Orders
and cart lines are private to their owner.

### Catalog experience

The member Shop now has a home, wishlist, saved searches, advanced filters,
gallery/variant product pages and moderated reviews. Prices shown are the prices
the server charges: `effective_price` and `on_sale` come from the product (or
selected variant) sale rule, and the list price is returned separately for the
strikethrough. Full details live in `docs/shop/SHOP_API.md`; highlights:

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/shop/home` | Categories, featured, new arrivals, best sellers, on sale, top vendors, recently viewed |
| `GET` | `/api/shop/products/suggestions?q=` | Type-ahead products and categories |
| `GET` | `/api/shop/brands` | Brands with product counts |
| `GET` | `/api/shop/recently-viewed` | One row per product, recorded by the detail endpoint |
| `GET/POST/DELETE` | `/api/shop/wishlist` | Saved products (variant-aware), `DELETE /{product}` removes one line, `POST /{product}/move-to-cart` moves it into the cart |
| `GET/POST` | `/api/shop/products/{id}/reviews` | Verified buyers only; new reviews may wait for moderation |
| `GET` | `/api/shop/my-reviews` | Caller's reviews plus moderation summary |
| `POST/DELETE` | `/api/shop/reviews/{review}/helpful`, `/report` | Helpful votes and abuse reports |

Unpaid orders keep stock reserved for `ATUTU_SHOP_PAYMENT_WINDOW_MINUTES`
(default 60). `shop:release-abandoned-orders` runs every five minutes, cancels
expired orders and releases the stock once; paying an expired order is refused.
Order creation and payment accept an `Idempotency-Key`, so a retried tap cannot
create a second order or charge twice. Products with variants must be ordered
with `product_variant_id`; the variant's price and stock are used and the
variant name is snapshotted on the order line. Sellers manage variants and
gallery images at `POST/PATCH/DELETE /api/vendor/products/{id}/variants` and
`POST/DELETE /api/vendor/products/{id}/images`. Admins manage the same catalogue
at `/admin/shop/products`; the editor's Media panel takes either an Image URL or
a direct photo upload — an upload wins over the URL and replaces the stored
file (`ProductImageStorage` on `ATUTU_SHOP_IMAGE_DISK`).

### Vendor marketplace

Any signed-in user can open a shop instantly and sell alongside the platform
catalog.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/vendor` | – | Own shop plus stats, or `{data: null}` |
| `POST` | `/api/vendor` | `name`, `description?`, `logo_url?`, `phone?`, `address?`, `city?`, `payout_method?`, `payout_account_name?`, `payout_account_number?` | Shop (`201`, `409` when one already exists) |
| `PATCH` | `/api/vendor` | same as create (omitted fields are left untouched) | Shop |
| `POST` | `/api/vendor/logo` | multipart `logo` (jpg/png/webp, ≤2 MB) | Shop with the new `logo_url` |
| `DELETE` | `/api/vendor/logo` | – | Shop with `logo_url: null` |
| `GET` | `/api/vendor/products` | `before_id?`, `limit?` | `{data: Product[], has_more}` (own products) |
| `POST` | `/api/vendor/products` | `name`, `price`, `stock_quantity`, `shop_category_id?`, `description?`, `sku?`, `currency?`, `image_url?`, `is_active?` | Product (`201`) |
| `PATCH` | `/api/vendor/products/{id}` | same as create | Product |
| `DELETE` | `/api/vendor/products/{id}` | – | `204` (soft delete) |
| `GET` | `/api/vendor/orders` | `before_id?`, `limit?` | `{data: Order[], has_more}` scoped to the seller's lines |
| `GET` | `/api/vendor/orders/{id}` | – | Order with only the seller's lines and their payout status |

Sellers are active immediately; admins can suspend a shop, which hides its
products from the catalog, search, cart and checkout until reactivated. The
shop profile exposes `address`, `city` and `phone` publicly through
`/api/shop/vendors/{vendor}` and `/api/businesses/{business}/shop`; payout
account details are returned only to the owning seller and admins, and
switching the payout method to `wallet` clears any provider account details.
The platform fee defaults to 10% of each line and is configurable by admins at
**Settings → Shop** (`ATUTU_PLATFORM_FEE_PERCENT` is the environment fallback).
The rate is snapshotted on the order item as `commission_amount`, with
`vendor_amount` credited to the seller's ATUTU wallet when the order is paid;
the commission itself is moved from shop clearing into platform revenue in the
double-entry ledger. Cancelling a paid order debits the payout and reverses the
platform fee so the ledger always mirrors the order. Individual shops can carry
an explicit fee override; clearing it makes the shop follow the platform
default. Admin screens for shops, fee overrides and suspension live at
`/admin/shop/vendors`.

### Reselling

A reseller is a member who shares somebody else's product and keeps a cut of the
sale their link brings. The cut is taken out of `vendor_amount` — after the
platform fee, before the shop is credited — so the buyer's total never moves and
Atutu never pays a commission out of its own revenue.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/reseller/overview` | – | Wallet currency, monthly cap, totals, `held_count`/`held_amount`, my links and recent commissions |
| `GET` | `/api/reseller/catalogue` | `q?`, `limit?` | Approved programmes with the cut, what one sale pays, clicks, sales, reseller count and my own link |
| `POST` | `/api/reseller/programs/{program}/join` | `channel?` (`link`, `telegram`, `facebook`, `viber`, `whatsapp`, `other`) | My link (`201`), reused when I already have one |
| `GET` | `/api/reseller/links/{token}` | – | Public preview: product, shop, pitch, cut — counts one click, `404` once the programme closes |
| `POST` | `/api/reseller/links/{link}` | `resume?` | My link, paused or resumed |
| `GET` | `/api/vendor/reseller` | – | Rate bands and my programmes with what each has paid out |
| `POST` | `/api/vendor/reseller` | `product_id`, `commission_bps`, `pitch?` | Programme (`201`, `422` outside the band) |
| `PATCH` | `/api/vendor/reseller/{program}` | `commission_bps?`, `pitch?` | Programme — a new rate reopens review and tells the members already selling it |
| `POST` | `/api/vendor/reseller/{program}/close` · `/reopen` | – | Programme |

Checkout accepts `reseller_token`; the resolved link is stored on the order item
so settlement, refund and the retry command all pay or reverse the same earning
once (unique on `order_item_id` + `user_id`). A member cannot earn on their own
shop, and buying through your own link earns nothing. Commission rates stay
inside `ATUTU_RESELLER_MIN_BPS`–`ATUTU_RESELLER_MAX_BPS`; `require_approval`
(default on) puts a new programme in the admin queue before resellers can pick
it up. A commission that would push a member past `ATUTU_RESELLER_MONTHLY_CAP`
waits as `pending` with a note instead of paying itself, and `/admin/approvals`
(→ **Held commissions**) releases or declines it; **Reseller programmes** is the
same page's review queue. Releases are audited and stamped `released_by`.
Share links come from `ATUTU_RESELLER_SHARE_URL`, which defaults to
`{app_url}/web/?resell={token}` — the PWA stores the token before sign-in and
sends it with the next checkout. Commissions credit the wallet as
`reseller_earning` (reversed as `reseller_reversal`), so they land in the
`business` income stream, and the `resell` mini app carries the shelf, the
catalogue, the commissions and the shop-side programme screen.

## Business accounts

Sellers can subscribe their shop to a business plan paid from the Atutu wallet.
Plans grant product limits, monthly broadcast quotas, a verified badge, analytics
and extra channel slots; add-ons stack on top. Without a plan the free tier
applies (`ATUTU_BUSINESS_FREE_*`). Charges post to the ledger as
`business_account` / `business_addon`, and each charge also creates a
`Payment` row so the seller can list receipts.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/business/plans` | – | Active plans |
| `GET` | `/api/business/addons` | – | Active add-ons |
| `GET` | `/api/business/account` | – | Vendor, current plan, history, add-ons, entitlements and usage |
| `POST` | `/api/business/account/subscribe` | `business_plan_id`, `auto_renew?` | Subscription (`201`); switching plans credits unused time |
| `PATCH` | `/api/business/account/auto-renew` | `auto_renew` | Subscription |
| `POST` | `/api/business/account/renew` | `business_plan_id?` | Subscription extended from its current end date |
| `POST` | `/api/business/account/cancel` | – | Subscription with cancellation scheduled |
| `POST` | `/api/business/account/addons` | `business_addon_id` | Add-on purchase (`201`) |
| `GET` | `/api/business/payments` | `before_id?`, `limit?` | Plan and add-on receipts (newest first) |
| `GET` | `/api/business/broadcasts` | `status?`, `like?` | Broadcasts, quota usage and audience segments |
| `POST` | `/api/business/broadcasts` | `title`, `body`, `audience?`, `scheduled_for?`, `draft?`, `filters?` | Draft, scheduled or sent broadcast (`201`) |
| `PATCH` | `/api/business/broadcasts/{id}` | `title?`, `body?`, `audience?`, `scheduled_for?`, `send_now?` | Edited draft/scheduled broadcast |
| `POST` | `/api/business/broadcasts/{id}/send` | – | Broadcast sent now |
| `POST` | `/api/business/broadcasts/{id}/cancel` | – | Cancelled draft/scheduled broadcast |
| `GET` | `/api/business/analytics` | `days?` (7/30/90), `from?`, `to?` | Totals, daily series, repeat customers, top products/customers |
| `GET` | `/api/business/analytics/export` | same as analytics | CSV download |

Switching to another plan cancels the current row and credits the unused value
of already-paid time to the wallet (`business_proration`). With auto-renew on,
`business-accounts:renew` (hourly) charges the wallet shortly before expiry and
extends the plan; failed debits are retried, and after
`ATUTU_BUSINESS_MAX_RENEWAL_FAILURES` attempts auto-renew switches itself off.
`business-accounts:remind` (daily) sends 7/3/1-day expiry notices once per stage,
and `business-accounts:expire` (hourly) lapses overdue plans/add-ons, removes
the verified badge and notifies the seller.

Broadcast audiences are `customers`, `recent_buyers` (last
`ATUTU_BUSINESS_BROADCAST_RECENT_DAYS` days) and `top_buyers` (last
`ATUTU_BUSINESS_BROADCAST_TOP_BUYERS` customers by spend). Monthly quota counts
sent broadcasts plus pending scheduled ones; drafts and cancelled broadcasts do
not consume it. `business-broadcasts:dispatch` (every minute) sends due
scheduled broadcasts. Recipients receive a `business.broadcast` notification.

Admin JSON endpoints live under `/api/v1/admin/business` (plan and add-on CRUD,
subscription list with lifecycle actions, metrics and CSV export). The web
console at `/admin/business` mirrors them with tabbed sections for overview
(revenue and plan-mix charts, expiry queue), plans, add-ons, add-on purchases,
subscribers (search plus extend/cancel/resume controls) and broadcast activity.

## Advertising

Advertisers buy a prepaid campaign for the 300×30 Mini Apps slot. The budget is
debited from the wallet when the campaign is created and every impression is
charged from that balance at the campaign CPM; any unspent budget is refunded
when the campaign ends, is cancelled, or is rejected. The member web app renders
the served banner on the Mini Apps home and as a compact sponsored card in the
sidebar directly above the *Mini apps* entry; when no campaign is deliverable the
card falls back to an *Advertise* call-to-action that opens the in-app advertiser
flow.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/ads/options` | – | Slot, size, CPM table, budgets, targeting options |
| `GET` | `/api/ads/quote` | `budget`, `audience`, `location?` | Estimated impressions and reach |
| `GET` | `/api/ads/mine` | – | The caller's campaigns with delivery stats |
| `GET` | `/api/ads/serve` | `slot?` | One targeted campaign; counts the impression |
| `POST` | `/api/ads` | `headline`, `link_url`, `target_audience`, `budget`, `duration_days`, `image?` | Campaign (`201`) |
| `GET` | `/api/ads/{ad}` | – | One of the caller's campaigns |
| `POST` | `/api/ads/{ad}/pause` | – | Paused campaign |
| `POST` | `/api/ads/{ad}/resume` | – | Active campaign, end date extended by the paused time |
| `POST` | `/api/ads/{ad}/cancel` | – | Cancelled campaign, unspent budget refunded |
| `POST` | `/api/ads/{ad}/click` | – | Records a click for an ad served to the caller |
| `GET` | `/api/ads/{ad}/stats` | `days?` | Daily impressions, reach, clicks and spend series |

Campaigns move through `pending`, `active`, `paused`, `completed`, `cancelled`
and `rejected`. With `ATUTU_ADS_REQUIRE_REVIEW=true` (off by default) new
campaigns start as `pending` until an admin approves or rejects them; otherwise
they go live immediately. The budget is reserved on the wallet in both cases.
Advertisers may hold at most `ATUTU_ADS_MAX_ACTIVE=3` open campaigns (pending,
active or paused).

Impressions are capped per viewer every 30 minutes
(`ATUTU_ADS_FREQUENCY_CAP_MINUTES`), reach counts unique viewers, and spend is
accrued per impression in `ad_daily_metrics`, which also feeds the admin charts
and CSV export. Delivery skips banned and deactivated advertisers. Admins review
and moderate campaigns under `/admin/ads`; every lifecycle change is audited.

## Donations

Donations debit the Atutu wallet through the double-entry ledger
(`donation` → donations system account), award loyalty spend points and issue a
receipt reference. Refunds return the money to the donor wallet
(`donation_refund`), reverse the awarded points and mark the donation
`refunded`, so campaign totals always reflect completed gifts only.

Campaign browsing (list, detail, updates and leaderboard) is public and needs no
bearer token; donating, receipts and recurring plans require authentication.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/v1/donation-campaigns` | `q?`, `category?`, `featured?`, `sort?`, `before_id?`, `limit?` | Visible campaigns with raised amount, donor count and progress |
| `GET` | `/api/v1/donation-campaigns/{campaign}` | – | Campaign, recent named donors and updates |
| `GET` | `/api/v1/donation-campaigns/{campaign}/updates` | `before_id?`, `limit?` | Published campaign updates |
| `GET` | `/api/v1/donation-campaigns/{campaign}/leaderboard` | `limit?` | Top named donors (anonymous and refunded excluded) |
| `GET` | `/api/v1/donations` | `status?`, `before_id?`, `limit?` | The caller's donation receipts |
| `GET` | `/api/v1/donations/{donation}` | – | One receipt (owner only) |
| `POST` | `/api/v1/donations` | `donation_campaign_id`, `amount`, `message?`, `anonymous?` | Donation, campaign totals and wallet (`201`) |
| `GET` | `/api/v1/donation-recurring` | `status?`, `before_id?`, `limit?` | The caller's recurring plans |
| `POST` | `/api/v1/donation-recurring` | `donation_campaign_id`, `amount`, `frequency`, `message?`, `anonymous?` | Plan (`201`) |
| `PATCH` | `/api/v1/donation-recurring/{plan}` | `amount?`, `message?`, `anonymous?` | Updated plan |
| `POST` | `/api/v1/donation-recurring/{plan}/pause` | – | Paused plan |
| `POST` | `/api/v1/donation-recurring/{plan}/resume` | – | Active plan with a fresh schedule |
| `POST` | `/api/v1/donation-recurring/{plan}/cancel` | – | Cancelled plan |

Campaigns move through `active`, `paused`, `closed` and `ended`. Paused, closed
and past-end campaigns disappear from the public listing and reject new
donations; recurring plans attached to a campaign that stops accepting
donations are paused on the next scheduler run. A plan pauses by itself after
`ATUTU_DONATION_RECURRING_MAX_FAILURES` failed debits (for example an empty
wallet) and donors receive `donation.recurring_failed` or
`donation.recurring_paused` notifications.

`php artisan donations:process-recurring` processes due plans and is scheduled
every fifteen minutes with `withoutOverlapping()`. Each successful run advances
`next_run_at` through missed periods without creating duplicate charges.

Admin JSON endpoints live under `/api/v1/admin/donations` (campaign CRUD,
lifecycle actions, updates, metrics, recurring list, CSV export and refunds).
The web console at `/admin/donations` provides the same controls with campaign
charts, donation search, receipt-level refunds and recurring pause/resume/cancel.

## Lost and found

Lost and found posts move reward money end to end through the wallet ledger and
award loyalty points to the finder. Every reward is escrowed before it is
promised, so a confirmed handover always pays.

- **Lost post** (`type=lost`): the owner escrows the reward when publishing.
  A finder claims the item; the owner accepts, hands over the item, then enters
  the one-time handover code the finder reads out to release the reward.
- **Found post** (`type=found`): the finder publishes the item. The owner claims
  it and can offer a reward, which is escrowed from the owner when the finder
  accepts. The owner confirms the handover with the code.
- **Found money**: every movement uses `found_lost_reward_escrow`,
  `found_lost_reward_paid` or `found_lost_reward_refund` against the
  `found_lost_clearing` system account, keeping the double-entry ledger balanced.
- **Points**: the finder earns `ATUTU_LOST_FOUND_POINTS_FINDER` plus
  `floor(reward / 1000) × ATUTU_LOST_FOUND_POINTS_PER_1000` points when the
  handover completes, awarded once per claim through the loyalty source
  `found_lost_return`.
- **Safety valves**: rewards refund automatically when a post is cancelled,
  expires, or a handover is not confirmed within
  `ATUTU_LOST_FOUND_HANDOVER_DAYS`. Either side can open a dispute; support can
  release or refund under `/api/v1/admin/lost-found`.
- **Members** use the Lost & Found mini app in the PWA to browse and filter
  posts, search near their location, publish lost or found reports with a photo,
  edit while open, claim an item, review claims on their own posts, and run the
  handover (accept, reject, withdraw, cancel, confirm with the one-time code or
  open a dispute). Wallet summaries appear alongside my-posts and claim screens.
- **Admin console**: `/admin/lost-found` lists posts and claims with status,
  type, claim-status and text filters, per-post and per-claim detail pages
  (including dispute notes, reward escrow state and handover code), force cancel
  with refund, and release/refund resolution for accepted or disputed claims.
  Every `lost_found.*` notification carries `post_id`/`claim_id` so taps deep-link
  to the matching member screen.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/v1/lost-found/meta` | – | Currency, reward range, limits, point rules |
| `GET` | `/api/v1/lost-found` | `type?`, `category?`, `status?`, `q?`, `reward_only?`, `claimed?`, `latitude?`, `longitude?`, `radius_km?`, `before_id?`, `limit?` | Browse posts, nearest first when coordinates are given |
| `POST` | `/api/v1/lost-found` | `type`, `title`, `description`, `location_label`, `category?`, `reward_amount?`, `contact_note?`, `photo?` | Post and wallet (`201`) |
| `GET` | `/api/v1/lost-found/mine` | `status?`, `type?`, `category?`, `q?`, `before_id?`, `limit?` | The caller's posts and wallet |
| `GET` | `/api/v1/lost-found/{post}` | – | Post detail with viewer flags |
| `PATCH` | `/api/v1/lost-found/{post}` | Any post field, `reward_amount?`, `photo?`, `remove_photo?` | Updated post and wallet |
| `POST` | `/api/v1/lost-found/{post}/cancel` | – | Cancelled post, refund and wallet |
| `GET` | `/api/v1/lost-found/{post}/claims` | `status?`, `before_id?`, `limit?` | Claims received on the caller's post |
| `POST` | `/api/v1/lost-found/{post}/claims` | `message`, `proof_note?`, `contact_phone?`, `reward_amount?` | Claim (`201`) |
| `GET` | `/api/v1/lost-found/claims` | `role?`, `status?`, `before_id?`, `limit?` | Claims sent or received |
| `GET` | `/api/v1/lost-found/claims/{claim}` | – | Claim detail with handover code for the receiver |
| `POST` | `/api/v1/lost-found/claims/{claim}/accept` | – | Accepted claim and wallet |
| `POST` | `/api/v1/lost-found/claims/{claim}/reject` | `reason?` | Declined claim |
| `POST` | `/api/v1/lost-found/claims/{claim}/withdraw` | – | Withdrawn claim |
| `POST` | `/api/v1/lost-found/claims/{claim}/cancel` | – | Cancelled handover, refund and wallet |
| `POST` | `/api/v1/lost-found/claims/{claim}/confirm` | `handover_code` | Completed claim, payout and wallet |
| `POST` | `/api/v1/lost-found/claims/{claim}/dispute` | `reason` | Disputed claim, admins notified |

Admin endpoints live under `/api/v1/admin/lost-found` (post and claim
moderation, held-reward metrics, force cancel and release/refund resolution).
The web console mirrors them at `/admin/lost-found`.
`php artisan lost-found:expire` runs every ten minutes with
`withoutOverlapping()` and refunds every expired post and unconfirmed handover.

## Trade (v2 design)

The existing spot board (`/api/trades`) remains live. The full
B2C/B2B/G2B/G2G trade platform — organization KYB, tiered catalog, RFQ and
quotations, Trade Assurance escrow, contracts, logistics, disputes, government
tenders and G2G framework agreements — is specified in
[docs/trade](docs/trade/README.md). It is design-only: no `/api/v1/trade`
routes, migration or runtime services exist yet. The schema in
[docs/trade/01-schema.sql](docs/trade/01-schema.sql) has been syntax-checked
against local MariaDB in a throwaway database.

## PointBid private sales

Private-mode marketplace listings can run an ascending auction alongside the
existing sealed offers. Auctions encrypt the reserve price, enforce a minimum
increment, extend on late bids (anti-snipe) and close into the same
dual-confirmation private transaction as a selected sealed offer. Every settled
result — auction or price prediction — feeds one idempotent gamification ledger
of wins, losses and streaks.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/pointbid/auctions` | – | `{data: Auction[]}` (`listing_id?`, `status?`, `mine=selling\|bidding?`) |
| `GET` | `/api/pointbid/listings/{listing}/auctions` | – | `{data: Auction[]}` |
| `POST` | `/api/pointbid/listings/{listing}/auctions` | `starting_bid`, `ends_at`, `min_increment?`, `reserve_price?`, `starts_at?` | `{data: Auction}` (seller only, private listings) |
| `GET` | `/api/pointbid/auctions/{auction}` | – | `{data: Auction}` with recent bids |
| `GET` | `/api/pointbid/auctions/{auction}/bids` | – | `{data: Bid[]}` |
| `POST` | `/api/pointbid/auctions/{auction}/bids` | `amount` | `{data: Bid}`; 422 below the increment |
| `POST` | `/api/pointbid/auctions/{auction}/cancel` | – | Seller before any bid, or an administrator |
| `GET` | `/api/pointbid/gamification` | – | `{data: {stats, rank, recent_events}}` |
| `GET` | `/api/pointbid/gamification/leaderboard` | – | `{data: Player[], meta: {me, limit}}` |

The admin JSON sits under `/api/admin/pointbid` (`summary`, `auctions`,
`transactions`, `predictions`, `gamification`, `audit`) and the Blade console at
`/admin/pointbid` mirrors auctions, private deals and the leaderboard.
`php artisan pointbid:expire` (scheduled every minute) closes due auctions
before expiring confirmations and settling predictions. Outbound webhooks and
pushes cover `pointbid.auction_outbid`, `pointbid.auction_won`,
`pointbid.auction_closed`, `pointbid.auction_cancelled` and
`pointbid.auction_voided`; pushes deep-link to the `pointbid` screen.

## Coupons, discounts, membership and loyalty

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/shop/coupons?status=&with_cart=1` | – | `{data: Coupon[], meta: {status, counts, cart_checked}}`; the default `available` status only returns redeemable codes |
| `POST` | `/api/shop/coupons/validate` | `coupon_code`, `points_redeemed?`, `fulfillment_type?` | `{data: {valid, reason, message, discount, total, coupon}}`; always `200`, with reason codes such as `min_spend` or `members_only` |
| `GET` | `/api/shop/coupons/best` | `fulfillment_type?` | `{data: {coupon, discount, total}}` for the code that saves the most on the current cart, or `null` |
| `GET` | `/api/shop/discounts` | – | `{data: Discount[]}` active automatic discounts |
| `GET` | `/api/vendor/coupons` | – | Seller's own coupons with redemption counts and savings |
| `POST` | `/api/vendor/coupons` | code, name, type, value, per-user and usage limits | Seller coupon (`201`); issuer and vendor scope are forced |
| `PUT/DELETE` | `/api/vendor/coupons/{coupon}` | – | Update or delete an owned coupon; coupons with redemptions cannot be deleted |
| `POST` | `/api/vendor/coupons/{coupon}/toggle` | – | Pause or reactivate an owned coupon |
| `POST` | `/api/shop/checkout/quote` | `coupon_code?`, `points_redeemed?` | Priced cart with the full discount breakdown |
| `GET` | `/api/membership/plans` | – | `{data: MembershipPlan[]}` |
| `GET` | `/api/membership` | – | `{subscription, loyalty}` |
| `POST` | `/api/membership/subscribe` | `membership_plan_id`, `billing_cycle?`, `use_wallet?`, `auto_renew?` | Subscription (`201`, paid from the wallet) |
| `POST` | `/api/membership/cancel` | – | Subscription with cancellation scheduled |
| `POST` | `/api/membership/auto-renew` | `auto_renew` (bool) | Subscription with auto-renew switched on/off |
| `GET` | `/api/loyalty` | – | Balance, lifetime points and recent ledger (alias of `/api/rewards`) |
| `GET` | `/api/rewards` | – | Balance, tier progress, earning rules per service and recent ledger |
| `GET` | `/api/rewards/history` | `before_id?`, `limit?`, `reason?` | Paginated point activity |

Checkout prices the cart in a fixed order: automatic discounts (by `priority`,
allocated proportionally and capped at each line's value), the member
percentage, the coupon, redeemed points, then shipping. The quote exposes
`discount_total`, `membership_discount`, `coupon_discount`, `points_redeemed`,
`points_discount`, `points_earned`, `free_shipping` and per-line `discount` /
`payable` values; orders snapshot the same fields plus `discount_details`.

Coupons support percent or fixed amounts, minimum spend, a maximum discount,
total and per-user usage limits, date windows and catalog scope (`all`,
`category`, `product`, `vendor`). Each coupon also records an issuer
(`platform` or `vendor`) and creator: platform codes are managed by staff in
`/admin`, while sellers manage their own codes through `/api/vendor/coupons`
and the codes are always scoped to their catalog. Coupon rules are centralised
in `CouponService` and `CouponException`, so quotes, wallet listings and the
validate endpoint all return the same reason codes (`min_spend`,
`not_applicable`, `members_only`, `usage_limit`, `user_limit`, `expired`,
`not_started`, `inactive`, `seller_unavailable`).

The customer wallet (`GET /api/shop/coupons?status=all`) groups coupons into
available, used, upcoming, expired and paused buckets, reports remaining uses
and per-user usage, and can annotate cart eligibility with `with_cart=1`.
Checkout re-locks the coupon row, re-checks the per-user limit and increments
`used_count` atomically inside the order transaction; cancellations restore the
counter. Coupons with redemption history are paused instead of deleted, both in
the admin panel (where staff can also duplicate or bulk activate/pause codes)
and for sellers. Redemptions are recorded per order and the usage counter is
restored when an order is cancelled. Membership plans charge
the wallet for `duration_days`, optionally add a percentage discount (with a
minimum spend and a per-order cap), free shipping, a points multiplier, trial
days for a member's first subscription, a tier level and a featured badge.
A member holds one active subscription per plan: buying the same plan again
while its paid period is still running (canceled or not) is rejected, and the
plan can be bought again as monthly or yearly once that period ends. Switching
plans cancels the current period and credits its unused value to the wallet
(`proration_credit`).

Auto-renew debits the wallet up to `renewal_ahead_days` before expiry and keeps
the same subscription row. A failed charge records `renewal_failures` and opens
a `grace_ends_at` window in which perks continue; after
`max_renewal_failures` auto-renew switches itself off. `memberships:renew` runs
hourly, `memberships:remind` sends 7/3/1-day expiry notifications once per
stage, and `memberships:expire` closes subscriptions only after the grace window
lapses. Cancellation keeps the perks until the period ends, and admins can
grant comped memberships, extend paid days, refund to the wallet (reversing
loyalty points) or force-expire a subscription.

Points are earned on every completed spend: shop orders (including music, books
and restaurant vendors), donations, membership purchases and renewals, wallet
transfers after acceptance, QR payments, taxi rides, mobile & bill payments,
delivery fees, Trade escrow releases (converted to ATT), Marketplace sales, ad
spend, course enrolments and HireMe invoices. `points_awarded_at` guards shop
orders, and every source is keyed by `(user, source, source_id)` with a unique
index, so repeated completions and duplicate hooks never award twice; points
are also reversed when the underlying spend is refunded. Points are debited at
checkout when redeemed, and cancelling an order refunds them. Every change is
recorded in `loyalty_transactions` with a reason code.

Rates live in `config/atutu.php` under `loyalty.sources`. Each entry takes a
`label` and optional `earn_amount`, `points_per_amount` and `enabled`, inheriting
the global `ATUTU_LOYALTY_EARN_AMOUNT` / `ATUTU_LOYALTY_POINTS_PER_AMOUNT`
defaults, so a service can be tuned or switched off without code changes. The
tier and membership multipliers apply on top. Staff manage plans, coupons,
discounts, subscribers and point adjustments under `/admin`.

## Mingalarpar marketplace

The digital membership marketplace (`app/Modules/Mingalarpar`) sits on top of the
legacy Mingalarpar card programme (tiers, partner businesses, card offers). The
market tables are additive (`mingalarpar_market_*`) and reuse the Atutu user,
Sanctum, wallet, notification and audit infrastructure. Everything lives under
`/api/mingalarpar/market` (member/catalog) or `/api/mingalarpar/admin/market`
(admin).

### Catalog (public, optional Sanctum)

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/mingalarpar/market/home` | Categories, featured/popular/new/ending offers, top merchants, plus `popular_categories`, `recommended_offers` and `recently_viewed_offers` for signed-in members |
| `GET` | `/api/mingalarpar/market/categories` | Flat category list with offer counts |
| `GET` | `/api/mingalarpar/market/categories/{slug}` | Category detail |
| `GET` | `/api/mingalarpar/market/categories/{slug}/offers` | Paginated offers, `sort=newest\|popular\|ending\|discount` |
| `GET` | `/api/mingalarpar/market/offers` | Paginated offers: `q`, `category`, `merchant`, `discount_type`, `featured`, `sort` |
| `GET` | `/api/mingalarpar/market/offers/{slug}` | Offer detail with merchant, locations and terms |
| `GET` | `/api/mingalarpar/market/merchants` | Paginated merchants (`q`, `category`, `featured`) |
| `GET` | `/api/mingalarpar/market/merchants/{slug}` | Merchant profile, locations and published offers |
| `GET` | `/api/mingalarpar/market/merchants/{slug}/offers` | Merchant offers |
| `GET` | `/api/mingalarpar/market/merchants/{slug}/locations` | Branches with opening hours |
| `GET` | `/api/mingalarpar/market/search` | Unified offer/merchant/category search |
| `GET` | `/api/mingalarpar/market/search/suggestions` | Autocomplete terms |

Only `published` offers, approved merchants and active categories are returned;
draft, pending, scheduled and suspended rows stay hidden.

### Member flow

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/mingalarpar/market/offers/{id}/eligibility` | Tier, per-member limit and membership status plus a reason code; an active Atutu membership plan also satisfies `requires_membership` (`membership.via=plan`) |
| `POST` | `/api/mingalarpar/market/offers/{id}/redeem` | `idempotent`; creates an `active` redemption + coupon |
| `GET` | `/api/mingalarpar/market/redemptions` | History with `status` filter |
| `GET` | `/api/mingalarpar/market/redemptions/{reference}` | Single redemption with coupon and events |
| `POST` | `/api/mingalarpar/market/redemptions/{reference}/cancel` | Member cancellation while active |
| `GET` | `/api/mingalarpar/market/favorites` | Saved offers |
| `POST` | `/api/mingalarpar/market/favorites` | `offer_id` |
| `DELETE` | `/api/mingalarpar/market/favorites/{offer}` | – |
| `GET` | `/api/mingalarpar/market/savings` | Savings totals plus 6-month series, per-category and recent savings |
| `GET` | `/api/mingalarpar/market/wallet` | Coupons grouped as active/redeemed/expired/cancelled/voided with counts, membership card and savings |
| `GET` | `/api/mingalarpar/market/recently-viewed` | Offers the member opened recently (`limit` 1–50) |

Redeeming is server-authoritative: the service checks membership tier and
expiry, offer window/status, merchant approval, per-member and total usage
limits inside a `DB::transaction` with `lockForUpdate`, inserts a unique coupon
`code` (`MP-XXXX-XXXX`) and a 48-character token whose SHA-256 hash is stored,
then issues the `mingalarpar.coupon_issued` notification. The plain token is
returned once and is never persisted. Concurrent redemption attempts hit the
unique `(user, offer, sequence)` index and fail cleanly instead of overspending
a limit.

### Merchant flow

| Method | Path | Notes |
| --- | --- | --- |
| `GET`/`PUT` | `/api/mingalarpar/market/merchant/profile` | Merchant profile (owner/staff only) |
| `GET`/`POST` | `/api/mingalarpar/market/merchant/locations` | Branches |
| `PATCH`/`DELETE` | `/api/mingalarpar/market/merchant/locations/{id}` | – |
| `GET`/`POST` | `/api/mingalarpar/market/merchant/offers` | Draft offers (media capped by config) |
| `GET`/`PATCH`/`DELETE` | `/api/mingalarpar/market/merchant/offers/{id}` | – |
| `POST` | `/api/mingalarpar/market/merchant/offers/{id}/submit` | Sends a draft to admin review |
| `GET` | `/api/mingalarpar/market/merchant/redemptions` | Redemptions `status`, `from`, `to` |
| `POST` | `/api/mingalarpar/market/merchant/redemptions/validate` | `code` or `token` + `bill_amount` |
| `POST` | `/api/mingalarpar/market/merchant/redemptions/{reference}/complete` | `idempotent`; multipart: bill + required `bill_proof` photo → pending approval |
| `POST` | `/api/mingalarpar/market/merchant/redemptions/{reference}/void` | Voids an active, pending or completed coupon |
| `GET` | `/api/mingalarpar/market/merchant/stats` | Redemption/savings KPIs |

The merchant never computes discounts: `complete` re-validates the coupon, caps
the discount at `max_discount` and the bill amount, stores the bill photo and
moves the redemption to `pending`. Savings are credited only when an admin
approves the bill: that is when a `mingalarpar_market_savings_transactions` row
is written, the offer counter increments, the coupon is marked used and
`mingalarpar.coupon_used` is sent. A rejected bill returns the redemption and
coupon to `active` with the admin's reason, so the merchant can submit a
corrected amount. `validate` and `complete` are rate limited
(`mingalarpar-validate`) and idempotent. A merchant staff member cannot touch
another merchant's redemption (`403`).

### Admin

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/mingalarpar/admin/market/stats` | Platform KPIs |
| `GET`/`POST` | `/api/mingalarpar/admin/market/categories` | – |
| `PATCH`/`DELETE` | `/api/mingalarpar/admin/market/categories/{id}` | – |
| `GET` | `/api/mingalarpar/admin/market/merchants` | Review queue with filters |
| `GET` | `/api/mingalarpar/admin/market/merchants/{id}` | Detail |
| `POST` | `…/merchants/{id}/approve\|reject\|suspend\|reactivate` | Lifecycle actions |
| `GET` | `/api/mingalarpar/admin/market/offers` | Moderation queue |
| `GET` | `/api/mingalarpar/admin/market/offers/{id}` | Detail |
| `POST` | `…/offers/{id}/review` | `approve`/`reject` + note |
| `POST` | `…/offers/{id}/feature` | Toggle featured |
| `GET` | `/api/mingalarpar/admin/market/redemptions` | Cross-merchant ledger |
| `POST` | `…/redemptions/{id}/bill/approve` | Approve pending bill + credit savings |
| `POST` | `…/redemptions/{id}/bill/reject` | Reject with reason, coupon becomes active again |

Every admin action is admin-only and audit-logged; merchant/offer decisions send
the matching `mingalarpar.merchant_*` / `mingalarpar.offer_*` notification. The
web console at `/admin/mingalarpar` mirrors the same data across Overview,
Member cards, Members (cardholders with their active Atutu membership, visits and
approved savings), Categories, Merchants (search, detail, approve/reject/suspend/
reactivate), Offers (filters, detail, review and feature toggle), Discounts (tier
matrix, partner overrides, published offers and membership-plan benefits),
Promotions (business promotions scoped to Mingalarpar merchants with pause/delete)
and Redemptions (search/date filters, per-redemption coupon timeline and CSV export).

### Configuration and maintenance

`config/mingalarpar.php` → `market` (all overridable in `.env`):

```dotenv
ATUTU_MINGALARPAR_MARKET_ENABLED=true
ATUTU_MINGALARPAR_ACCEPT_ATUTU_MEMBERSHIP=true
ATUTU_MINGALARPAR_COUPON_TTL_DAYS=30
ATUTU_MINGALARPAR_MAX_OFFER_MEDIA=8
ATUTU_MINGALARPAR_MAX_LOCATIONS=20
```

`ATUTU_MINGALARPAR_ACCEPT_ATUTU_MEMBERSHIP` lets an active Atutu membership
subscription satisfy member-only market offers when the user has no
Mingalarpar card. Tier-gated offers (`min_tier_rank`) still require a card.

The consumer Mingalarpar mini-app pairs the card overview with the current Atutu
membership and `GET /mingalarpar/market/promotions`, which returns live business
promotions only for businesses linked to approved marketplace merchants — the
same set the admin Promotions tab manages.

`php artisan mingalarpar:market:maintain` (scheduled every minute,
`withoutOverlapping`) publishes scheduled offers, expires finished offers and
expires overdue coupons. `MingalarparMarketSeeder` always seeds the nine
top-level categories and, on `local`, three demo merchants with locations,
hours and published offers. Those demo merchants are deliberately unlinked: they
carry no `business_id`, address or phone, so sample discounts are never attached
to a real Yangon place from the business directory, and any link left by an older
run is cleared on the next seed. Feature coverage lives in
`tests/Feature/MingalarparMarketTest.php`.

## Document scanner

`app/Modules/DocScan` plus `Mobile/lib/features/docscan` are CamScanner's job description on Atutu's
own rails: photograph paper, get a clean page, sign it, annotate it, read the words out of it, lock
it, hand it to a colleague. The tile is **native** (`doc-scanner`, launcher position 51, sky
`#0EA5E9`) because the work is camera-bound — edge detection, perspective warp and ink drawn with a
finger happen on the device, and a downloadable bundle cannot hold a shutter.

- **Eight models, nine controllers, one command; 35 paths and 50 operations, mounted twice.**
  `php artisan route:list --path=docscan` prints 100 entries (50 under `/api/v1`) because
  `bootstrap/app.php:75-81` loads the routes on both mounts; `docs/openapi.yaml` documents the 50
  once. `docs/doc-scanner/` is the long form: schema, catalogue, state machines, the mobile screen
  map. `docscan:prune-exports` is the sweeper for export rows that nobody downloaded.
- **The page the member agreed to is the page stored.** A capture posts the untouched photo *and*
  the phone's own render, plus the quad, rotation, filter and enhance values (`POST …/pages`,
  multipart, `Idempotency-Key` on the create so a replayed upload cannot cost a second page).
  The server re-crops from the original with those numbers, so a warp the handset already drew is
  not applied twice. Nine filters (`none, magic, color, doc_mode, black_white, grayscale, lighten,
  darken, blueprint`) run through GD at `max_edge` 1600; with no quad and `auto_crop`,
  `ScanEnhancer`'s edge detector decides, and a quad that fails sanity falls back to the full frame
  rather than losing the page.
- **Watermark and ink are the member's, not a rendering of them.** `watermark` carries
  `{text, opacity, angle, spacing}` — opacity is honoured (0.05–1.0), angle too (±90°) — and any
  script the member types travels as a PNG **tile** the phone drew, because GD cannot shape Burmese.
  Annotations are point lists (ink, highlight, text, stamp) capped at
  `ATUTU_DOCSCAN_MAX_ANNOTATIONS` (60/page) since they live in a row the library list reads. A
  signature is either a pad drawing or a photographed plate, stored as its own row and stamped onto
  a page by `signature_id`.
- **OCR is the AI gateway, and "no model here" is an answer.** `OcrService` offers `my`, `en` and
  `my+en`, shows the provider a `ocr_max_edge` 1400 version of the page, and returns
  `{available, reason}` — false when `ATUTU_DOCSCAN_OCR=false` *or* the bound client cannot read
  images. `GET /docscan/plan` and `POST …/ocr` carry that map **inside `data`**, because
  `ApiEnvelope` turns a sibling of `data` into `meta` and `ApiClient._normalize` drops `meta` for a
  map-shaped payload (`docs/doc-scanner/02-api-state-machine.md` §1.1). Nothing here invents a
  reading: an unavailable provider, an out-of-allowance member or an empty page leaves the stored
  text alone and says why, rather than saving a blank transcription the member would later trust in
  a search that cannot find their paper.
- **Two locks, and they do different jobs.** A document passcode is owner-only — an invited editor
  can neither raise one over the owner's head nor remove it — hashed like a login, five wrong codes
  then a ten-minute cooldown, and one typing keeps the pages readable for `ATUTU_DOCSCAN_UNLOCK_MINUTES`
  (10) so a twelve-page contract is not unlocked twelve times. While a viewer may not see the pages,
  `locked` is true and `cover_path`, `image_path` and `quad` come back null: a library that rendered
  a withheld thumbnail would defeat the passcode through the list. A share link is the other lock —
  18-byte token, expiry (`default_days` 14, `max_days` 180), optional password, use cap — and a wrong
  password burns one of the link's uses, so brute force dies on the cap. The password travels in
  `X-Share-Password`, never a query string, and a link's page rows name the link's own paths so an
  anonymous reader never learns the document id.
- **Rank is the paywall, ceilings are the answer.** `DocScanQuotas::premium()` asks
  `EntitlementService::reaches()` against `ATUTU_DOCSCAN_PREMIUM_RANK` (0 disables the gate, which is
  what a deployment without plans should see). Free: 50 documents, 200 MB, 20 pages/document,
  3 collaborators, 2 links, 3 OCR pages/day, no passcode, no batch export. Premium: unlimited
  documents, 5 GB, 60 pages, 40 collaborators, 10 links, 200 pages/day, passcode, watermark-free
  exports and the batch ZIP. `GET /plan` returns the ceilings *and* what has been used against them,
  because a quota bar with no numerator is decoration; no prices appear there — plans are sold
  elsewhere on Atutu.
- **Files out.** Four export kinds (`pdf`, `jpeg`, `text`, `archive`); the PDF is assembled by
  `ImagePdf` from the processed pages, `.txt` is the extracted text with a `—— page n ——` header, the
  ZIP is the batch download (`batch_max` 25 scans per request so one call cannot assemble a whole
  library). Rows live `ATUTU_DOCSCAN_EXPORT_TTL` minutes as readable and `…_KEEP_DAYS` days on disk.
  Deleting a document removes every byte it owns — `forgetDocument` — because a soft-deleted identity
  document still sitting on the disk is the failure mode a member cannot see and a breach review can.
- **Sharing without a private side door.** The tile declares `consumes: ['chat.share']` and
  `provides: ['doc-scanner.find', 'doc-scanner.text']`, so a scan reaches a conversation through
  Chat's own door and another mini app asks the broker rather than calling `/docscan`. Reviewers are
  invited by phone into `view`/`comment`/`edit`, and until they accept the row is a pending invitation
  — `?scope=review` is a separate query, not a merged list, precisely so a member can tell their own
  paper from a borrowed one.
- **The switch, and what is not behind it.** `ATUTU_DOCSCAN_ENABLED=false` answers every door with
  503 *"The document scanner is switched off on this server right now."* — a scanner that half-works
   photographs paper it then loses. **There is no `/admin` settings group for it yet**, so the
   ceilings above are `config/atutu.php` keys read from the environment: changing them is a deploy
   rather than a form. There is also no `public/web` half — no `buildDocScan`, no Blade screen; the
   tile does appear on the web launcher (`MODULE_PALETTE.docScanner`, and `doc-scanner` in the
   search synonym list), but the view dispatcher in `public/web/app.js` matches `view.name`, has no
   case for it and falls through to `buildMiniHome()`, so on a browser the tile returns the member
   to the mini-app home instead of pretending to scan. `MiniAppResource` does ship
   `delivery: native`, which is the field a future gate can read. Nothing here is worth doing
   without a camera.
- **What was wrong when it was found, and is now proven.** The filmstrip asked for full-size pixels
  because `thumb=1` was never sent; a photographed signature was stored with a `.png` extension it had
  not earned; the watermark ignored `opacity` and `angle` and faded a tile that was already faded; and
  the whole `/api/v1` mobile half was reading `_map(body)['data']` on bodies the envelope had already
  unwrapped — every single-row read decoded to an empty object, which looks like an empty shelf rather
   than a bug. `docScanRow()` is that module's single copy of the tolerance, so a payload the
   envelope already unwrapped still decodes instead of reading as an empty shelf.
- **How much of it is actually tested.** `vendor/bin/phpunit --filter DocScan` is **42 methods / 506
  assertions** (`DocScanModuleTest` 20 for services and bytes, `DocScanHttpTest` 16 for the 50 doors
  including the envelope shape, `DocScanManifestTest` 6), and `Mobile/test/docscan/docscan_contract_test.dart`
  is **22 tests** over the real `Dio → ApiClient → DocScanRepository` stack — fixtures are
  envelope-shaped on purpose, so a door that stops matching the unwrapping fails a test instead of
  shipping an empty library. The mobile feature is 16 Dart files / 10,272 lines with 334 l10n keys in
  each of EN and MY.

**What this build does not claim**, against the Play listing it is modelled on: **no fax** to 30+
countries and no internet-fax sending — that needs a paid carrier (Telnyx/eFax) whose credentials this
deployment does not have, so there is no fax endpoint to test and none is advertised; **no
 Box/Google Drive/Dropbox/OneDrive/Evernote sync**, for the same reason — cloud sync here would
 mean Atutu’s own private disk, and a tile that said "connected to Drive" without an OAuth
app installed would be a lie in the UI; **no AirPrint or printer discovery** beyond the OS share sheet
the platform sheet already offers; no OCR accuracy percentage, because accuracy is the provider's and
the module's own rule is that a missing reading is reported as missing; no on-device capture-quality
numbers, since the GD pipeline is proven in PHP tests and the wire contract in Dart tests, but the
camera preview and the warp's look on real paper have not been judged on hardware in this session.

---

## Mini app accents

Every mini app owns exactly one accent colour, and that colour is pinned to the
module. `App\Modules\MiniApps\Support\MiniAppPalette::COLORS` maps all 53 module
slugs to 53 unique hex values (all 49 launcher tiles among them) and is the only
source of truth.

- **Server.** `AbstractMiniAppModule::color()` resolves through the palette, so a
  manifest cannot drift onto another module's colour and `ManifestSyncer` writes
  the pinned accent into `mini_apps`. `MiniAppAccentService` enforces the same rule
  on admin edits: seeded slugs are locked to their accent, custom tiles draw from a
  reserved-free pool and are rejected when the colour already belongs to a module or
  to another tile.
- **API (web + mobile).** `GET /api/v1/mini-apps` returns `color` plus `gradient`
  (`[accent, accent darkened by 28%]`) for every module, and
  `GET /api/v1/app/config` ships `data.mini_apps.accents` keyed by slug. Clients —
  the PWA and the Flutter app — paint module chrome from those values instead of
  hardcoding hexes, so a module screen never renders in another module's colour.
  Semantic colours (success, warning, danger, rating gold, favourite rose) and the
  user-picked meditation themes are content, not module identity, and stay as they
  are.
- **Web client.** `MODULE_PALETTE` and `MODULE_SLUG_KEYS` in `public/web/app.js`
  mirror the server map, and `MiniAppAccentTest` fails if either side drifts.

## Mini apps: Nearby, Businesses and Locations

Three discovery mini-apps share the business and area catalogue.

**Nearby** (`GET /api/nearby`) takes a centre (`lat`+`lng`), `radius_km` and the
optional filters the endpoint already accepted: `category`, `q`, `has_shop`,
`open_now`, `price_level` and `sort` (`distance`, `rating`, `price`, `name`).
The screen adds a search box (with voice input), an *Open now* chip, price and
sort pickers, area chips and a *Has shop* chip. Category counts use the
`counts` map returned before category filtering, so every chip shows how many
places it would match. The hint line reports `returned` of `total` within the
selected radius, and an empty result offers the next wider radius. When
geolocation is available, *Use my location* switches the centre without changing
the filters. A *Map* chip toggles a Leaflet/OSM view of the same result set:
the centre is a blue marker and each place is a colour-coded pin (featured in
gold) with a popup showing category, distance and the live rating, linking
straight to the business detail. The map is torn down in `mini.cleanup` so
switching screens never leaks an instance. Nearby also accepts an explicit
centre (`center: {lat, lng, label, radius}`) so other screens can open it
"around this place".

Place data comes from the OpenStreetMap snapshot in `database/data/yangon-osm/`,
loaded with `php artisan places:import-yangon` (townships become `areas`, places
become `businesses`, and each row keeps its OSM object in `source_url`). Where OSM
lists a Burmese name beside the English one it is stored in `businesses.name_local`,
and `GET /api/businesses?q=` / `GET /api/nearby?q=` match it, so a member can search
ဘိုဘိုမင်း and get *Bo Bo Min*. The four curated markets keep their short slugs
(`bogyoke-market`, `theingyi-market`, `sanchaung-market`, `hledan-market`); every
imported place uses a `<name>-n|w|r<osmId>` slug built from its OSM id, so link to the
short slugs, never the generated ones.

**Businesses** (`GET /api/businesses`) exposes the full filter set in the list
toolbar: category chips, an area picker grouped by city (populated from
`GET /areas` and normalised to slugs), *Featured*, *Open now*, *Has shop*,
price level and sort. A summary line reflects the active filters, and the empty
state offers *Clear filters*. Rows show live review aggregates
(`review_average` + `review_count`), *Verified*, *Featured*, *Shop* and an
"N offers" badge driven by `promotion_count`, plus inline *Call*,
*Directions* and *Website* actions. The detail screen
(`GET /businesses/{id}`) is a Yelp-style page: a photo mosaic that opens a
keyboard-navigable lightbox, a title block with rating and price/category/area
meta, an action rail, and tabbed **Overview / Menu / Photos / Reviews / About /
Nearby** panes beside a sticky sidebar carrying the Leaflet location card,
opening hours, contact links and *Good to know*. `mini.afterRender` attaches the
map and `mini.cleanup` destroys it. `GET /businesses/{id}/reviews` still backs a
dedicated
**Reviews** screen: rating breakdown bars, `my_review` prefill, star picker plus
comment, pagination via `before_id`, and update/delete for the member's own
review. All review writes stay on the existing endpoints.

Detail pages surface the extended taxonomy (`subcategory`, `business_type`,
`tags`, `services`, `payment_methods`, `established_year`, `price_range_*`,
special hours) as *Business details* chips in Overview plus Services, Payment
methods and Tags blocks, and a full taxonomy strip in About. About copy is split
into paragraphs with a Read-more clamp, and the opening-hours panel in the
sidebar shows today's row first with the optional `hours_note`. Retail and market listings also
show **Prices at this business**, built from `GET /prices/nearby` at the
listing's coordinates, keeping only quotes for that business and ordering
produce-first; each row deep-links to the price detail screen.

`HledanMarketSeeder` (local/testing, runs last in `DatabaseSeeder`) demonstrates
all of it: Hledan Market is a `market`/`wet_market` in Kamayut with four photos
under `public/web/media/hledan-market/`, a four-paragraph Hledan Junction
write-up, facility, service, payment and tag chips, two stall promotions, three
attributed reviews and five days of produce quotes at the market coordinates.
`BusinessResource` expands relative photo/cover paths with the request root, so
subdirectory installs such as `/Atutu` serve them without a storage symlink, and
returns `rating_breakdown` keyed 5→1 (`$preserveKeys`) so the bars line up.

**Locations** (`GET /areas`) groups townships by city, adds city chips, a
summary count of areas and places, and a sort picker (city order, most places,
name A–Z) that disables while *Near me* is active. *Near me* sorts areas by
client-side Haversine distance from `navigator.geolocation` (falling back to the
grouped list when permission is denied). Area cards use `image_url` when
present, show the place count and open the area guide; an empty result offers
*Show all areas*.

Selecting an area opens the **Location detail** view (`location` in the mini
view stack, `openLocationDetail()`), built entirely from `GET /areas` plus
`GET /businesses?area={slug}&limit=50&sort=rating` — there is no new endpoint.
It reuses the same `biz-page` shell: header stat chips (places, eateries, open
now, with deals), category chips, and tabbed **Overview / Places / Food /
Photos** panes. Places and Food share a client-side search-and-filter state over
the loaded set; Overview highlights popular, open-now, deal and shop places;
Photos stitches the area cover with the place covers into the lightbox. The
sidebar shows a Leaflet map of the area with a pin per place, an area guide
card, and *Neighbourhoods nearby* ranked by Haversine distance, each linking to
that area's own guide. Nearby's area mode links here through an *Area guide*
button in the hint line.

The three screens ship inside the current app shell and are versioned with the
shared `?v=` stamp in `public/web/index.html`, mirrored in
`public/web/sw.js`. Client changes are confined to
`public/web/app.js` and `public/web/styles.css`. The only backend touch is `BusinessController::index`
now eager-counting visible promotions so `promotion_count` is populated in list
responses; the field and the OpenAPI contract are unchanged.

`public/web/preview-places.html` (`/Atutu/web/preview-places.html`) is a
no-login, no-index comparison sheet for these screens: it links the production
`styles.css` and renders sample Businesses, Locations and Nearby markup with the
same class names as `app.js`, with a switcher for the current photo-first layout
(A) plus two preview-only variants — a compact single column (B) and a
card-wall grid (C). B and C live only in that file's inline styles until a
choice is made.

## Mini apps: Bus Guide

The Bus Guide mini-app serves Yangon YBS lines from `bus_routes`. Each row is one
line variant (`line_number` + `origin` + `destination`, unique together) and may
carry a fare in ATT, a 24-hour service window, an ordered stop list, per-stop
details (road, township, English labels, coordinates) and notes. The seeder writes
the standard YBS cash fare (400 Ks per ride, 350 Ks with a YPS card) on every
line; an admin can still override a line whose fare differs. The remaining detail
fields are optional: when they are missing the API and UI say "ask the conductor"
rather than inventing data.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/v1/bus-routes` | Active lines; `q`, `page`, `limit` (1–200, default 200); returns `data` + `meta.total/page/limit/returned/has_more` |
| `GET` | `/api/v1/bus-routes/{route}` | Detail with `stops`, `stop_details`, `notes` and sibling `variants`; hidden lines return `404` |

Search splits `q` on whitespace (max 8 terms, each ≤100 characters overall) and
requires every term to match the line number, origin, destination, stops, stop
details or notes; `%` and `_` are escaped. Exact line-number matches rank first,
then line-number prefixes, then the rest by `position`. The list payload only
carries `stop_count` and `has_details`; stops, stop details and notes are loaded by
the detail call. `stop_details` is ordered like `stops` and omits any field the
source did not provide; `lat`/`lng` are only present when the stop name joined a
unique coordinate.

The member web app (`public/web/`) adds a guide with a six-step ride flow,
payment/etiquette/lost-property guidance and copyable Burmese phrases. Its fare
and service-hours figures are aggregated from the live route data (a range from
the seeded/entered fares and the widest service window); when a field has not been
entered — hours, intermediate stops — the guide, routes list and line detail say
"Ask the conductor" instead of showing a default. The routes view is cache-first: it renders the last list stored
under `atutu.bus.routes.v1`, refreshes in the background, filters locally while
typing and swaps in a debounced server search after 300 ms. Lines are grouped by
number with every variant listed; the detail view shows the stop timeline (with
road, township, English name and an "Open in Maps" link when coordinates exist),
a share sheet and sibling variants. Saved lines (`atutu.bus.favorites.v1`) and
recent searches (`atutu.bus.recent.v1`) live on the device only.

The admin console at `/admin/miniapps/bus-routes` supports search by line/place,
visibility and detail filters, sorting, inline create/edit, activate/hide, delete,
CSV export of the current filter and CSV import. Import validation is
all-or-nothing (up to 5,000 rows): duplicate line/termini pairs, bad times
(outside `00:00–23:59`), fares and stop lists fail the whole file with per-row
messages; valid files upsert by `line_number + origin + destination`. Editing a
route's stop list clears its imported `stop_details` so the timeline cannot mix
old and new stops. Every mutation and the export/import are audit-logged.

Seed data comes from the community-maintained yangonbusroute.com list (lines and
termini, November 2026) plus the standard YBS fare of 400 Ks (350 Ks on a YPS
card); hours and intermediate stops are entered by admins or imported. A separate snapshot (`database/data/ybs/route-stops.json`, documented in
`database/data/ybs/SOURCE.md`) adds current stop sequences, roads and townships
from yangonbusroute.com plus coordinates and English names from
[thantthet/YBS-Data](https://github.com/thantthet/YBS-Data) (CC BY-SA 4.0).
`php artisan ybs:import-stops` matches it to existing rows by
`line_number + origin + destination` and skips rows that already have details
unless `--force` is passed; `--dry-run` reports without writing. 116 of the 141
catalogue rows matched a source direction. Coverage lives in
`tests/Feature/BusRoutesTest.php`, `tests/Feature/BusStopImportTest.php` and the
admin panel tests.

## Member home and discovery

The Mini apps home in `public/web/` is intent-led rather than a flat tile list. It greets
the member by name, searches the live `/api/mini-apps` registry as you type, and groups
services into seven intents — **Find** (places, food, rides, deals), **Guide** (how-tos and
live information), **Enjoy** (dining, cinema, trips, wellness, moments), **Money** (wallet,
rewards, gifts, giving), **Earn** (work, selling, rewards), **Learn** (courses, books,
language, mindfulness) and **Business** (advertise, trade, hire). Intent cards and chips
filter one services grid, a *Jump back in* row surfaces the last apps opened (stored in
`localStorage` as `atutu.mini.recent`), and an empty search state offers suggestions.
Grouping is client-side, so there is no API or schema change, and every seeded registry
slug is mapped to at least one intent (guarded by `tests/Feature/MiniAppWiringTest.php`).

Each tile also carries a live status line from `GET /api/mini-apps/status`. The map is
keyed by slug and each entry has a short `label`, a `tone` (`neutral`, `info`, `active`,
`positive`, `warning`) and an optional count badge. `MiniAppStatusService` reads the same
records as the module screens — wallet balance, rewards points, cart and open orders,
active taxi and delivery jobs, upcoming stays, tickets, tables, tours and appointments,
trade and marketplace inquiries, HireMe offers, courses, today's Padee beads, recent
moments, trip alerts and catalogue counts for discovery apps. Apps with nothing to report
are simply absent, so the tile renders its normal name and icon; if the status request
fails the grid still loads.

Every mini-module search bar — the services home, shop, bills, dictionary, market
prices and the content modules (places, restaurants, menus, areas, bus, jobs,
trade, marketplace, learning, partners, offers, donations, receipts, music) —
carries a voice control. The same control now covers the wallet recipient and
transaction searches, taxi and bus stop pickers, and both chat searches. The
language chip selects English (`en-US`) or မြန်မာ (`my-MM`); the choice is stored
in `localStorage` as `atutu.voice.lang` and the mic starts the Web Speech API in
that language. A transcript is applied through the same handler as typing, so
filters, typeaheads and server searches behave identically. The admin console
loads `public/admin-voice-search.js`, which adds the same bilingual control to
every `input[type="search"]`; GET filter forms submit after a transcript, while
live filters update in place. The services home also matches Burmese aliases for
every registry app and intent (for example ဈေး → Shop, ဘတ်စ်ကား → Bus Guide,
အလုပ် → Jobs) next to the English names and descriptions. Browsers without
speech recognition, or without Myanmar recognition, show an explicit message
instead of failing silently.

## Mini apps: Weather, Delivery, Dictionary, Public Services and Market Prices

Five member mini-apps share the Mingalarpar screen pattern (hero, primary call to
action, stat strip, sections, recent activity) and are registered through
`MiniAppsSeeder`, so the tiles appear in the Mini apps grid without a client
release.

### Natural Disasters & Alerts

`GET /api/weather` is public reference data: it accepts `latitude`+`longitude`
(both or neither) or a `city` key and returns `current`, `hourly` (24 h),
`daily` (7 d), the merged `alerts` list, `hazards`, `alert_summary`, `coverage`,
`earthquakes`, `air_quality`, `river`, `landslide`, `bulletins`, `feeds`, the
source label and the city list used by the picker. Forecasts come through
`WeatherService`; when the upstream provider fails and `weather.sample_fallback`
is enabled the payload is a clearly labelled sample forecast (`source` = sample),
otherwise the endpoint answers `503`.

The alert list is one severity-sorted merge of five producers — forecast
thresholds (rain, wind, storm, cyclone, heat, cold, flood), the USGS earthquake
catalogue with tsunami screening, Open-Meteo air quality, Open-Meteo river
discharge against its own baseline, and terrain-derived landslide risk — plus the
hazard bulletins staff publish in **Admin → Weather → Bulletins** for the
disasters with no free machine feed (volcano, dam, official warnings). Each
producer reports its own `feeds` row, so an unreachable upstream degrades to
`unavailable` instead of emptying the report, and every alert carries Burmese and
English copy with its source. Thresholds and feed switches live under the
`weather.*` settings group.

### Delivery & Logistics

Tables: `deliveries`, `delivery_events`, `delivery_proofs`, `delivery_track_points`,
`delivery_stops`, `warehouse_slots` and `courier_partners` (migrations
`2026_12_06_000001_create_delivery_tables`, `2026_12_07_000001_create_courier_partners`,
`2026_12_20_000001_enhance_delivery_lifecycle` and
`2026_12_23_000001_enhance_delivery_operations`). Courier partners are real users,
not config entries: each row points at the partner's active Shop `Vendor`, so a
suspended or unapproved business profile disappears from booking automatically.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/delivery/meta` | Active courier partners, services, parcel sizes, payment methods, policy and stats |
| `GET` | `/api/delivery/quote` | Server-side fee breakdown for `courier_partner_id` + parcel |
| `GET` | `/api/delivery/slots` | Open warehouse pickup windows for a courier (`courier_partner_id`, `date`, `days`) |
| `GET` | `/api/delivery/deliveries` | Paged history (newest first, optional `status`) |
| `POST` | `/api/delivery/deliveries` | Book with an active partner; accepts `stops` (max 5), `warehouse_slot_id` and `payment_method` `cash`/`cod` |
| `GET` | `/api/delivery/deliveries/{delivery}` | Detail with driver, stops, slot, COD, proof, receipt, rating and timeline |
| `POST` | `/api/delivery/deliveries/{delivery}/cancel` | Cancel before pickup (releases the pickup slot) |
| `POST` | `/api/delivery/deliveries/{delivery}/reschedule` | Move the ETA (future time, within the policy window); optionally swap the slot |
| `POST` | `/api/delivery/deliveries/{delivery}/rate` | Rate a delivered parcel once (1–5 + note) |
| `POST` | `/api/delivery/deliveries/{delivery}/receipt` | Confirm or dispute goods receipt (`good`/`damaged`/`partial`; note required when not good) |
| `GET` | `/api/delivery/deliveries/{delivery}/tracking` | Detail plus track points for live tracking |
| `GET` | `/api/delivery/track?code=…` | Public tracking by code (case-insensitive) |
| `GET` | `/api/delivery/courier-partner` | Your eligibility, vendor summary, profile and default rates |
| `POST` | `/api/delivery/courier-partner` | Apply as a courier partner (requires an active business profile) |
| `PATCH` | `/api/delivery/courier-partner` | Update a pending or active partner profile and rates |
| `GET` | `/api/delivery/partner` | Courier job console: profile, stats, queue, active and recent jobs |
| `GET` | `/api/delivery/partner/jobs` | Job list by `scope` (`queue`/`active`/`completed`/`all`) |
| `POST` | `/api/delivery/partner/sync` | Replay offline driver actions and pings; `client_id` is the idempotency key |
| `GET` | `/api/delivery/partner/deliveries/{delivery}` | Partner view of one delivery |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/accept` | Claim a confirmed job (idempotent) |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/reject` | Decline with a reason; returns it to the queue |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/pickup` | Mark collected |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/transit` | Mark in transit |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/arrive` | Mark out for delivery |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/delay` | Push the ETA by `minutes` |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/deliver` | Complete with POD photos, signature, recipient, notes and GPS (idempotent) |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/fail` | Fail with a reason |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/stops/{stop}` | Mark a route stop `arrive`/`depart`, in route order |
| `POST` | `/api/delivery/partner/deliveries/{delivery}/location` | Driver ping while the parcel is moving (rate-limited; optional `client_id`) |

Fees are always recomputed server-side; the client never sends a total. Parcels
move through `confirmed → assigned → picked_up → in_transit → out_for_delivery →
delivered` (or `failed`/`cancelled`); a decline returns the job to `confirmed`.
Every transition appends a `delivery_events` row with the actor and optional
coordinates, and broadcasts on the private `delivery.{id}` channel.

Bookings can add up to five extra route stops (`delivery_stops`, completed in
order before the parcel can be marked delivered) and reserve a warehouse pickup
window (`warehouse_slots`, generated on demand for active partners over the next
seven days with `delivery.warehouse.slot_capacity` per window). Cancelling
releases the slot and rescheduling can swap it. `payment_method=cod` stores the
fee as `cod_amount` and stamps `cod_collected_at` when the partner completes the
delivery. Driver pings that enter the pickup, a stop or the dropoff radius
(`delivery.geofence.radius_m`) write one `geofence` event and shipper
notification per target. After delivery the shipper records the goods receipt
(`good`, `damaged` or `partial`; the latter two require a note) and the partner
is notified of a dispute. The web partner console queues lifecycle actions and
location pings in `localStorage` while offline and replays them through
`POST /api/delivery/partner/sync`; every queued item carries a `client_id` that
dedupes events and track points, so retries never duplicate history.

Proof-of-delivery photos and signatures are stored privately (`delivery.pod.disk`,
default `local`) and exposed only through short-lived signed URLs
(`delivery.pod.url_ttl_seconds`), with mime/size/count limits from
`config/delivery.php`. Driver pings land in `delivery_track_points`, update
`deliveries.current_lat/lng`, are pruned to `delivery.tracking.points_limit` and
rate-limited by `delivery-location`.

The web app adds a booking form with live quote, courier comparison, extra
stops, payment method and warehouse slot picker; a tracking page with a Leaflet
live map (pickup, stop and dropoff markers), ETA, COD line, route stops, proof
gallery, goods-receipt form, rating stars and reschedule form; and a partner
console with a courier job board, one-tap lifecycle actions, in-order stop
actions, COD reminders, location sharing, a POD capture form and an offline
action/ping queue with "Sync now".

Admins monitor every parcel at `/admin/delivery` (stats, courier/status/date
filters, sort, CSV export including stops, slots, COD and receipt columns) and
`/admin/delivery/{delivery}` (POD gallery, route-stop table, goods-receipt and
COD summary, timeline with actors, driver and tracking summary). Partner review
stays at `/admin/delivery/courier-partners` (approve, reject with a note,
suspend, reactivate, CSV export) backed by `GET /api/admin/delivery/couriers`,
`GET /api/admin/delivery/couriers/export` and
`POST /api/admin/delivery/couriers/{partner}/review`. Approvals require the
linked business profile to be active; review outcomes send
`courier.partner_approved`, `courier.partner_rejected` or
`courier.partner_suspended` notifications.

### Myanmar Dictionary

Tables `dictionary_entries`, `dictionary_favorites` and `dictionary_quiz_results`
(migrations `2026_12_06_000002_create_dictionary_tables`,
`2026_12_11_000001_create_dictionary_quiz_results` and
`2026_12_12_000001_add_full_data_to_dictionary_entries`). `DictionarySeeder` keeps
120 curated English–Myanmar entries across eleven categories; the full dataset is
loaded with `php artisan dictionary:import`:

```bash
# Download and import both upstream datasets (EngMyanDictionary + Ornagai V2).
php artisan dictionary:import --source=both --download

# Re-import from cached files, replacing previously imported (non-curated) rows.
php artisan dictionary:import --source=both --fresh --no-images
```

The importer reads the EngMyanDictionary SQLite database (21,984 rows, ~21k unique
headwords, 835 embedded illustrations) and Ornagai V2's Zawgyi TSV indexes,
transliterates them to Unicode, and merges every sense into one entry per English
headword. Curated rows (`is_curated = true`) keep their hand-written meanings,
examples, categories and featured flag; imported content only fills gaps and feeds
the search indexes. Source files are cached in `storage/app/dictionary-source`
(override with `ATUTU_DICTIONARY_SOURCE_DIR`); illustrations are decoded into the
configured disk (`ATUTU_DICTIONARY_IMAGE_DISK`, default `local`) and served through
6-hour signed URLs.

`dictionary_entries` also stores `definition_html` (rich source definition),
`myanmar_search` (Myanmar sense index), `keywords`, `source`, `source_ref`,
`image_path`/`image_mime`, `frequency` and `is_curated`.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/dictionary/meta` | Categories, per-script `alphabet` initials with counts, entry/curated/illustrated counts, word of the day (curated pool), featured words, quiz stats |
| `GET` | `/api/dictionary` | Search `q` (word, Myanmar, pronunciation, keywords, definition or synonyms), `category`, `letter` (Latin A–Z or Myanmar), `direction` (`auto`/`en`/`my`), `page`/`limit` or `before_id`; exact and prefix matches rank first |
| `GET` | `/api/dictionary/suggest` | Typeahead `q` with `direction` and `limit` |
| `GET` | `/api/dictionary/{entry}` | Full entry with rich `definition_html`, `image_url`, keywords, related words and `neighbors.previous`/`neighbors.next` |
| `GET` | `/api/dictionary/favorites` | The signed-in member's saved words |
| `POST` | `/api/dictionary/{entry}/favorite` | Toggle a favourite, returns `favorited` |
| `GET` | `/api/dictionary/quiz` | Random multiple-choice questions (`limit`, `category`, `direction` `en`/`my`); four unique option labels with a `prompt` per question |
| `POST` | `/api/dictionary/quiz/results` | Save a finished round (`score`, `total`, `category`), returns best/streak |
| `GET` | `/api/dictionary/quiz/history` | Recent results with best score and study streak |

The UI offers instant search across both languages with a typeahead dropdown
backed by `/dictionary/suggest`, an Auto/English/Myanmar direction switch, bilingual
voice input (English or မြန်မာ, which also flips the search direction), a
word-of-the-day card, a letter browser that
switches between A–Z and the Myanmar alphabet (with per-letter counts from
`meta.alphabet`), safely sanitized rich definitions (allowlisted
`b/i/sup/sub/br/p` markup), source and curated badges, illustrations, tappable
synonyms, related words and previous/next entry navigation. Saved words have a
flashcard study mode with know/miss grading; the quiz runs in either direction
(English→Myanmar or Myanmar→English) with unique answer choices, and best score
plus daily streak are stored server-side.

Admins manage imported rows at `/admin/dictionary/entries`: the edit form exposes
rich definition HTML, search keywords, frequency and the illustration preview
(with a remove action), quality filters flag missing definitions, keywords and
illustrations, and CSV exports include source, keywords, frequency and whether a
word is illustrated.

### Public Services

Reference tables `public_services` and `public_service_offices` (migration
`2026_12_06_000003_create_public_service_tables`), seeded by
`PublicServicesSeeder`.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/public-services/meta` | Categories, counts, featured services, cities |
| `GET` | `/api/public-services` | `q` search and `category` filter |
| `GET` | `/api/public-services/offices` | Office directory, optional `city` |
| `GET` | `/api/public-services/{slug}` | Fee, processing time, documents, steps and office |

The UI browses by category, opens a service with its document checklist and step
list, and renders the office directory with phone numbers and hours.

### Market Prices

Tables `market_price_categories`, `market_price_items`, `market_price_quotes`,
`market_price_alerts` (migration `2026_12_26_000001_create_market_price_tables`),
`market_price_watch` and `market_price_notify_prefs` (migration
`2027_06_02_000002_create_market_price_watch_tables`), seeded by `MarketPricesSeeder`:
the catalogue seeds in every environment, while
30 days of sample quotes per region only seed in local/testing. Prices are whole
ATT. `config/market_prices.php` defines the regions (Yangon, Mandalay,
Naypyidaw, Mawlamyine, Taunggyi, Pathein), report bounds, history window and
nearby radius, and the **Market prices** settings group overrides them at runtime.

`2027_06_02_000001_add_sides_and_intraday_to_market_prices` adds the second half of a
market quote. A dealer publishes a pair, so `market_price_quotes` carries `sell_price`
beside `price`, and a `recorded_at` stamp beside `recorded_on` because gold and currency
move twice a day — the day alone cannot tell a morning rate from an evening one.
`market_price_items` carries `price_currency` (a currency is quoted in its own unit, not
in kyat) and `has_sell_price`, which is what makes a board card print "Buy … Sell …"
instead of one number. Every clock the API shows is Myanmar time
(`ATUTU_MARKET_PRICES_TIMEZONE`); `meta.myanmar_now` and each card's `updated_at` are
printed with that offset so a member in Bangkok reads the Yangon market's own hour.

`market_price_items.image_url` (migration `2027_03_03_000001`) is an optional photo. Admins upload
or remove it on `/admin/market-prices/items`; the file lands on `market_prices.image_disk` under
`market-prices/items/{id}` and the app shows it in the item and report headers instead of the
category icon.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/prices/meta` | Currency, regions, categories with counts, featured items, movers, board stats (items, categories, quotes, pending, reports today, alerts), policy (`ranges`, `timezone`, bounds), gold weights and `myanmar_now` |
| `GET` | `/api/prices/items` | Price board with `q`, `category`, `region`, `sort` (`featured`/`name`/`price_low`/`price_high`/`change`/`updated`) and `page`/`limit` |
| `GET` | `/api/prices/items/{item}` | Detail: latest buy and sell price with both moves, region comparison, history, stats, nearby shops and the caller's alert |
| `GET` | `/api/prices/items/{item}/history` | Daily series with `buy`, `sell`, `min`, `max` and `count` per day for `region` and `days` (7–365; `market_prices.max_history_days`, not env-overridable) |
| `GET` | `/api/prices/nearby` | Shop quotes within `radius_km` of `latitude`/`longitude`, sorted by distance, optional `item` |
| `GET` | `/api/prices/alerts` | The caller's saved alerts with current price |
| `POST` | `/api/prices/alerts` | Create/update an alert (`item`, `region` or `all`, `direction`, `threshold_percent`) |
| `DELETE` | `/api/prices/alerts/{alert}` | Remove one of the caller's alerts |
| `GET` | `/api/prices/submissions` | The caller's price reports with review status and rejection reason |
| `POST` | `/api/prices/items/{item}/reports` | Submit a crowd price (`price`, `region`, optional shop/coordinates/note`); pending until approved when `require_approval` is on |
| `GET` | `/api/prices/watch` | The caller's pinned board, in their order, each row carrying its `notify` switch (authenticated, outside the public cache) |
| `POST` | `/api/prices/watch` | Pin an item (`item`, optional `notify`); re-pinning updates the switch instead of duplicating |
| `PUT` | `/api/prices/watch/order` | `items: [slug]` — the whole dragged sequence, so two devices cannot interleave a half order |
| `PUT` | `/api/prices/watch/notify` | Flip one pin's shout without unpinning it |
| `DELETE` | `/api/prices/watch/{item}` | Unpin |
| `GET`/`PUT` | `/api/prices/notify-prefs` | Which movements may reach the member at all: the master switch plus one per category |

Both tiers read the same contract. The UI has a region chip row, category chips,
search and sort, featured and mover cards that print the sell side beside the buy side
whenever `two_sided` is true, a paged board, an item screen whose chart plots the buy and
the sell line together over the ranges the server publishes in `policy.ranges`
(7/30/180/365 days as the offline fallback), region comparison and nearby shops, and a
report form with an optional GPS pin. Every clock is scraped from the printed Myanmar wall
time rather than re-rendered, so a member in Bangkok still sees the Yangon hour.
The Flutter app adds a watch list that reorders by drag with a shout switch per pin, an
alerts manager and a nearby-shops screen. The web board carries the same two jobs as panes
inside `/prices` — pinned items are re-read from `/api/prices/watch` every time the pane
opens, so a pin made on the phone shows up without a reload, and a converter that computes
on the device from the rate cards it already fetched, dividing per 10, per 100 and per 1000
units the way the market quotes them. Neither tier sends a typed amount
anywhere. Approved reports feed the board immediately; reports stay pending while
`market_prices.require_approval` is true. Alerts are checked after each approved quote and
notify the member once per new quote.

`prices:derive` (scheduled hourly at :52) computes the world gold rows — per troy ounce,
per gram, per kyattha — from the spot ounce and the dollar rate using the Myanmar weights
in `config/market_prices.php` (1 viss = 1.63293 kg, so 1 kyattha = 16.3293 g; the Thai
baht is 15.244 g at 0.965 purity). `prices:feed` is opt-in and off by default: it
registers `ATUTU_MARKET_PRICES_FEED_URL` as an ordinary harvest source
(`market-price-feed`, target `market_prices`), so the host must be listed in
`ATUTU_HARVEST_HOSTS` and every row lands in the review queue rather than on the board.

| Variable | Default | Meaning |
| --- | --- | --- |
| `ATUTU_MARKET_PRICES_ENABLED` | `true` | Master switch for the module and its admin desk |
| `ATUTU_MARKET_PRICES_CURRENCY` | `MMK` | Currency the board prints when an item sets none |
| `ATUTU_MARKET_PRICES_DEFAULT_REGION` | `yangon` | Region for a member whose city the board does not cover |
| `ATUTU_MARKET_PRICES_REQUIRE_APPROVAL` | `true` | Crowd reports stay pending until an admin approves them |
| `ATUTU_MARKET_PRICES_ALERTS` | `true` | Alerts and watch shouts |
| `ATUTU_MARKET_PRICES_TIMEZONE` | `Asia/Yangon` | The only clock the board shows, wherever the member is |
| `ATUTU_MARKET_PRICES_DERIVE_GOLD` | `true` | Let `prices:derive` write the world gold rows |
| `ATUTU_MARKET_PRICES_FEED` / `_FEED_URL` / `_FEED_KEY` | `false` / – / – | Optional external rate feed, read through the harvest guard rails; the key travels as a query parameter because the JSON connector opens no custom headers |

Coverage lives in `tests/Feature/WeatherTest.php`, `DeliveryTest.php`,
`CourierPartnerTest.php`, `DictionaryTest.php`, `PublicServicesTest.php` and
`MarketPricesTest.php`.

## Mini app: Mindfulness and Padee

The `mindfulness` mini app brings Dhamma content and a counting-bead (Padee)
practice into `public/web/`. Backend tables are `mindfulness_items` and
`mindfulness_paded_sessions` (migration `2027_01_04_000001_create_mindfulness_tables`);
`MindfulnessSeeder` loads sample books, MP3 talks, videos, articles, guides and practice
entries. Admins manage titles, covers, media files, topics, feature flags and publish
state at `/admin/mindfulness`, and review what members offer at
`/admin/mindfulness/contributions`.

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/mindfulness/meta` | Content types with counts, topics and Padee presets (7/9/21/27/54/108 beads, up to 108 rounds) |
| `GET` | `/api/mindfulness/home` | Featured items plus the latest entries for each type |
| `GET` | `/api/mindfulness/items` | Published items with `type`, `topic`, `q`, `featured`, `page` and `limit` |
| `GET` | `/api/mindfulness/items/{item}` | Item by slug or id with up to four related items of the same type |
| `GET` | `/api/mindfulness/items/{item}/media` | Public media stream with range support (audio/video/PDF) |
| `GET` | `/api/mindfulness/items/{item}/cover` | Public cover image |
| `GET` | `/api/mindfulness/contributions/meta` | Types a member may offer, topics, languages, cover size limit, approval mode, reward and today's quota |
| `POST` | `/api/mindfulness/contributions` | Offer a book, article, talk, video, practice or guide (JSON, or multipart with a `cover` photo) |
| `GET` | `/api/mindfulness/contributions` | The caller's own offerings with review state, editor note and pending/approved/declined counts |
| `GET` | `/api/mindfulness/paded/sessions` | The caller's recent sessions with lifetime stats |
| `POST` | `/api/mindfulness/paded/sessions` | Batch sync up to 25 offline sessions; upserts on `(user_id, client_uuid)` |
| `GET` | `/api/mindfulness/paded/stats` | Lifetime and today's beads/rounds/minutes plus the current streak |

Media and cover routes are public so `<audio>`, `<video>` and PDF links can load
them without a bearer token; unpublished items return 404. Padee is offline-first:
sessions and the in-progress counter live in `localStorage` (`atutu.paded.v1` and
`atutu.paded.active.v1`), history and stats render from local data instantly, and
pending sessions sync in the background when a token is available. The counter also
offers 7/9/21/27/54/108 bead presets (locked once counting starts), round targets up
to 108 that can be raised mid-session, six colour themes (Amethyst, Saffron, Lotus,
Jade, Ocean, Sandalwood) and three bead looks (Ring, Mala dots, Calm). Display
preferences persist separately in `atutu.padee.prefs.v1`. Coverage lives in
`tests/Feature/MindfulnessTest.php`.

**Everyone may contribute.** The library is not admin-only: the `mindfulness` app carries an
"Offer to the library" screen (`buildMindfulnessContribute`) and the tagline *every one can
contribute*. A member picks a type, writes the entry, and for a book, talk or video pastes a
link to the original instead of uploading media — contributors submit text plus a link only,
with an optional cover photo up to `ATUTU_MINDFULNESS_COVER_MAX_KB` (5 MB). Written types
(guide, article, practice) need at least 40
characters of description; linked types need `source_url`; the same member cannot offer the
same title twice; the daily cap is `ATUTU_MINDFULNESS_DAILY_CONTRIBUTIONS` (5). New offerings
are `origin = community` with `status = pending` and stay invisible everywhere until an editor
approves them at `/admin/mindfulness/contributions` — `is_published` remains the single
visibility gate, so no read path needed a new check. Approval names the contributor
("Offered by …" on the card and in the reader), credits
`ATUTU_MINDFULNESS_CONTRIBUTION_POINTS` (25) Rewards points once through
`LoyaltyService::creditWithSource()` (idempotent on source + item id, so re-approving pays
nothing) and sends `mindfulness.contribution_approved`; a decline keeps the item private with
an editor note and can be restored to pending. Set
`ATUTU_MINDFULNESS_REQUIRE_APPROVAL=false` to publish on submit, or
`ATUTU_MINDFULNESS_CONTRIBUTIONS=false` to pause the form. Coverage lives in
`tests/Feature/MindfulnessContributionTest.php`.

## Mini app: Taxi

The Taxi mini-app now opens on a Mingalarpar-style home instead of the booking
form: hero with Book/History, an active-ride banner when a ride is in flight, the
"Where are you going?" primary card, saved places / wallet balance / ride-type
stats, a weekly activity bar, the first three fixed-fare routes, a shortcut grid
and the three most recent rides. The former form moved to the `taxi-book` screen.

| Screen | Purpose |
| --- | --- |
| `taxi` | Home: active ride, shortcuts, fixed routes, recent rides |
| `taxi-book` | Pickup/dropoff search, ride type with live per-type fares, payment, quote, booking |
| `taxi-saved` | List, add and remove saved places (20 per member) |
| `taxi-routes` | All active fixed-fare routes with set fares |
| `taxi-fares` | Vehicle types, minimum fares and payment options |
| `taxi-history` | Paged ride history |
| `taxi-ride` | Live ride detail, tracking, PIN, safety, receipt, rating and tipping |
| `taxi-driver` | Driver application, online toggle, offers, earnings and demand areas |
| `taxi-safety` | Emergency contacts, SOS button and recent safety events |

The home screen also carries a live nearby-driver map (`/taxi/nearby`, 10 km
radius, 10 s refresh) with a "Where are you going?" overlay, and the booking and
ride screens are map-first. The count and caption come from real driver
heartbeats: cars glide between polls, the caption ticks the true age of the
newest ping (`updated 12s ago`), and drivers whose location is older than the
nearby freshness window or who are already carrying a rider are not shown.
Drivers online in the web driver hub share a GPS ping every
`location_ping_seconds` so this map stays live. The booking map draws the real road route from
`GET /taxi/route` (OSRM-compatible router, cached, quickest alternative,
configurable fallback routers). Pickup and dropoff pins are snapped to the nearest
drivable road; when the pin sits off-road a dashed access line and a road dot
show the short walk, and the distance/ETA chip calls out the traffic level
(`Light`/`Moderate`/`Heavy`) with any added delay. Quick picks fill pickup then
dropoff and fares auto-quote once both points settle. Every ride-type row on the
booking screen carries that type's fare for the chosen trip — `fare_comparison`
in the `POST /taxi/quotes` response prices all active types with their own
distance, time, surge and minimum rules — and falls back to the type's minimum
fare with a "From" label until both points are set. The ride screen keeps one persistent Leaflet map: blue
planned route, green GPS-tracked path, rotated driver marker with heading, a
dashed road route from the driver to the pickup/dropoff, and
ETA/remaining/meter/progress chips refreshed every 5 s without rebuilding the
map. The ride screen only draws road geometry: when every router is
unavailable it keeps the last road line and retries with backoff instead of
drawing a straight line between the pins.

`GET /taxi/route` accepts `pickup_lat/lng`, `dropoff_lat/lng` and up to
`ATUTU_TAXI_MAX_STOPS` intermediate `stops[i][latitude|longitude]` pairs;
distance and duration always come from `TaxiPricingService`, so the drawn line
agrees with the quoted fare; the response adds snapped `pickup`/`dropoff`
waypoints (`offset_m`, `road`) and a time-of-day `traffic` block that scales
`duration_minutes` above `base_duration_minutes`. Router settings live under
`ATUTU_TAXI_ROUTING_*` (URL, comma-separated fallback URLs, profile, connect
timeout, timeout, cache TTL, max geometry points); traffic can be disabled or
re-timed with `ATUTU_TAXI_TRAFFIC_*`.
Geocoding is proxied by the API (`/taxi/places`, `/taxi/places/reverse`) and
tiles are rendered by the vendored Leaflet client. The admin live board
(`/admin/taxi/live`) shows the same driver and ride pins on a Leaflet map.

It reads `/taxi/meta`, `/taxi/stats`, `/taxi/routes`, `/taxi/rides`,
`/taxi/saved-places`, `/taxi/quotes`, `/taxi/route`, `/taxi/places`,
`/taxi/places/reverse` and `/taxi/nearby`. Assets are bumped to
`20261113-taxi-invoice-estimate` and the shell cache to `atutu-shell-v78`.

### Rider and driver parity

Beyond the base booking and tracking flow, the module mirrors the safety,
pricing and earnings surfaces of mainstream ride-hailing apps:

- **Booking extras.** The booking screen accepts a promo code
  (`GET /taxi/promotions`, `POST /taxi/promotions/validate`), service
  preferences (quiet ride, pets, luggage help, …) and a pickup note. A valid
  code lowers the quoted fare, the discount follows the quote into the ride and
  is released if the ride is cancelled; the platform fee is charged on the
  discounted amount. The receipt (`GET /taxi/rides/{ride}/receipt`) itemises the
  gross subtotal, promo discount, tip and total.
- **Safety toolkit.** Riders keep up to `ATUTU_TAXI_MAX_SAFETY_CONTACTS`
  emergency contacts (`/taxi/safety/contacts`). `POST /taxi/safety/sos` creates
  an open event, SMS-alerts contacts with `notify_on_ride`, starts live trip
  sharing and notifies operations and the other ride participant.
  `POST|DELETE /taxi/rides/{ride}/share` issue and revoke an expiring public
  link served by `GET /taxi/share/{token}`, which never exposes fares, rider
  identity, notes or the pickup PIN. The driver must type the rider's four-digit
  pickup PIN before the meter can start (`ATUTU_TAXI_PICKUP_PIN_ENABLED`).
- **Invoice sharing.** Riders and drivers can share the invoice for a completed
  or cancelled ride. `GET /taxi/rides/{ride}/receipt` returns a rider invoice
  for a completed ride (a receipt for a cancelled one) or
  a driver statement (with fare, tip, commission and net earnings);
  `POST /taxi/rides/{ride}/invoice/share` mints an unguessable link
  (`ATUTU_TAXI_INVOICE_SHARE_DAYS`, default 30, `0` for no expiry) served as a
  public HTML page at `/invoice/{token}`, JSON at `GET /taxi/invoices/{token}`
  and a PDF at `GET /taxi/invoices/{token}/pdf`. `DELETE` revokes it, and
  `POST /taxi/rides/{ride}/invoice/email` emails the PDF to any address. The
  share sheet sends the link through Atutu chat, WhatsApp, Viber, Telegram,
  Messenger, email, SMS, the native share sheet and copy-to-clipboard. Public
  payloads omit rider phone numbers and emails, carry `noindex`, and return 404
  once revoked or expired. The member invoice registry (`/invoices?service=taxi`)
  only lists completed trips, so an in-flight ride stays a fare estimate; the
  ride screen switches from **Estimated fare** to a single **Invoice** when the
  trip completes.
- **Issues.** Riders and drivers can report lost items, safety, fare and route
  problems on a ride (`GET /taxi/issues`, `POST /taxi/rides/{ride}/issues`),
  capped by `ATUTU_TAXI_MAX_OPEN_ISSUES`; admins triage them through
  `GET /admin/taxi/issues` and `POST /admin/taxi/issues/{issue}/resolve`.
- **Driver hub.** The driver screen toggles online status, accepts or declines
  offers, drives the lifecycle (arrive → PIN start → complete with tolls and
  parking) and shows `GET /taxi/driver/metrics`: completion and acceptance
  rates, today/week/lifetime earnings, a seven-day series, rating distribution
  and top dropoff areas. `GET /taxi/insights/demand` returns a privacy-preserving
  demand heatmap so drivers can reposition between trips.

Coverage lives in `tests/Feature/TaxiTest.php` and
`tests/Feature/TaxiParityTest.php`.

## Trip alerts: arrival reminders for trips and bookings

Members can set their own destination reminder before a taxi, a bus or any
other ride and get a notification as they approach and when they arrive. The
same engine now watches HireMe! jobs, restaurant reservations, Mingalarpar
pickups, deliveries and cinema orders automatically, and tells the other side
of a booking when the customer is close. The mini app is `trip-alerts` and the
API is:

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/trip-alerts` | `context?`, `limit?` | `{data: TripAlert[], count, active_count, contexts}` |
| `POST` | `/api/trip-alerts` | travel: `destination_label`, `destination_lat`, `destination_lng`, `title?`, `transport?`, `radius_m?`, `lead_m?`, `expires_in_minutes?`, `ride_id?` — booking: `context`, `source_type`, `source_id`, `audience?`, `title?` | `201 {alert, message}` |
| `POST` | `/api/trip-alerts/ping` | `latitude`, `longitude`, `accuracy?` | `{approaching, arrived, relayed, active_count}` |
| `DELETE` | `/api/trip-alerts/{alert}` | – | `{alert, message}` |

Alerts are judged from different position sources so they do not fire early:

- **Ride-linked taxi alerts** (`ride_id` + `transport=taxi`) are matched
  against the assigned driver's GPS pings in `POST /taxi/rides/{ride}/ping`
  (`TaxiRideService` → `TripAlertService::observeRide()`), so they keep working
  with the app backgrounded. `POST /taxi/rides/{ride}/complete` resolves any
  still-open alert for the ride as arrived.
- **Travel alerts without a ride** match the member's own position, either from
  `POST /devices/locations` uploads or from `POST /trip-alerts/ping`, which the
  PWA calls from `navigator.geolocation.watchPosition` while the mini app is
  open. Bus Guide hands its destination stop (`lat`/`lng`) straight to the
  alert form.
- **Booking alerts** are created automatically when a booking starts and store
  `context` (`hire`, `dining`, `market`, `delivery`, `cinema`),
  `source_type`/`source_id`,
  `audience` (`customer` or `provider`), and `mover` (`self` when the alert
  owner travels, `counterparty` when the other side does). Module hooks:
  `HireOfferService::accept()` tracks the job and `HireSessionService::start()`
  feeds the professional's coordinates; `DiningReservationService::create()`
  tracks the table for guest and venue and `cancel()` closes it;
  `MarketRedemptionService::redeem()` tracks the pickup for member and merchant
  and `cancel()`/`void()`/`approveBill()` close it;
  `DeliveryService::create()` tracks the parcel, `ping()` feeds courier
  coordinates, and `cancel()`/`fail()`/`deliver()` close or resolve it;
  `CinemaTicketingService` tracks a paid order for buyer and venue and closes
  both alerts when the order is cancelled or refunded.
  Manual booking alerts are also accepted through `POST /api/trip-alerts` when
  the caller is the customer or provider on that booking.

Approach and arrival are each claimed with a conditional update
(`whereNull('approach_notified_at')`, `whereNull('arrived_at')`), so concurrent
pings can never send the same notification twice. Travel customer alerts use
`trip.approaching` / `trip.arrived`; booking customer alerts use
`alert.approaching` / `alert.arrived`; provider-side alerts use
`alert.customer_nearby` / `alert.customer_arrived`. Every type targets the
`trip-alerts` screen, and a customer's device moving past a venue also resolves
that venue's alert through the `relayed` count. Limits live under
`trip_alerts` in `config/atutu.php` (`enabled`, `default_radius_m`,
`default_lead_m`, `default_ttl_minutes`, `max_active`, `auto_track`,
`booking_grace_minutes`); `trip-alerts:expire` runs every ten minutes to close
windows that passed.

The endpoints require a mobile-ability token, reject banned users, and are
throttled per member (`ATUTU_TRIP_ALERT_WRITES_PER_MINUTE`, default 20, for
create/cancel; `ATUTU_TRIP_ALERT_PINGS_PER_MINUTE`, default 120, for pings).
A booking alert can only be opened by a participant on a live booking:
cancelled, completed, failed, voided, expired or ended bookings are refused.
Ride ids are checked in the service rather than with an `exists` rule, so the
endpoint cannot be used to probe which rides exist.

Coverage lives in `tests/Feature/TripAlertTest.php` (travel) and
`tests/Feature/CustomerAlertTest.php` (dining, HireMe!, Mingalarpar, delivery
and cinema).

## Stays: hotels, resorts and homestays

Members browse published properties, check live room availability and pay
from their wallet, in the style of Booking.com or Agoda. Property inventory is
tracked per room type and per night.

| Screen | Purpose |
| --- | --- |
| `stays` | City chips, search and property cards with price, rating and amenities |
| `stay-detail` | Gallery hero, amenities, room cards, booking form with live quote and reviews |
| `stays-mine` | The member's reservations with payment state and cancellation |

Public browsing is unauthenticated (`GET /stays/meta`, `/stays/properties`,
`/stays/properties/{slug}`, `/stays/properties/{slug}/availability` and
`POST /stays/properties/{slug}/quote`). Booking needs a Sanctum token:
`GET /stays/bookings`, `GET /stays/provider/bookings`,
`POST /stays/properties/{slug}/bookings`, `GET /stays/bookings/{stay}`,
`POST /stays/bookings/{stay}/cancel`, `POST /stays/bookings/{stay}/review`,
`POST /stays/bookings/{stay}/check-in` and `POST /stays/bookings/{stay}/check-out`.

`StayBookingService` is the only writer:

- **Inventory.** Every requested night gets a `booking_room_inventory` row
  (`insertOrIgnore` + `lockForUpdate`), so two members cannot take the last
  room concurrently.
- **Money.** The guest wallet is debited into the stay clearing account; on
  check-out the provider is credited the total minus the platform fee
  (`ATUTU_BOOKINGS_PLATFORM_FEE_BPS`) and the platform keeps the fee. Ledger
  reasons are `stay_payment`, `stay_refund`, `stay_earning`, `stay_fee` and
  `stay_revenue`.
- **Cancellation.** Each property stores a policy (`flexible`, `moderate`,
  `strict`, `non_refundable`) with a free window and refund share. The refund
  is posted back to the wallet and the nights are released.

Providers manage inventory and bookings in the admin panel under
**Commerce → Stays** (`/admin/stays`): properties, room types, featured flags,
check-in/check-out status and cancellation. Bookings appear as invoices under
the `stays` service key, and `BookingsSeeder` seeds three demo properties plus
past stays and reviews.

## Events and ticket selling

The Events mini-app mirrors event ticketing sites such as SISTIC: browse by
category or city, pick ticket tiers, then pay from the wallet and receive
entry codes.

| Screen | Purpose |
| --- | --- |
| `events` | Category chips, search and event cards with price, venue and date |
| `event-detail` | Venue/date/status panel, ticket tiers with remaining stock, live quote and purchase |
| `tickets-mine` | Issued tickets with entry codes, order totals and cancellation |

Public endpoints are `GET /events/meta`, `GET /events`, `GET /events/{slug}`,
`GET /events/{slug}/tickets` and `POST /events/{slug}/quote`. Authenticated
endpoints are `GET /tickets/orders`, `POST /tickets/events/{slug}/orders`,
`GET /tickets/orders/{order}`, `POST /tickets/orders/{order}/cancel`,
`GET /tickets/mine` and `GET /tickets/codes/{code}`.

`TicketSalesService` owns every state change:

- **Stock.** Purchases lock each `booking_ticket_types` row, enforce the
  per-order cap and `quantity_total`, and increment `quantity_sold` in the
  same transaction. Each attendee gets a ticket with a unique `TK…` code.
- **Money.** The buyer wallet is debited into the ticket clearing account and
  one ticket ledger entry is posted per order. After the event ends,
  `POST /tickets/organizer/events/{event}/settle` credits each organizer the
  balance minus `ATUTU_TICKETS_PLATFORM_FEE_BPS`. Ledger reasons are
  `ticket_payment`, `ticket_refund`, `ticket_earning`, `ticket_fee` and
  `ticket_revenue`.
- **Refunds.** Buyers can cancel inside the configured window (full before
  `ATUTU_TICKETS_REFUND_FULL_HOURS`, partial before
  `ATUTU_TICKETS_REFUND_PARTIAL_HOURS`). Organizers scan codes with
  `POST /tickets/organizer/events/{event}/check-in` and can refund an order.

Organizers are users attached as `organizer_user_id`; administrators can act
on every event. The admin panel lives under **Commerce → Events** and
**Commerce → Ticket orders** (`/admin/events`, `/admin/events/orders`), where
staff create events and tiers, check guests in, settle ended events and issue
refunds. Ticket orders are available as invoices under the `tickets` key.

`BookingsSeeder` seeds three events with ticket tiers and one paid demo order,
and `MiniAppsSeeder` registers both `stays` and `events` on the mini-app grid.
Coverage lives in `tests/Feature/BookingsTest.php`,
`tests/Feature/EventTicketingTest.php` and
`tests/Feature/AdminBookingsPanelTest.php`.

## Trade expo floor and organiser desk

A trade fair is a room full of people with two bars of signal, standing in front of a
printed QR code. Expo support therefore ships as two surfaces over one data set: a
hosted visitor page that needs no account and no install, and a downloadable mini app
for the organiser and hall staff who run the floor.

| Surface | Who | Entry |
| --- | --- | --- |
| `GET /expo/{slug}` (hosted page, route name `expo.public`) | walk-in visitors | stand or gate QR, `?b=CODE` deep-links one booth |
| `expo` mini app (web tier) — screens `home`, `pulse`, `floor`, `notice`, `gate` | organiser, managers, scanners | launcher tile |

Public JSON is `GET /expo`, `GET /expo/{slug}`, `GET /expo/{slug}/search` and
`POST /expo/{slug}/visit`; the three reads are anonymous, ETag-cached
(`cache.public:300/120/60`) and shaped for one payload per hall rather than one per tap.
The desk is `GET /expo/desk`, `GET /expo/desk/{slug}/pulse`,
`GET /expo/desk/{slug}/floor`, `PATCH /expo/desk/{slug}/booths/{booth}`,
`POST /expo/desk/{slug}/announcements` and `POST /expo/desk/{slug}/gate`, all behind
`auth:sanctum` + `token.ability:mobile` + `RejectBannedUsers`. `ATUTU_EXPO_ENABLED=false`
answers 404 for every one of them, so the beacon and the desk can be closed after the
fair without touching the event catalogue.

- **Venue clock, not server clock.** `config/app.php` stays UTC; `expo_events` carries a
  `timezone` and the module stores naive wall-clock datetimes, re-read through
  `ExpoEvent::wall()` / `localNow()`. A notice published at 09:30 in Yangon is visible at
  09:30 on the board, and `expo_visits.visit_date` / `visit_hour` bucket traffic by the
  hall's own hour, so a 14:00 peak means half past two at the gate.
- **Who may write.** `ExpoDesk::manageable()` is the organiser, a platform admin, or an
  active `expo_staff` row in role `owner`/`manager`; `mayScan()` accepts any active staff
  row. A scanner can count a stand at the gate but cannot move its status or publish a
  notice, and an inactive staff row closes the desk.
- **Internal fields stay internal.** `staff_note` and `rent_amount` are served only by
  the uncached, staff-only `desk/{slug}/floor`; the cached public plan omits them, which
  `ExpoDeskTest` asserts by checking the public payload for the note text itself.
- **Traffic is a number, not a person.** `POST /expo/{slug}/visit` keys a visitor by a
  random token the page minted (`^[a-z0-9]{8,40}$`), and the gate scan attaches the
  staff account plus `entry: qr`, so real footfall reads apart from browsing. The beacon
  is rate-limited per device (`expo-beacon`, `ATUTU_EXPO_BEACON_PER_MINUTE`, default 240)
  rather than per member.

Tables come from `2027_05_16_000001_create_expo_module_tables`: `expo_events`,
`expo_halls`, `expo_exhibitors`, `expo_booths`, `expo_sessions`, `expo_announcements`,
`expo_visits`, `expo_staff`. `ExpoSeeder` records only facts that were published by the
fair itself and leaves a field alone when no source exists; nothing is invented to fill a
screen. Coverage lives in `tests/Feature/Expo/ExpoDeskTest.php` (16 tests) and the
platform guards in `MiniAppManifestTest` / `MiniAppWiringTest`.

## Dining, cinema, tours and wellness bookings

Four booking verticals share the wallet and ledger conventions of Stays and
Events but keep their own models, services and admin consoles.

| Vertical | Member screens | Admin console |
| --- | --- | --- |
| Dining | `dining`, `dining-detail`, `dining-mine` — restaurants, seating slots, deposits and reservations | `/admin/dining` |
| Cinema | `cinema`, `cinema-detail`, `cinema-venues`, `cinema-venue`, `cinema-watchlist`, `cinema-mine` — movies, cinemas, reserved or general-admission seating, waitlists, watchlist and e-tickets | `/admin/cinema` |
| Tours | `tours`, `tour-detail`, `tours-mine` — day trips, treks and departures | `/admin/tours` |
| Wellness | `wellness`, `wellness-detail`, `wellness-mine` — gym, spa, yoga and clinic appointments | `/admin/wellness` |

Public browsing needs no token. Each vertical exposes metadata, a searchable
list, a detail page, live availability and a quote endpoint:

- Dining: `GET /dining/meta`, `/dining/venues`, `/dining/venues/{slug}`,
  `/dining/venues/{slug}/availability`, `POST /dining/venues/{slug}/quote`.
- Cinema: `GET /cinema/meta`, `/cinema/venues`, `/cinema/venues/{slug}`,
  `/cinema/movies`, `/cinema/movies/{slug}`, `/cinema/movies/{slug}/showtimes`,
  `/cinema/showtimes/{id}/seats`, `POST /cinema/movies/{slug}/quote`.
- Tours: `GET /tours/meta`, `/tours`, `/tours/{slug}`,
  `/tours/{slug}/departures`, `POST /tours/{slug}/quote`.
- Wellness: `GET /wellness/meta`, `/wellness/venues`,
  `/wellness/venues/{slug}`, `/wellness/venues/{slug}/availability`,
  `POST /wellness/venues/{slug}/quote`.

Authenticated endpoints create and manage bookings:

- `POST /dining/venues/{slug}/reservations`, `GET /dining/reservations`,
  `GET /dining/reservations/{id}`, `POST …/cancel`, `…/seat`, `…/complete`.
- `POST /cinema/showtimes/{id}/orders` (with an optional `seats` list for
  reserved layouts), `GET /cinema/orders`, `GET /cinema/orders/{id}`,
  `POST …/cancel`, `GET /cinema/tickets`, `GET /cinema/tickets/{code}`,
  watchlist (`GET/POST /cinema/watchlist`, `POST /cinema/watchlist/toggle`,
  `DELETE /cinema/watchlist/{slug}`) and waitlist (`GET /cinema/waitlist`,
  `POST|DELETE /cinema/showtimes/{id}/waitlist`).
- `POST /tours/{slug}/bookings`, `GET /tour-bookings`,
  `GET /tour-bookings/{id}`, `POST …/cancel`, `…/complete`.
- `POST /wellness/venues/{slug}/appointments`, `GET /wellness/appointments`,
  `GET /wellness/appointments/{id}`, `POST …/cancel`, `…/check-in`,
  `…/complete`.

Provider views (`/dining/provider/reservations`, `/cinema/provider/showtimes`,
`/tour-bookings/provider`, `/wellness/provider/appointments`) and the
showtime check-in/settle endpoints serve venue staff; admins can act on every
record. Cinema providers additionally create showtimes
(`POST /cinema/provider/showtimes`, with `seat_rows`/`seats_per_row`/
`aisle_after` for reserved seating), then reschedule or cancel them
(`…/showtimes/{id}/reschedule`, `…/showtimes/{id}/cancel`), which notifies
buyers and refunds every paid order at 100%. Write endpoints accept an
`Idempotency-Key`, so retries replay the first response instead of
double-booking.

Each `*Service` class is the only writer:

- **Inventory.** Dining picks the smallest free table under
  `lockForUpdate`; cinema runs two modes — general-admission showtimes count
  `seats_sold` and label each ticket, while showtimes with a `seat_layout`
  generate one `cinema_showtime_seats` row per seat and require the exact
  seat codes, rejecting duplicates, taken seats and quantity mismatches under
  the same lock; tours increment `participants` on a locked departure; wellness
  counts confirmed appointments against the service capacity.
- **Waitlist and watchlist.** Members can watch movies (`cinema_watchlist_entries`)
  and join the waitlist of a sold-out showtime (`cinema_waitlist_entries`).
  When a cancellation returns seats, waiting members are notified
  (`cinema.waitlist_open`) in order, and a purchase converts their entry.
  Cancelling a showtime closes the waitlist and notifies entrants.
- **Money.** The guest wallet is debited into the vertical's clearing account
  (`dining_clearing`, `cinema_clearing`, `tour_clearing`,
  `wellness_clearing`). On completion/settlement the provider is credited the
  total minus `ATUTU_*_PLATFORM_FEE_BPS` (dining 8%, cinema 10%, tours 12%,
  wellness 15%) and the platform keeps the fee. Ledger reasons are
  `dining_payment|refund|earning|fee`, `cinema_*`, `tour_*` and `wellness_*`.
- **Refunds.** Dining refunds the deposit in full up to
  `ATUTU_DINING_REFUND_FREE_HOURS` (4h) before the seating; cinema refunds
  fully before `ATUTU_CINEMA_REFUND_FULL_HOURS` (24h) and 50% before
  `ATUTU_CINEMA_REFUND_PARTIAL_HOURS` (2h); tours refund fully before
  `ATUTU_TOURS_REFUND_FREE_HOURS` (72h) and 50% before
  `ATUTU_TOURS_REFUND_PARTIAL_HOURS` (24h); wellness refunds fully before
  `ATUTU_WELLNESS_REFUND_FREE_HOURS` (12h). Admins can force a full refund.
- **Scheduling.** Dining slots come from `ATUTU_DINING_OPEN_TIME`/`CLOSE_TIME`
  and `SLOT_MINUTES`; wellness slots from each venue's open/close times plus
  service duration; `ATUTU_*_ADVANCE_DAYS` caps how far ahead members can
  book. Cinema showtimes derive `ends_at` from the movie duration (+15 min)
  and reject overlapping screenings on the same screen. `php artisan
  cinema:showtime-reminders` (scheduled every 30 minutes) reminds paid ticket
  holders before their screening and records `reminder_sent_at` so a showtime
  is only reminded once.

Seeders `DiningSeeder`, `CinemaSeeder`, `TourSeeder` and `WellnessSeeder`
seed published demo content, and `MiniAppsSeeder` registers the four mini
apps. `CinemaSeeder` creates two venues and eight showtimes, including
reserved-seat layouts and a sold-out screening for waitlist testing. Cinema
coverage lives in `tests/Feature/CinemaModuleTest.php` (seat maps, waitlists,
watchlists, provider operations, settlement, reminders, admin actions) and
`tests/Feature/BookingModulesTest.php`; the admin pages render under
`tests/Feature/AdminPanelSmokeTest.php`.

## Live sports hub

Atutu films no match. `app/Modules/Live` is a shelf of somebody else's schedule:
an operator (or the importer) lists a fixture, points it at the feed its
broadcaster already publishes, and the hub gives members one running order with a
play button on every row it is allowed to press. Football, basketball, boxing,
MMA, UFC, lethwei, esports, tennis, cricket and `other` share one model, so a
title fight and a league match render from the same card — combat rows carry
rounds or a decision in `result_note` instead of a scoreline.

| Method | Path | Body / query | Response |
| --- | --- | --- | --- |
| `GET` | `/api/v1/live` | `sport?` (`all` + the ten sports), `limit?` (1–50, default 20) | `{data: {sports, live[], upcoming[], results[], featured[]}}` — the on-air row, then the last seven days of results, then up to five pinned fixtures; cached 60s, no token read |
| `GET` | `/api/v1/live/{match}` | slug, optional bearer token | One match: `viewer` facts and access decision merged with `card`. `playback_url` is present only when the caller may press play; `404` unless published; never cached |
| `POST` | `/api/v1/live/{match}/watch` | `kind?` (`watch`/`replay`) | `202` `{counted, views_count, watching_now, kind}`; `403` with `error.code` naming the reason when the door is closed |

The split between the three calls is the whole security story. The fixture list is
what a broadcaster advertises, so it is public and cacheable. What one viewer may
play is not, so the match page and the watch ping read a bearer token only to
decide the door (`access: members` needs an active membership tier) and are
excluded from the cache — otherwise a simulcast's feed address would be served to
the next caller from a cached body. Feed URLs are validated `https://` on write and
only `youtube`, `facebook`, `hls` and `embed` kinds are embedded; Atutu never
re-hosts a broadcaster's bytes.

`state` is derived, not stored: `none` → `scheduled` → `live` → `result` →
`replay` from `starts_at`, `ends_at`, `status` and whether a feed exists, so an
operator cannot publish a match that claims to be live at 3am. Viewer counts dedupe
per person: the same viewer is not recounted inside `view_window_minutes`
(default 30), while `watching_window_minutes` (default 5) is how long a touch keeps
a head "in the room" for the concurrent `watching` figure. Anonymous counts are
stored as a salted `sha256` of the IP (`ip_hash`), never the IP itself.

- **Admin console.** `/admin/live` lists and filters the card; **New fixture**
  needs only `title`, `sport` and `starts_at` (`title_myanmar`, `competition`,
  `stage`, `contestant_a`/`_b`, `venue`, `city`, `timezone`, `ends_at`,
  `cover_image_url` and `booking_event_id` are optional). A second panel sets the
  door and the camera: `feed_url`, `replay_url`, `feed_kind`, `broadcaster_name`,
  `access`. Status moves `draft → published → archived`, and publishing refuses a
  match with no kickoff or no feed. Per-match actions also post a `score`, pin the
  row to the top of the hub (`feature`) and delete it.
- **Importer.** `atutu.live_hub.import` reads `file` (`resources/live/fixtures.json`)
  or `url`, and a remote host must be named in `ATUTU_LIVE_IMPORT_HOSTS` before it
  is fetched. `php artisan live:import-fixtures` is scheduled twice a day (05:25 and
  17:25) and takes `--source`, `--path`/`--url`, `--limit` and `--dry-run`. An import
  writes only the columns a schedule actually knows — kickoff, sides, venue, the
  broadcaster's address — so it never overwrites a score, a featured pin or a state a
  person chose. A fixture is recognised by a slug built from its own identity, so the
  same feed read twice is a no-op, and a row an operator deleted stays deleted.
  Kickoffs outside `ATUTU_LIVE_IMPORT_MAX_DAYS` (default 21) are refused. A listing
  that arrives with a feed address publishes itself unless
  `ATUTU_LIVE_IMPORT_AUTO_PUBLISH=false`; one without a feed waits as a draft,
  because a card nobody can watch is not a launch.
- **Config.** `atutu.live_hub.enabled` (`ATUTU_LIVE_HUB_ENABLED`) plus the limits
  above. Do not confuse it with `atutu.live`, which is the second-screen wall for a
  bookable event's own broadcast (`Events`/`Bookings`).
- **Data.** `live_matches`, `live_view_events`
  (`database/migrations/2027_03_15_000001_create_live_hub_tables.php`).
  `LiveSeeder` ships seven demo fixtures across four sports with score, timeline
  and view rows.
- **Client.** The launcher tile `live` (accent `#E8112D`, position 43) opens the
  hub; `live-match` is the second screen. The match page subscribes to the channel
  the server hands it — `realtime_channel`, i.e. `private-live.{id}.air` — and only
  when it holds a token. `routes/channels.php` authorises that channel through the
  same door as playback, so a members-only feed cannot leak its scoreboard to a
  guest who never cleared the gate.

## Shorts

`app/Modules/Shorts` is the vertical clip feed — TikTok/YouTube-shorts shaped, for
creators who publish from the phone in their hand. Browsing is public because a
clip is how a creator is found; the audience rule travels with the *bytes*, so
`GET /api/v1/shorts/media/{short}` re-checks visibility on every request instead of
handing out a URL that outlives a follow.

| Method | Path | Body / query | Response |
| --- | --- | --- | --- |
| `GET` | `/api/v1/shorts` | `rail` (`for-you`, `trending`, `topic`, `following`, `creator`, `mine`), `topic?`, `creator_id?`, `page?` (1–200), `limit?` (≤50) | `{data: Short[], rail, page, per_page, has_more, total}` — `following`/`mine` need a token |
| `POST` | `/api/v1/shorts` | multipart `video` (≤ `atutu.shorts.video_max_kb`, ≤ `max_duration_seconds`), `poster?`, `caption?` (≤500), `topic?`, `duration_seconds`/`width`/`height`, `visibility` (`public`/`followers`/`private`), `allow_comments?` | Short (`201`) |
| `GET` | `/api/v1/shorts/{short}` | optional bearer | One clip with the caller's `liked`/`following` flags |
| `PATCH` / `POST` `{short}/edit` | `/api/v1/shorts/{short}` | same fields, minus the video | Short (author only; the `POST` alias exists for HTML forms) |
| `DELETE` | `/api/v1/shorts/{short}` | – | `204` (author only; media is purged with the row) |
| `GET` | `/api/v1/shorts/media/{short}` | `Range?` | `206`/`200` video bytes, audience-gated, cache-private |
| `POST` | `/api/v1/shorts/{short}/view` | `completed?` | `202`; deduped per viewer inside `view_window_minutes` |
| `POST` / `DELETE` | `/api/v1/shorts/{short}/like` | – | `{liked, likes_count}` |
| `GET` | `/api/v1/shorts/{short}/comments` | `before_id?`, `limit?` (≤50) | `{data, has_more, total}` — a flat list, newest first |
| `POST` | `/api/v1/shorts/{short}/comments` | `body` (≤ `atutu.shorts.comment_max`) | Comment (`201`); a clip with `allow_comments` off answers with a validation error on `body` |
| `DELETE` | `/api/v1/shorts/{short}/comments/{comment}` | – | `204` (comment author or clip author) |
| `POST` | `/api/v1/shorts/{short}/share` | `conversation_id?` | `{short_id, url, text, shares_count}` — the URL is Atutu's own `/web/?short={id}` page, never a copy of the file. With a conversation the reply also carries `shared_to_chat` and `chat_message`, sent through the `chat.share` capability |
| `GET` | `/api/v1/shorts/creators/{creator}` | `page?`, `limit?` | Profile + that creator's clips, counters included |
| `POST` / `DELETE` | `/api/v1/shorts/creators/{creator}/follow` | – | `{following, followers_count}` |
| `POST` | `/api/v1/shorts/{short}/tip` | `amount` (integer ≥ 1), `message?` (≤255), `anonymous?` | `201` `{data: {id, short_id, gross, fee, net, currency, anonymous, message, at}, balance}` |
| `GET` | `/api/v1/shorts/creator/earnings` | – | The creator's own desk: `{data: {currency, wallet_balance, lifetime_earned, tips: {earned, earned_today, count}, play_bonus: {paid, pending, rate, daily_cap, currency}, recent_tips[], terms, clips, tips_enabled, bonus_enabled}}` |

A view is counted once per viewer per window, and anonymous views keep only a
salted `sha256` `ip_hash`. Feeds are rail-shaped rather than one infinite
query: `for-you` weights recency against engagement, `trending` needs a window of
views, `following`/`creator`/`mine` are the author-centric lists, and `mine` is the
only rail that returns `private` clips.

Tips and the play bonus are the creator-economy half of the module
(`atutu.shorts.tips_enabled`, `tip_min`/`tip_max`, `tip_fee_bps`,
`play_bonus_enabled`/`play_bonus_per_view`/`play_bonus_daily_cap`). A tip moves the
fan's ATT to the creator the moment it is accepted, with `tip_fee_bps` retained by
the platform; the play bonus is a rate per completed play funded from platform
revenue and capped daily so it can never mint ATT. Both live in
`2027_03_20_000001_create_short_creator_earnings_tables.php`. Creator
monetisation was a direction chosen for this module on 2026-11-19 (with fixture
auto-import, verifying the screens in a real browser, and writing the vision
down), so it ships gated rather than assumed on — switch
`ATUTU_SHORTS_TIPS_ENABLED` off to keep Shorts unpaid. The server
answers the question a button asks: a clip carries `tip_terms`
(`min`/`max`/`fee_bps`/`suggested`) only when its reader may tip — feature on and
somebody else's clip — so a client never invites a doomed request.

- **Admin.** `/admin/shorts` lists clips and creators, opens one clip, streams its
  media through the server (so a reviewer sees what a member would) and hides or
  restores it — `hidden_at`/`hidden_reason`, never a delete, so an appeal still has
  the row behind it. The creators table reads the ledger rather than a counter: tips
  and net earned from `short_tips`, settled and still-owed play bonus from
  `short_play_bonuses`, so an admin never sees a figure the wallet disagrees with.
- **Data.** `shorts`, `short_likes`, `short_comments`, `short_follows`,
  `short_view_events` (`2027_03_15_000002_create_shorts_tables.php`). The `tags`
  column is reserved for a later hashtag pass: publish and update accept one
  `topic` string today. Media goes to `atutu.shorts.media_disk`; a private disk
  plus the audience-checked media route is what keeps a `followers` clip out of a
  public CDN.
- **Config.** `atutu.shorts.enabled` (`ATUTU_SHORTS_ENABLED`), caption/comment
  ceilings, `video_max_kb` (default 50 MB), `max_duration_seconds` (180),
  `feed_limit`, `feed_comments` (preview comments inlining) and the throttle names
  `shorts-writes` / `shorts-comments` / `shorts-views` / `shorts-tips`.
  `ShortsSeeder` publishes ten demo clips with likes, comments and follows.
- **Client.** The launcher tile `shorts` (accent `#111827`, position 44) opens the
  feed; `short-creator` is the upload desk. Both are reachable by deep link, and the
  notification router maps Shorts activity onto those two screens. In `/web/` the
  clip rail carries a Tip button between comments and share, whose sheet previews
  both sides of the fee ("leaves your wallet" / "reaches the creator") before it
  posts, and an owner-only **Earnings** link opens the desk from
  `/api/v1/shorts/creator/earnings` — including the play bonus the platform still
  owes until revenue covers it.

## Moments

Moments follow WeChat rules: a friends-only timeline that never expires at the
post level. "Friends" means the two users have matched each other in their
address books; a one-way contact is not enough. Instead, each profile exposes a
visibility window (`3`, `30`, `180` days, or `0` for all time) through
`moments_visible_days`.

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/moments` | `before_id?`, `limit?` | `{data: Moment[], has_more}` |
| `POST` | `/api/moments` | `body?` (max 2000), `visibility?` (`public`/`private`/`partial`/`exclude`), `audience_user_ids?`, `remind_user_ids?`, `media[]?` (up to 9 photos or 1 video), `media_width[]?`, `media_height[]?`, `location_name?`, `location_lat?`, `location_lng?` | Moment (`201`) |
| `GET` | `/api/moments/{id}` | – | Moment (visible to the caller only) |
| `DELETE` | `/api/moments/{id}` | – | `204` (author only, soft delete) |
| `POST` | `/api/moments/{id}/pin` | – | `{pinned: true}` (author only) |
| `DELETE` | `/api/moments/{id}/pin` | – | `{pinned: false}` (author only) |
| `POST` | `/api/moments/{id}/like` | – | `{liked: true, likes_count}` |
| `DELETE` | `/api/moments/{id}/like` | – | `{liked: false, likes_count}` |
| `GET` | `/api/moments/{id}/comments` | `after_id?`, `limit?` | `{data: Comment[], has_more}`, oldest first |
| `POST` | `/api/moments/{id}/comments` | `body` (max 1000), `parent_id?` | Comment (`201`) |
| `DELETE` | `/api/moments/{id}/comments/{commentId}` | – | `204` (comment author or moment author; replies go too) |
| `GET` | `/api/users/{id}/moments` | `limit?` | `{data: Moment[]}`, pinned first |

Audience rules: `public` is every friend, `private` is the author only,
`partial` shares with the listed friends and `exclude` shares with every friend
except the listed ones. The audience list must contain mutual friends. `remind_user_ids`
sends a `moment.mention` notification and may only name friends who can see the post.

Interaction visibility matches WeChat: a viewer sees likes and comments from the
author, themselves and mutual friends only, plus replies addressed to them.
Deleting a comment also deletes its replies. There are no view counts or viewer
lists. Removed moments are soft-deleted for moderation and permanently purged
with their media after 30 days (`moments:purge-deleted`).

## Notifications

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/notifications` | `unread?`, `before_id?`, `limit?` | `{data: Notification[], has_more, unread_count}` |
| `GET` | `/api/notifications/{id}` | – | Notification, marked read |
| `GET` | `/api/notifications/unread-count` | – | `{unread_count}` |
| `POST` | `/api/notifications/read-all` | – | `{updated, unread_count: 0}` |
| `POST` | `/api/notifications/{id}/read` | – | Notification |
| `DELETE` | `/api/notifications/{id}` | – | `204` |

Notifications are per-user and private (`404` for another account). Types
currently include `message`, `call`, `order.paid`, `order.status`,
`order.cancelled`, `wallet.adjusted`, `payment.refunded`, `moment.removed`,
`moment.like`, `moment.comment`, `moment.reply`, `moment.mention`,
`trip.approaching`, `trip.arrived`, `report.created`, `report.reviewed`, the ad
lifecycle types (`ad.submitted`,
`ad.live`, `ad.approved`, `ad.rejected`, `ad.paused`, `ad.resumed`,
`ad.completed`, `ad.cancelled`) and admin broadcasts. Message and call
notifications are created by event listeners; failures are logged and never
block the originating API write.

Every notification carries a `target` object telling the app which screen to
open on tap: `{screen, params}`. Screens are `chat`, `call`, `order`,
`library`, `wallet`, `vendor`, `business`, `membership`, `mingalarpar`, `job`,
`marketplace`, `trade`, `moment`, `trip-alerts`, `report`, `course`, `ad`, the HireMe screens
(`hire_request`, `hire_offer`, `hire_session`, `hire_invoice`,
`hire_profile`, `hire_review`), and `notifications` for system/admin
announcements. `params` holds the IDs the screen needs (e.g.
`conversation_id`/`message_id` for chat, `order_id` for orders). Clients should
use `target` instead of hardcoding a type-to-screen table, and fall back to the
inbox when `screen` is `notifications`.

## Push notifications

Push runs through the `PushSender` contract (`log` by default, `fcm` for
Firebase HTTP v1). The message listener respects user preferences and per-chat
mutes:

- `users.push_notifications = false` skips every push for that account.
- `users.push_previews = false` sends a generic `New message` / `New messages`
  body instead of the message text.
- Conversations muted until the future are skipped.

Notification payloads carry `data.type`, `data.conversation_id`, and
`data.message_id` so taps deep-link straight into the chat. FCM senders
request a service-account access token, retry once on `401`, record
`last_sent_at` on success, and store failures in `device_tokens.last_error` /
`last_error_at`. Tokens rejected as `404`, `UNREGISTERED`, or
`SENDER_ID_MISMATCH` are deleted automatically.

## Observability and webhooks

`GET /api/health` reports `status` (`ok`/`degraded`), active drivers, and
boolean `checks` for database, cache, queue, storage (write/read/delete probe),
broadcast, SMS, and push. It returns `503` when any check fails, so it works as
a load-balancer readiness probe.

Outbound webhooks are queued, HMAC-SHA256 signed (`X-Atutu-Signature`), and
recorded in `webhook_deliveries` with status, attempts, response code, error,
and payload. Configure endpoints with `WEBHOOK_ENDPOINTS`:

```json
[{"url": "https://example.com/hook", "secret": "…", "events": ["message.created"]}]
```

Omit `events` to receive every event. Admins can inspect the delivery log at
`/admin/webhooks` and re-queue a failed delivery; retries are refused when the
endpoint is no longer configured and are written to `audit_logs`.

## AI provider

Google Gemini is the platform-wide default AI provider, and seven others can
take its place. Every provider is configured in
**Settings → Integrations**, which shows one section per provider (API key,
model, base URL, timeout) and keeps each saved key encrypted in the `settings`
table, overriding the environment default; leaving a key blank keeps the
current one, so switching providers does not lose the keys saved for the
others. The same list drives `services.ai.*` and `AI_DRIVER`, so a provider is
never offered in the console without a config block behind it. Groq, Mistral,
DeepSeek, xAI and Ollama speak the OpenAI chat-completions format and share
that client, which also means an OpenAI-compatible gateway can be pointed at
any of them; Ollama is keyless for local servers. Modules resolve
`App\Modules\Integrations\Ai\Contracts\AiClient` from the container and call
`generate(string $prompt): string`; the `disabled` driver refuses with a clear
error instead of fabricating output. Note: vendor APIs reject requests from
unsupported regions (`User location is not supported for the API use`) — route
that provider's base URL through a proxy in a supported region if the server is
blocked.

### AI layout automation

`ai:layouts:generate` (scheduled hourly, gated by `ATUTU_AI_LAYOUT_ENABLED`)
asks the provider for three layouts through the `generateJson(prompt)` contract
(JSON-mode `responseMimeType`, rule-validated, template fallback on any
failure): a featured business's public page block order (stored on
`businesses.page_layout` and exposed in the business payload), the platform
theme palette (written to Settings → Theme when applying is on), and a cinema
screen's seating grid (applied through `CinemaTicketingService::generateSeats`
only to empty, unsold showtimes). Applying is off by default — suggestions are
stored on `ai_layout_requests` until `ATUTU_AI_LAYOUT_APPLY` (or the Settings
toggle) is on, and `--enqueue`/`--refresh` regenerate a single subject on
demand. The run budget is `ATUTU_AI_LAYOUT_MAX_PER_RUN` calls.

## Reports and moderation

| Method | Path | Body | Response |
| --- | --- | --- | --- |
| `GET` | `/api/reports` | – | `{data: Report[]}` (the caller's reports) |
| `POST` | `/api/reports` | `target_type` (`user`/`message`/`moment`/`conversation`), `target_id`, `category`, `description?` | Report (`201`) |

Categories: `spam`, `harassment`, `scam`, `abuse`, `impersonation`, `fraud`,
`inappropriate_content`, `other`. Self-reports, missing targets and duplicate
open reports are rejected with `422`; reports for content the caller cannot see
return `404`. New reports notify every active admin. Admins resolve or dismiss
from `/admin/reports/{id}` with an optional note, moment deletion or account
ban; the reporter receives a `report.reviewed` notification and the action is
audited.

## Realtime (Reverb)

The Flutter app connects to `ws://127.0.0.1:8080/app/atutu-key` (Pusher protocol
7). Channel authorization uses the bearer token:

```
POST /api/broadcasting/auth
Authorization: Bearer <token>
Form: socket_id=1234.5678&channel_name=private-user.11
→ { "auth": "atutu-key:…" }
```

Channels:

- `private-conversation.{conversationId}` – participants only.
- `private-user.{userId}` – that user only.

Events:

| Event | Channels | Payload |
| --- | --- | --- |
| `message.sent` | conversation + every participant's user channel | `{message: Message}` |
| `message.edited`, `message.updated`, `message.reaction` | conversation channel | `{message: Message}` |
| `message.deleted` | conversation channel | `{conversation_id, message_id}` |
| `messages.read` | conversation channel | `{conversation_id, user_id, last_read_message_id, read_at}` |
| `messages.delivered` | conversation channel | `{conversation_id, user_id, last_delivered_message_id, delivered_at}` |
| `typing` | conversation channel | `{conversation_id, user: {id, name}, expires_at}` |
| `conversation.updated`, `conversation.removed` | conversation channel | `{conversation_id}` |
| `conversation.settings` | conversation channel | `{conversation_id, settings}` |
| `conversation.pinned` | conversation channel | `{conversation_id, pinned_message, pinned_at}` |
| `call.started` | callee user channel | `{call: Call}` |
| `call.answered` | participant user channels | `{call: Call}` |
| `call.signal` | recipient user channel | `{call_id, conversation_id, from_user_id, to_user_id, type, payload}` |
| `call.ended` | participant user channels | `{call: Call, ended_by}` |
| `notification.created` | recipient's user channel | `{notification: Notification}` |

`notification.created` is emitted by `NotificationService` for every persisted
in-app notification. Bulk sends above 50 recipients broadcast a payload-less
ping, so clients should call `GET /api/v1/notifications` when `notification` is
absent. `message.sent` is delivered to both the conversation channel and each
user channel. Clients should deduplicate by message `id` (at-least-once
delivery).
Broadcast failures are logged and never fail the API write; keep
`php artisan reverb:start` running for realtime delivery.

## Markets and multi-country

Atutu runs as one global deployment: every record and request is tagged with a
country and (optionally) a city, but there is a single database and API surface.
Myanmar, Thailand, Singapore and Malaysia ship seeded out of the box; add more
by inserting `countries` / `cities` rows and re-running the reference seeders.

### Reference data

- `countries` – ISO alpha-2 `code` (route key), names, `dial_code`,
  `currency_code`, timezone, default locale, supported `locales` JSON, active
  flag and ordering.
- `cities` – `country_code` + unique `slug`, names, coordinates, optional
  timezone, active flag and ordering. Foreign key cascades from `countries`.
- `users.country_code` / `users.city_id` – the user's preferred market, edited
  through `PATCH /api/v1/me` (validated against active rows; setting a city
  derives its country).
- `currencies` / `exchange_rates` – currency metadata (symbol, `minor_units`)
  and dated FX pairs. `php artisan db:seed --class=MarketsSeeder` is idempotent;
  `ExchangeRateSeeder` and `CurrencySeeder` run from `DatabaseSeeder`
  (`exchange_rates` sample data is local/testing only).

### Resolution and currency

`ResolveMarket` middleware runs on every API request and fills a request-scoped
`MarketContext`. Resolution order:

1. `X-Atutu-Country` / `X-Atutu-City` headers (unknown or mismatched values 422);
2. the authenticated user's `country_code` / `city_id` (or `location_city` text);
3. the phone dial code (`+66…` → Thailand);
4. `config('markets.default_country')`.

Locale comes from `Accept-Language` when the country supports it, then the
country's default locale, then `ATUTU_DEFAULT_LOCALE`.

The same middleware overlays the market currency onto every module's currency
config key (`config('markets.currency_config_keys')`), so wallet, payments,
shop, bills, memberships and other modules quote the request's currency without
per-module code. When the `countries` table is unavailable the resolver falls
back to `ATUTU_CURRENCY`, preserving the original single-market behavior.

Wallets stay single-currency per user; the ledger `currency` column records the
wallet's currency on every leg. Cross-currency wallet moves are rejected, and
conversions go through `CurrencyService::convert`, which scales by
`minor_units` (ATT has 0, THB/SGD/MYR/USD have 2) and may invert a stored pair
when `ATUTU_FX_ALLOW_INVERSE` is enabled. System contra accounts for non-base
currencies use suffixed codes (`escrow:THB`, `gateway:wave:THB`) so balances
never mix.

### Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/v1/markets` | Countries, cities, default country and currency |
| `GET` | `/api/v1/market` | Resolved context for the current request |
| `GET` | `/api/v1/currencies/rates?base=THB` | Latest direct rate per quote currency |

## Data model

- `users` – phone (unique), name, username (unique, lowercase), avatar, bio,
  birthday, gender, location, website, verified badge, last seen, privacy
  preferences (message, call, last seen, profile photo, read receipts), and
  push preferences (`push_notifications`, `push_previews`).
- `phone_otps` – hashed codes, expiry, attempts, consumption (pruned daily).
- `countries` / `cities` – market directory: currency, dial code, timezone,
  locales, coordinates; `users.country_code` / `city_id` store preferences.
- `conversations` – type, unique direct key, last message pointer/timestamp.
- `conversation_user` – participants, per-user `last_read_message_id` and
  `last_delivered_message_id`.
- `messages` – sender, body, type, optional `client_id` unique per sender/thread.
- `contacts` – synced address book with matched account.
- `calls` – caller, callee, status, timestamps.
- `devices` – install id, platform, hardware/app metadata, push token, owner,
  first/last seen and uninstall secret (hidden).
- `device_tokens` – per-user push tokens with `last_sent_at`, `last_error` and
  `last_error_at` delivery tracking.
- `device_events` – per-install event ledger with optional JSON properties.
- `webhook_deliveries` – outbound event, endpoint, status, attempts, response
  code, error and payload.
- `payment_methods` – tokenized methods (brand, last4, expiry, default, status).
- `payments` – gateway, reference, amount, currency, status, optional
  polymorphic subject and metadata.
- `wallets` / `wallet_transactions` – balances plus a double-entry ledger. User
  wallets (`type=user`) share the table with contra accounts (`type=system`:
  gateway, escrow, platform revenue, shop clearing, adjustments). Every movement
  writes two legs linked by `entry_group` and reciprocal `counterparty_wallet_id`,
  so `sum(wallets.balance)` stays at zero. Rows keep the reason, `balance_after`
  and an optional polymorphic reference.
- `shop_categories`, `products` – catalog with soft deletes, stock and price.
- `vendors` – seller shop profile with logo, description, address/city and
  private payout method/account details, plus status and commission controls.
- `cart_items`, `orders`, `order_items`, `order_events` – cart, immutable order
  lines and the status timeline, with discount snapshots on the order.
- `coupons`, `coupon_redemptions` – promo codes, total/per-user limits, scope and
  the per-order redemption ledger.
- `discounts` – automatic, priority-ordered cart discounts.
- `membership_plans`, `membership_subscriptions` – wallet-paid plans and the
  subscription lifecycle (active, cancelled, expired).
- `loyalty_accounts`, `loyalty_transactions` – point balances, lifetime totals
  and the append-only earn/redeem/refund/reverse ledger.
- `moments`, `moment_media`, `moment_audience`, `moment_reminders`,
  `moment_reactions`, `moment_comments` – friends-only posts, ordered media,
  audience lists, mentions and flat interactions.
- `user_notifications` – per-user in-app notification feed.
- `job_shares` / `job_share_rewards` – share tokens, click/application/hire
  counters, and the per-payee reward rows (unique per application and user).
- `job_teams` / `job_team_members` – crew profiles, invite codes, owner and
  membership status (`active`/`left`).
- `job_companies` / `job_company_follows` – company pages (slug, branding,
  industry, size, `business_id`, `verified_at`) and follows with a per-follower
  `notify` flag. `job_postings.job_company_id` points at the page.
- `job_candidate_profiles` / `job_candidate_experiences` /
  `job_candidate_educations` – one profile per user (headline, skills, links,
  salary expectations, `open_to_work`, `is_discoverable`, resume path) plus work
  and study history; experiences can reference a `job_companies` row.
- `job_recent_views` – the viewing history that feeds recommendations and the
  "recently viewed" facet exclusion.
- `job_screening_questions` / `job_application_answers` – employer questions on
  a posting (`text`, `choice`, `yes_no`) and the answer stored per application.
- `job_saved_searches` – a saved filter set (`filter_rules` JSON) with `notify`
  and `last_seen_at` for the "new since you looked" counter.
- `income_profiles` – opt-in public income profile (headline, streams, monthly
  goal, currency, `is_public`, `show_amounts`); earnings themselves are always
  derived from `wallet_transactions`.
- `live_matches` – one broadcastable fixture: `slug` (unique), `title`/`title_myanmar`,
  `sport`, `competition`, `stage`, `contestant_a`/`_b`, `venue`, `city`,
  `timezone` (default `Asia/Yangon`), `starts_at`/`ends_at`, `status`
  (`draft`/`published`/`archived`), `feed_kind` + `feed_url`/`replay_url` (https
  only) + `broadcaster_name`, `access` (`free`/`members`), `score_a`/`score_b` +
  `result_note`, `cover_image_url`, `is_featured`, optional `booking_event_id`,
  denormalised `views_count`, `created_by`.
- `live_view_events` – per-play pings with `viewer` (`watch`/`replay`),
  `viewed_at` and a salted `ip_hash`; the dedupe windows are queries, not columns.
- `shorts` – one vertical clip: `user_id`, `video_path`/`video_mime`/`video_size`,
  `poster_path`, `caption` (500), `topic` (60) + `tags` JSON, `duration_seconds`,
  `width`/`height`, `visibility` (`public`/`followers`/`private`),
  `allow_comments`, the denormalised `views_count`/`likes_count`/`comments_count`/
  `shares_count`, `is_featured`, and `hidden_at`/`hidden_reason` for moderation
  (soft-deleted rows keep their media until the purge runs).
- `short_likes` / `short_comments` / `short_follows` – unique per pair; comments
  are a flat list (`body`, no threading), and `short_follows`
  (`follower_id`/`followed_id`) is the `following` rail's source.
- `short_view_events` – one play per row with `completed`, a nullable `user_id`
  and a nullable salted `ip_hash` (64-hex sha256, never a raw IP). The
  `(short_id, user_id, created_at)` index is what the dedupe window reads.
- `short_tips` / `short_play_bonuses` – creator earnings: a tip is a wallet move
  with `amount`, `fee_amount` and `creator_amount`; a bonus row is the funded
  per-play accrual, capped per creator per day and unique per (clip, viewer)
  window so a replay cannot be paid twice.
- `award_editions` / `award_categories` / `award_nominees` – the ceremony: an
  edition owns categories, a category owns the shortlist (`position`, the
  `votes_count`/`nominations_count`/`supports_count` counters and `jury_score`).
  A nominee row is a ballot line, not a member's filing; `award_application_id`
  says which filing put it there and `subject_user_id` is the person the award is
  about, which is who a win notifies.
- `award_rounds` – the phases inside an edition (`nomination`/`vote`/`final`) with
  their windows, free allowance, `votes_per_att` boost pricing and lock/reveal times.
- `award_applications` – the one entry point for every awards filing across every
  mini-app: `entry_type` (`self`/`nominee`), `vertical`, the review `status`, the
  separate `processing_status`, `eligibility_status` plus the `eligibility_snapshot`
  a decision can be replayed from, `decision_code`, `revision`/`parent_id` for a
  corrections round, and `subject_signature`/`subject_lock` so one live self-entry
  holds one subject.
- `award_eligibility_rules` – the published conditions, scoped
  `global`/`vertical`/`edition`/`category` against a closed `rule_key` vocabulary,
  narrowest scope winning per key. Nothing gates an entry that is not a row here
  (or a config floor).
- `award_application_documents` / `award_application_events` /
  `award_application_supports` – evidence with a `kind` and review state, the
  append-only timeline a member reads as their progress, and secondings (unique per
  member per entry, so a campaign cannot inflate "most nominated").
- `award_recognitions` – what a winner receives: certificate, badge and points
  rows, one per winner per kind, with a `verification_code` a third party checks.
- `award_votes` / `award_jury_scores` / `award_results` – ballots (unique per
  round/member/nominee/source/`vote_day`, which is the free allowance expressed as
  an index, plus a per-member idempotency key), jury weights, and the sealed result
  rows a ceremony reveals one category at a time.
- `reports` – polymorphic reports with status, reviewer and resolution note.
- `personal_access_tokens` – Sanctum tokens.

## Production checklist

- Set `APP_DEBUG=false`, a strong `APP_KEY` and `REVERB_APP_SECRET`, and
  restrict `CORS_ALLOWED_ORIGINS`.
- Terminate TLS and use `wss`/`REVERB_SCHEME=https` publicly.
- Implement `App\Services\Sms\SmsSender` for a real gateway and bind it via
  `SMS_DRIVER`.
- Implement `App\Modules\Payments\Contracts\PaymentGateway` for a live payment
  provider and set `ATUTU_PAYMENT_DRIVER`; keep the mock driver for local work.
- Store moment/shop media on durable shared storage (`ATUTU_MEDIA_DISK`) and
  point product/moment URLs at the public CDN.
- Schedule `php artisan schedule:work` (prunes expired OTPs; run queued
  notification/push work if you move listeners onto a queue).
- Configure queue workers if you later switch broadcasts or jobs to queues.
- Rotate Sanctum tokens / set an expiry via `config/sanctum.php` if needed.
- For push, allocate an FCM service account, set `PUSH_DRIVER=fcm` plus
  `FCM_CREDENTIALS_PATH` or `FCM_CREDENTIALS_JSON`, and alert on
  `device_tokens.last_error`.
- Set `WEBHOOK_ENDPOINTS` with strong per-endpoint secrets; consumers should
  verify `X-Atutu-Signature` and deduplicate by the payload `id`.
- Back up the database and monitor `storage/logs/laravel.log` for broadcast
  warnings and failed SMS deliveries.

---

## Module index

Every number in this table was derived from the tree and the live route list on
2026-12-18 (HEAD `fd903f4`), not copied from prose. `Models`, `Ctl` and `Console` count
files under `app/Modules/<Module>/{Models,Http/Controllers,Console/Commands}`, `Routes`
counts `php artisan route:list` entries whose controller lives in that module (with the
`/api/v1` subset), `Tests` counts references to the `App\Modules\<Module>` namespace
inside `tests/`, `Mini-app` means a `Support/Manifests/*.php` exists, and `config` means a
top-level `config/atutu.php` key exists. The `Calls` row is the exception: it was derived
on 2026-12-19 from this tree, so it counts the recording vertical the totals below do not.

Repo totals: **73 modules · 469 models · 319 module controllers · 76 console commands ·
4,397 routes (1,713 `/api/v1`, 870 `admin/*`, 3,485 module-owned) · 283 migrations ·
389 tables in `atutu` · 46 seeders · 323 test files · 433 Blade views · 45 mini-apps**.

| Module | Models | Ctl | Console | Routes | Tests | Mini-app | config |
|---|---:|---:|---:|---:|---:|---|---|
| Accounting | 25 | 22 | 4 | 231 (115 api) | 36 | - | - |
| Ads | 3 | 2 | 1 | 22 (11 api) | 5 | yes | yes |
| Analytics | 0 | 0 | 0 | 0 (0 api) | 1 | - | yes |
| Applications | 4 | 0 | 0 | 0 (0 api) | 9 | - | yes |
| Assistant | 2 | 2 | 0 | 7 (2 api) | 13 | - | - |
| Auth | 2 | 2 | 0 | 22 (7 api) | 25 | - | yes |
| Authorization | 6 | 0 | 0 | 0 (0 api) | 15 | - | - |
| Awards | 13 | 4 | 0 | 58 (29 api) | 63 | yes | yes |
| Bills | 4 | 1 | 0 | 18 (9 api) | 7 | yes | yes |
| Bookings | 9 | 6 | 1 | 64 (32 api) | 34 | yes | yes |
| BusinessAccounts | 5 | 4 | 4 | 56 (28 api) | 17 | yes | - |
| Calls | 2 | 2 | 2 | 34 (17 api) | 23 | yes | yes |
| Chat | 5 | 6 | 1 | 74 (37 api) | 67 | yes | - |
| Cinema | 8 | 5 | 1 | 58 (29 api) | 21 | yes | yes |
| Contacts | 1 | 1 | 0 | 8 (4 api) | 6 | - | - |
| Crm | 12 | 12 | 0 | 130 (65 api) | 22 | - | - |
| Delivery | 7 | 5 | 0 | 65 (32 api) | 14 | yes | yes |
| Desk | 4 | 7 | 1 | 52 (26 api) | 7 | - | - |
| Devices | 3 | 1 | 1 | 16 (8 api) | 13 | - | yes |
| Dictionary | 3 | 1 | 1 | 18 (9 api) | 12 | yes | yes |
| Dining | 3 | 2 | 0 | 24 (12 api) | 6 | yes | yes |
| DocScan | 8 | 9 | 1 | 100 (50 api) | 42 | yes | yes |
| Donations | 4 | 4 | 1 | 48 (24 api) | 22 | yes | yes |
| Economy | 1 | 3 | 0 | 14 (7 api) | 10 | yes | yes |
| Expo | 8 | 3 | 0 | 21 (10 api) | 7 | yes | yes |
| FlightRadar | 0 | 1 | 0 | 4 (2 api) | 1 | yes | - |
| Games | 3 | 1 | 0 | 12 (6 api) | 9 | yes | yes |
| GoldPos | 8 | 9 | 0 | 66 (33 api) | 10 | - | - |
| GrabIT | 3 | 7 | 2 | 36 (18 api) | 11 | yes | yes |
| Harvest | 2 | 0 | 2 | 0 (0 api) | 7 | - | - |
| HelpCenter | 2 | 5 | 0 | 40 (20 api) | 3 | - | - |
| HireMe | 10 | 9 | 6 | 124 (62 api) | 56 | yes | - |
| Integrations | 7 | 1 | 5 | 10 (5 api) | 56 | - | - |
| Invoices | 0 | 1 | 0 | 10 (5 api) | 5 | - | yes |
| Jobs | 23 | 10 | 1 | 188 (94 api) | 54 | yes | yes |
| Learning | 8 | 5 | 0 | 58 (29 api) | 18 | yes | yes |
| Legal | 3 | 1 | 0 | 14 (7 api) | 3 | yes | yes |
| Live | 2 | 1 | 1 | 6 (3 api) | 6 | yes | yes |
| LostFound | 2 | 2 | 1 | 44 (22 api) | 5 | yes | - |
| MarketPrices | 4 | 4 | 0 | 22 (11 api) | 24 | yes | - |
| Marketplace | 4 | 2 | 1 | 34 (17 api) | 13 | yes | yes |
| Markets | 0 | 1 | 0 | 4 (2 api) | 0 | - | - |
| Memberships | 4 | 1 | 3 | 10 (5 api) | 55 | yes | yes |
| Mindfulness | 8 | 8 | 0 | 58 (29 api) | 12 | yes | yes |
| Mingalarpar | 20 | 11 | 2 | 148 (74 api) | 49 | yes | - |
| MiniApps | 12 | 10 | 6 | 74 (37 api) | 86 | yes | - |
| Moments | 4 | 2 | 1 | 38 (19 api) | 11 | yes | yes |
| Notifications | 4 | 2 | 0 | 26 (7 api) | 44 | yes | yes |
| Organization | 6 | 0 | 0 | 0 (0 api) | 7 | - | - |
| Payments | 3 | 5 | 1 | 30 (15 api) | 25 | - | yes |
| People | 3 | 1 | 0 | 36 (18 api) | 5 | - | - |
| PointBid | 15 | 10 | 1 | 120 (60 api) | 17 | yes | yes |
| PublicServices | 2 | 1 | 0 | 8 (4 api) | 2 | yes | - |
| Reports | 1 | 1 | 0 | 6 (3 api) | 2 | yes | yes |
| Rewards | 0 | 1 | 0 | 6 (3 api) | 0 | yes | - |
| Savings | 3 | 1 | 1 | 12 (6 api) | 9 | - | - |
| Security | 1 | 0 | 3 | 0 (0 api) | 10 | - | yes |
| Settings | 1 | 1 | 1 | 4 (2 api) | 20 | - | - |
| Shared | 3 | 1 | 2 | 0 (0 api) | 18 | - | - |
| Shop | 38 | 34 | 2 | 328 (164 api) | 131 | yes | yes |
| Shorts | 7 | 3 | 1 | 38 (19 api) | 10 | yes | yes |
| Simulation | 5 | 0 | 0 | 0 (0 api) | 35 | - | yes |
| Subscriptions | 7 | 1 | 0 | 10 (5 api) | 19 | - | - |
| Suite | 12 | 13 | 0 | 132 (54 api) | 112 | yes | yes |
| Taxi | 16 | 10 | 1 | 185 (92 api) | 49 | yes | yes |
| Territory | 5 | 1 | 2 | 12 (0 api) | 12 | - | - |
| Tours | 3 | 2 | 0 | 22 (11 api) | 8 | yes | yes |
| Trade | 45 | 28 | 6 | 330 (165 api) | 96 | yes | - |
| TripAlerts | 1 | 1 | 1 | 8 (4 api) | 6 | yes | - |
| Users | 3 | 8 | 0 | 38 (19 api) | 287 | - | - |
| Wallet | 10 | 5 | 4 | 86 (43 api) | 190 | yes | yes |
| Weather | 1 | 1 | 1 | 2 (1 api) | 8 | yes | - |
| Wellness | 3 | 2 | 0 | 24 (12 api) | 6 | yes | yes |
| Workflow | 9 | 0 | 1 | 0 (0 api) | 9 | - | - |

How to read the zeros — none of them is an orphan:

- **0 routes** (`Analytics`, `Applications`, `Authorization`, `Harvest`, `Markets` partly,
  `Organization`, `Security`, `Shared`, `Simulation`, `Workflow`) means the module has no
  controllers of its own. It reaches requests through global middleware, console commands,
  Blade views, or by being imported by other modules. `Harvest` is CLI + admin-driven;
  `Simulation` is `sim:day` / `sim:seed`; `Security` and `Shared` are middleware and traits.
- **0 tests** (`Markets`, `Rewards`) is the one genuinely thin spot: those namespaces are
  never referenced from `tests/`, so their behaviour is unguarded by the suite.
- **No manifest** does not mean no admin screen: `Accounting`, `Crm`, `Desk`, `GoldPos`,
  `HelpCenter` and `Invoices` are admin/Suite surfaces rather than member mini apps.
- A handful of `app/Modules/*/Http/Controllers/` bases are `abstract` parents with concrete
  routed subclasses behind them, so the controller count is files, not endpoints.

## Mini apps

45 of the 73 modules ship a `Support/Manifests/*Manifest.php`; the registry holds 51
`mini_apps` rows. A manifest is what makes a module launchable from the member home: it
declares the tile (name, icon, accent), the screens, and the tier — `web` for a page the
shell renders, `bundle` for a downloadable offline package signed by `BundleSigner`.

| Piece | Where | What it guarantees |
|---|---|---|
| Contract | `app/Modules/MiniApps/Contracts/MiniAppModule.php` | what a module must expose to be launchable |
| Status | `Contracts/MiniAppStatusProvider.php`, `Support/BuildsTileStatus.php` | the badge a tile carries (live, closed, coming soon) |
| Icons | `Support/MiniAppIconSet.php` | the closed set of legal icon names |
| Colour | `Support/MiniAppPalette.php` | accent keys are a global namespace — a tile cannot take a colour another module owns |
| Recents | server-side, `feat(mini-apps)` | the member's recent apps survive an install, kept per account |

Before adding or renaming a tile, `MiniAppManifestTest`, `MiniAppPlatformTest`,
`MiniAppWiringTest`, `MiniAppPaletteTest` and `MiniAppAccentTest` are the guards that
fail first. Two of them pin the same number twice — `assertCount()` over
`ManifestRegistry::all()` and `assertJsonCount()` on `GET /api/v1/mini-apps/manifest` —
so a new tile must move both or the endpoint gate reads as a routing bug.

## Flows that are wrong today

Six flows that a reader would assume work, drawn as the code actually behaves. Endpoint
path parameters are spelled out in words to keep the diagrams renderable.

### 1. A floor manager flipping a booth status is unprotected

`PATCH expo desk booth status` reaches `$booth->update($validated)` with no transaction and
no row lock — `app/Modules/Expo/Http/Controllers/ExpoDeskController.php:140`. Two staff
members, or one stale phone, write the same stand and the later request wins silently.

```mermaid
flowchart LR
  A["staff member 1: mark A-12 occupied"] --> C["load ExpoBooth by route binding"]
  B["staff member 2: mark A-12 closed"] --> C
  C --> D["validate status is in STATUSES"]
  D --> E["booth->update  (no transaction, no lockForUpdate)"]
  E --> F["last write wins, no record of the loser"]
```

The sibling verticals all lock: see `DB::transaction` plus `lockForUpdate()` on the parent
then the child rows in `app/Modules/Bookings/Services/TicketSalesService.php:158-190`.

```mermaid
flowchart LR
  A["PATCH booth"] --> T["DB::transaction"]
  T --> L1["lock the ExpoEvent row"]
  L1 --> L2["lockForUpdate the booth, assert is_active"]
  L2 --> Q{"current status equals the status the client saw?"}
  Q -->|no| R["409 stale — reload the floor"]
  Q -->|yes| U["update + staff audit row"]
```

### 2. No endpoint ever assigns an exhibitor to a booth

`expo_booths.expo_exhibitor_id` is read in twelve places and written in none. Allocation —
the thing a trade fair exists to do — only happens by SQL or `ExpoSeeder`. `ExpoBooth` has
no `sold` status either (`Models/ExpoBooth.php:32-37`), although the desk controller still
describes moving "a booth from available to sold" at `ExpoDeskController.php:22`.

```mermaid
flowchart LR
  A["exhibitor applies"] --> B{"any endpoint that sets expo_exhibitor_id?"}
  B -->|none today| C["status can say occupied while the booth belongs to nobody"]
  B -->|intended| D["reserve with reserved_until + deposit, then assign on payment"]
  C --> E["floor plan, pulse and directory all read a null owner"]
```

### 3. The visitor beacon trusts the very value the rate limiter is keyed on

`expo-beacon` buckets by `ip|visitor_token` (`app/Providers/AppServiceProvider.php:379-380`)
while the page mints that token itself with `Math.random()`
(`resources/views/expo/public.blade.php` visitor token helper). A new token means a new
bucket, so the README's "rate-limited per device" is only true for a cooperative device,
and `visitorsOn()` counts `distinct visitor_token` — footfall can be inflated at will.

```mermaid
sequenceDiagram
  participant V as caller
  participant B as POST expo visit
  participant L as expo-beacon limiter
  participant D as ExpoVisit rows
  V->>L: request with fresh random visitor_token
  L->>L: key = ip|token, a new bucket every time
  V->>D: row inserted, counted as one more distinct visitor
  Note over V,D: N tokens = N x 240 requests per minute, and N "visitors"
```

Fix shape: keep the limiter keyed on IP (plus user id when present), derive the visitor
identity server-side from `hash(ip|user-agent|day)`, and cap distinct tokens per IP per day.

### 4. The hosted floor page is the one expo read that is not cached

The three JSON reads carry `cache.public:300/120/60`, but `GET expo/{slug}` — the page a
QR actually opens — runs `throttle:catalog-read` only
(`routes/web.php:113-115`). That limiter is 240/min **per IP**, and a hall full of phones
shares one carrier NAT exit. The controller's own docstring describes "a hall full of metal
and 3,000 phones".

```mermaid
flowchart LR
  A["3,000 phones behind one NAT IP"] --> B["GET expo/{slug}, throttle catalog-read 240/min per IP"]
  B --> C["240 pass, the rest get 429"]
  C --> D["each pass rebuilds the whole payload and renders 837 lines of Blade"]
  B -.-> E["intended: own expo-floor bucket + cache.public + ETag revalidate"]
```

### 5. Anything marked `ShouldQueue` runs inside the HTTP request

`.env` sets `QUEUE_CONNECTION=sync` (line 44), so `/api/v1/health` reporting
`"queue": true` proves only that a sync driver never fails — no worker consumes anything.
Mail, push fan-out and webhook dispatch therefore sit on the request path.

```mermaid
flowchart LR
  A["controller dispatches a queued job"] --> B["sync driver runs it now"]
  B --> C["SMTP, push and webhook latency added to the response"]
  C --> D["a slow third party is a slow request, and a failure fails the request"]
  B -.-> E["intended: database or redis driver + queue:work under the scheduler"]
```

### 6. Most domain events have no listener

43 event classes exist across 12 modules, and the whole platform registers **9**
`Event::listen()` bindings covering just **5** events — `MessageSending`, `MessageSent`,
`CallStarted`, `UserRegistered`, `NotificationCreated` — all in
`app/Providers/AppServiceProvider.php:191-468`. The other 38 classes are dispatched into the
void, which is why cross-module reactions (order updated, ticket scanned, booth sold)
silently do nothing.

```mermaid
flowchart LR
  A["module dispatches an event"] --> B{Event::listen registered?}
  B -->|5 events bound| C["listener runs"]
  B -->|38 of 43 classes| D["nothing is subscribed — no error, no reaction"]
```

Either give the broadcast-only events consumers, or delete them so a future reader does not
assume a reaction exists.

## Backlog reconciliation, 2026-12-18

Verified against the live database and the test suite rather than from `STATE.md`:

- **Now working.** The scheduler runs (`/api/v1/health` returns a
  `scheduler_last_seen_at` seconds old), `atutu.suite_permissions` has 31 rows and
  `suite_settings` 1 (both were 0), TD-33 is exercised — `orders` 2, `trade_orders` 2,
  `wallet_transactions` 354 — and Expo ships `tests/Feature/Expo/ExpoDeskTest.php` with
  16 passing tests plus its `docs/openapi.yaml` entries, so `ApiDocsTest` is green again.
- **Void claim (TD-40).** `app_banners`, `app_slots`, `trade_units`, `trade_incoterms`,
  `trade_currencies` and `market_settings` do not exist on any schema, have **0** creating
  migrations and **0** code references. They were never "tables with no writer"; the honest
  gap is that banners, ad slots, an Incoterm catalogue and per-market settings are
  unimplemented features.
- **Still open.** The six flows above, plus: no `REASON_EXPO*` or `ACCOUNT_EXPO*` entry in
  `WalletService` (`grep` count 0), so a paid booth has no ledger reason and a USD rent
  would be rejected by `assertSameCurrency` — borrow `Trade\Support\TradeMoney::exponent()`
  and register the reason before wiring payment; `ExpoPublicController` still publishes
  `contact_name` (`app/Modules/Expo/Support/ExpoCatalog.php:207`) while its own docstring
  promises no private contact details; and no Expo console command prunes `expo_visits` or
  closes a finished fair.
