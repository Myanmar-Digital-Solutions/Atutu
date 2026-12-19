# Atutu — Universe Digital Eco-System Audit & Enhancement Backlog

**Audit date:** 2026-12-19
**Mode:** read-only audit. No application code changed.
**Vision tested:** the founder's 2026-12-18 Burmese line (`docs/vision/ATUTU_VISION.md` §0)
plus the 2026-12-19 English framing: *Atutu is the only Universe Digital Eco-System in
the world — everybody can join, do something and everything, earn, business, etc.*

---

## 0. Method and caveats

- Static, evidence-based pass over the live code, not a test run:
  - `php artisan route:list --json` — **5,004 routes**; controller namespaces mapped to modules.
  - **84 module directories** under `app/Modules`, **64 launcher manifests** with a slug
    (plus one non-tile `BundleManifest`).
  - `WalletTransaction` **119 reason constants** compared against `IncomeService::CATEGORIES`.
  - `DiscoveryService::TYPES` / `GROUPS` vs the manifest catalogue.
  - Every `->credit(...)` call in `app/Modules/**` scanned for unmapped ledger reasons.
  - Approximate test-method depth per module (test functions in files that reference the
    module namespace or are named after it).
- **Working tree is dirty from other sessions**: 160 entries, including `README.md`,
  `docs/openapi.yaml`, `public/web/app.js`, `public/web/index.html`, several
  `app/Modules/MiniApps/*` files, `WalletTransaction.php`, and the whole `app/Modules/EBooks/`
  directory (untracked). Re-check `git status` before every batch; stage exact paths only.
- Counts are a snapshot; anything marked "verify" needs an executed test or live call.

---

## 1. Verdict against the vision

Atutu already behaves like an ecosystem: one login, one double-entry wallet, 84 modules,
64 launcher tiles, an income hub, a "Go" cockpit and universal discovery. The gaps are
mostly at the **edges of the universe** — who can enter, what the hubs can see, and who
gets paid.

| Vision test | Status | Evidence |
| --- | --- | --- |
| **Everybody can join** | Mostly yes, business doors gated | OTP/PIN/email signup and profile exist. Merchant onboarding and business-directory ownership are admin-only (F6). |
| **Do something and everything** | Broad but unevenly discoverable | 64 tiles + 9 internal zero-route modules (normal). Universal discovery reaches only 15 types (F5); 6 member-facing mobile surfaces have no tile (F7). |
| **Earn** | Ledger-backed, but the two hubs miss streams | Income hub omits Awards and Legal credits (F2); EBooks rentals charge but do not pay authors (F3); ways-to-earn and Go cockpit cover 8/6 doors only (F4). |
| **Business** | Strong core, missing self-serve entry | Shop, Suite, Trade, GoldPos are live; no merchant self-apply, business claim, invoice create/pay, or `GET /suite/apps` (F6). |
| **Together / one ecosystem** | Concentrated in Jobs | Team payout ledger reason exists only for Jobs crews; newer earning verticals are solo (F9). |
| **Universe Digital Eco-System identity** | Not yet expressed | The phrase is absent from README, vision docs, landing copy and splash/auth/PWA surfaces; README discovery counts are stale (F1). |
| **Proof** | Uneven test depth | Several money/high-route modules are thin: Rewards 8, Legal 17, Mate 9 on 91 routes, Meetup 21 on 78 routes (F8). |

---

## 2. Findings with evidence

### F1 — Identity and documentation drift (P0)

- "Universe Digital Eco-System" appears in **no** repo file. README §Vision, `docs/vision/ATUTU_VISION.md` and
  `docs/vision/LANDING_COPY_MM.md` carry only the 2026-12-18 line; the web auth brand
  (`public/web/index.html:37`), PWA manifest and mobile `auth.tagline`
  (`Mobile/lib/core/l10n/l10n.dart:2860,9396`) likewise.
- README "Universal discovery" says **"twelve ecosystem types"** and lists 5 groups;
  `DiscoveryService` actually has **15 types in 6 groups** — the `reference` group
  (`price`, `bus_route`, `word`) is missing from the table.
- `ATUTU_VISION.md` §6 pillars table names roughly 20 modules; the repo has 84.
- `docs/atutu/ATUTU_FEATURE_INVENTORY.md` is dated 2026-11-06 and audited 36 modules
  (a 2026-11-19 note says 65 directories); it is far behind today's 84.

### F2 — Income universe omits two real member earning reasons (P0, money correctness)

`IncomeService::CATEGORIES` references 30 reasons. Two member credits are not among them:

| Reason | Where credited | Effect today |
| --- | --- | --- |
| `REASON_AWARD_EARNING` | `app/Modules/Awards/Services/ResultService.php:279` — credits the event organizer with the boosted-vote payout | Organizer income invisible in `/income/summary`, `/income/leaderboard`, `platformStats()` and the admin economy console |
| `REASON_LEGAL_FEE_PAID` | `app/Modules/Legal/Services/LegalService.php:507` — credits the lawyer when escrowed retainer is released | Lawyer income invisible in the same places |

Both flow through `$this->wallets->credit(...)` on member wallets, so they are genuine
earnings. The same `REASON_AWARD_EARNING` constant is also used for a system-account
move (`WalletService::recordAwardRevenue`); income queries are per `user_id`, so adding the
reason must be covered by a test proving system rows are not counted as member income.

### F3 — EBooks rentals have a charge leg but no author payout leg (P1, earn)

- `EBookRentalService` debits the borrower with `REASON_PURCHASE`
  (`app/Modules/EBooks/Services/EBookRentalService.php:122,180,246,485`); the only credit in
  the module is the refund path (`:260-263`, `REASON_REFUND`).
- No royalty share, reason or credit exists in `app/Modules/EBooks/**` or in
  `config/atutu.php` `ebooks.rental`. Shop royalties (`ShopRoyaltyTest`) cover **product
  sales** only.
- Result: authors/publishers can earn on e-book sales, but never from borrowing/serials.
  Product decision needed (platform-only revenue vs author share). `app/Modules/EBooks/` is
  currently untracked in git — coordinate before touching it.

### F4 — Ways-to-earn and the Go cockpit cover only part of the ledger (P0/P1)

- `IncomeService::opportunities()` returns **8 doors**: `work`, `gig`, `professional`,
  `crew`, `business`, `resell`, `creator`, `rewards`.
  Missing doors: services (stays, events, tours, wellness, dining, cinema, taxi), savings /
  investment (`savings_interest`), awards organizer, legal practice, delivery, e-book
  rentals/serials.
- `GoService::roles()` is limited to `[seller, professional, employer, trader,
  gig_poster, courier]`, and `actions()` / `quickActions()` only handle those hats.
  No driver, host, author/publisher, lawyer, or award organizer.

### F5 — Discovery reaches 15 types of a 64-tile ecosystem (P1)

`DiscoveryService::TYPES`: `job`, `crew`, `professional`, `business`, `product`, `listing`,
`price`, `course`, `word`, `event`, `stay`, `tour`, `wellness`, `bus_route`, `artist`
(6 groups: work, business, learn, places, reference, creator).

Not searchable today: dining, cinema, e-books/series (beyond generic product search),
music tracks, gold rates, delivery/taxi providers, meetups, trade offers, and other
verticals with public models. Each addition needs its own visibility rules and tests.
README/OpenAPI text is also stale (F1).

### F6 — Business entry doors are admin-gated or absent (P0/P1)

Verified against the current route table (no code change needed to confirm):

1. **No merchant self-onboarding.** 76 routes match `merchant`; all are admin
   (`api/v1/mingalarpar/admin/market/merchants…`, `admin/mingalarpar/merchants…`) or the
   existing-merchant console (`market/merchant/profile`, `locations`, `offers`,
   `redemptions`). No `apply` / `register` route. `MarketMerchantService` still throws
   "You do not manage a Mingalarpar merchant account." for a non-merchant.
2. **No business-directory ownership.** `/api/v1/businesses` exposes only
   `GET index/taxonomy/show`, `GET/POST/DELETE reviews`, `GET shop`; all create/edit/claim
   paths are admin-only.
3. **Invoices are read-only by adapter.** `/api/v1/invoices` has 5 routes: list, show,
   document, pdf, email. No create/pay; payment stays in each vertical.
4. **No `GET /api/v1/suite/apps`.** Only `PATCH /suite/apps/{app}` and favorite
   endpoints exist; the catalogue rides on `GET /suite`.

### F7 — Launcher and discoverability gaps (P1)

- 64 manifests. 9 modules have zero API routes and are internal/console-only
  (`Analytics`, `Applications`, `Authorization`, `Harvest`, `Organization`, `Security`,
  `Shared`, `Simulation`, `Workflow`) — no tile expected.
- Member-facing modules with mobile feature directories but **no launcher manifest**:
  `Attendance` (10 routes), `Calendar` (36), `Contacts` (8), `GuestRequests` (8),
  `Markets` (4), `Savings` (12, and it funds the `investment` income stream). Confirm
  whether each is intentionally nested inside another tile; otherwise add a tile.
- Manifests without `statusFor()`: `vendor`, `calls`, `chat`, `notifications`, `pointbid`,
  `reports`. Without `relatedApps()`: `notifications`, `vpn`.
- Six manifests leave `$position` unset (default `0`): `chat`, `calls`, `notifications`,
  `pointbid`, `reports`, `vendor`; `wallet` is also `0`. Verify the launcher ordering
  contract so these tiles do not shuffle by slug.
- `EBooks` (82 routes) is intentionally surfaced through Shop's `books` manifest
  (`app/Modules/Shop/Support/Manifests/BooksManifest.php`) — not a gap.

### F8 — Test depth is uneven; money and high-route surfaces are thin (P1)

Approximate test methods (files referencing the module namespace or named after it):

| Module | Test methods | Surface note |
| --- | --- | --- |
| Attendance | 4 | 10 API routes, mobile feature |
| GuestRequests | 4 | 8 API routes, mobile feature |
| Rewards | 8 | loyalty points + ledger-adjacent |
| Mate | 9 | 91 module routes / 45 v1 routes + mobile |
| PublicServices | 10 | 8 API routes |
| Markets | 11 | 4 API routes, mobile |
| Voice | 15 | 17 API routes, new vertical |
| Expo | 16 | 21 API routes |
| Legal | 17 | escrowed retainers; see F2 |
| FlightRadar | 18 | 4 API routes |
| Vpn | 18 | 20 API routes |
| Meetup | 21 | 78 API routes |
| Savings | 22 | 12 API routes, `investment` income stream |

(Full per-module numbers are in the appendix.) Several new tests are untracked in
`tests/Feature` from parallel work, so these can move.

### F9 — The "together" layer lives almost entirely in Jobs (P2, design)

- Team payout reasons exist only for Jobs crews (`REASON_TEAM_EARNING` /
  `REASON_TEAM_EARNING_REVERSAL`); referral reward only for job referrals
  (`REASON_JOB_REFERRAL_REWARD`); reseller commission is a solo network cut.
- Newer earning verticals (services, awards, legal, e-books, gold pos, trade desks) have
  no shared/co-earning shape. Under the vision's tie-breaker ("members act together and
  the outcome is shared"), this is the largest unbuilt part of the Universe thesis.

---

## 3. Prioritized enhancement backlog

Each batch is a separate approval. Suggested execution order: 1 → 2 → 3 → 4 → 5 → 6 → 7 → 8 → 9.

| Batch | Title | Priority | Size | Risk | Depends on |
| --- | --- | --- | --- | --- | --- |
| 1 | Universe identity & docs alignment | P0 | S | Low | — |
| 2 | Income universe completion (Awards + Legal) | P0 | S | Medium (ledger reporting) | — |
| 3 | Ways-to-earn + Go cockpit coverage | P0/P1 | M | Low | 2 (if new categories) |
| 4 | Discovery coverage + doc fix | P1 | M | Low | — |
| 5 | Business join doors (merchant apply, claim, invoices, suite apps) | P1 | L | Medium (API/OpenAPI) | — |
| 6 | EBooks rental/serial author earnings | P1 | M | Medium (money) | coordinate untracked EBooks work |
| 7 | Launcher/discoverability review | P1 | S/M | Low | — |
| 8 | Test-depth hardening | P1/P2 | M/L | Low | — |
| 9 | Together-layer expansion | P2 | XL | High (design) | product decision |

### Batch 1 — Universe identity & docs alignment (P0, S)

- Write the "Universe Digital Eco-System" line into:
  - `README.md` Vision section (English + the Burmese line, positioning: anybody can join,
    do anything, earn, do business, together).
  - `docs/vision/ATUTU_VISION.md` §0/§1 — add the universe framing as the umbrella sentence,
    keep the 2026-12-18 line as the founding idea.
  - `docs/vision/LANDING_COPY_MM.md` §1 — add Burmese + English brand line and one fallback tagline.
  - Live surfaces: `public/web/index.html` auth brand, `public/web/manifest.webmanifest`
    `description`, `Mobile/lib/core/l10n/l10n.dart` `auth.tagline` (English + Burmese).
- Refresh `ATUTU_VISION.md` pillars table and "Who Atutu serves" against the 84-module map;
  fix README "twelve types / 5 groups" → 15 types / 6 groups (including `reference`);
  refresh `docs/atutu/ATUTU_FEATURE_INVENTORY.md` baseline or add a dated 84-module appendix.
- Acceptance: the phrase is present on all listed surfaces; no behavior change;
  l10n/manifest tests still green.

### Batch 2 — Income universe completion (P0, S)

- Add `REASON_AWARD_EARNING` and `REASON_LEGAL_FEE_PAID` to `IncomeService::CATEGORIES`
  (e.g. `services` for awards organizer; a professional/legal entry or `services` for
  legal fees), with entries in `REASON_LABELS` and reversal handling where applicable.
- Tests: extend `IncomeUniverseTest` / `AdminEconomyTest` to assert both credits appear in
  `summary()`, `categories`, `leaderboard()` and `platformStats()`, and that system-account
  entries under `REASON_AWARD_EARNING` are never attributed to a member.
- Update README income stream table and the admin economy description if categories change.

### Batch 3 — Ways-to-earn and Go cockpit coverage (P0/P1, M)

- `IncomeService::opportunities()`: add doors for services (host/provider), savings
  (`investment`), awards organizer, legal practice, e-books/publishing, delivery; each row
  carries `key`, `label`, `description`, `status`, `action`, `earned_30d`, `payouts_30d`.
- `GoService`: extend `roles()` / `actions()` / `quickActions()` with driver, host,
  author/publisher, lawyer, organizer — reusing each module's existing "waiting on me"
  queries. Keep the one-call overview contract stable.
- Tests for each new door and role; README Go/income sections.

### Batch 4 — Discovery coverage (P1, M)

- Add types/groups for the missing searchable marketplaces (candidates: `dining`, `cinema`,
  `ebook`/`series`, `music` track, `gold_rate`, `meetup`, `trade_offer`) with per-module
  visibility rules; keep `types` filter and catalog metadata shape.
- Fix README "twelve ecosystem types" and add the missing `reference` group row; update
  OpenAPI if the catalog payload changes.
- One test per new type (published/visible rows only) plus the empty-query catalog test.

### Batch 5 — Business join doors (P1, L)

- Merchant self-onboarding: `POST /api/v1/mingalarpar/market/merchant/apply` (+ status
  endpoint) with admin review reusing existing approve/reject flow; unblock
  `MarketMerchantService` for applicant state.
- Business directory ownership: claim + owner-side `PATCH /api/v1/businesses/{id}` (or a
  dedicated owner route) without exposing admin-only fields.
- Invoices: either add create/pay through the 17 adapters or document the read-only adapter
  contract as intentional; align OpenAPI.
- Add `GET /api/v1/suite/apps` (or document the `GET /suite` contract as canonical).
- Tests + `ApiDocsTest`/OpenAPI updates for every new route.

### Batch 6 — EBooks rental/serial author earnings (P1, M)

- Decide the revenue split with the founder, then add a ledger reason (e.g.
  `REASON_EBOOK_RENTAL_EARNING`), config share in `atutu.ebooks`, credit leg on rental
  settlement, reversal handling, Income category entry, and tests.
- Must coordinate with the untracked `app/Modules/EBooks/` work in the working tree.

### Batch 7 — Launcher/discoverability review (P1, S/M)

- For `Attendance`, `Calendar`, `Contacts`, `GuestRequests`, `Markets`, `Savings`: either
  add a manifest/tile or record the deliberate nested entry point in the manifest docs.
- Complete `statusFor()` / `relatedApps()` on the six/few manifests missing them; set
  explicit `$position` for the six default-0 tiles and verify ordering.
- Tests: `MiniAppManifestTest` / `MiniAppStatusTest` additions.

### Batch 8 — Test-depth hardening (P1/P2, M/L)

- Prioritize money/ledger and high-route thin modules: Rewards, Legal, Savings, Attendance,
  GuestRequests, Mate, Meetup, Expo, Voice, GoldPos, Vpn.
- Add seeded-row admin smoke cases where a table cell could crash only with real rows (same
  pattern as the 2026-12-18 admin smoke lesson).

### Batch 9 — Together-layer expansion (P2, XL, design first)

- Pick one vertical (e.g. service crews or co-selling) and reuse the Jobs crew pattern:
  team entity, shared job/booking, ledger reasons for shared payout and reversal, team
  reputation. Do not start until the founder chooses the first vertical.

---

## Appendix — 84-module inventory snapshot

Columns: API routes = controller-namespace matches in `route:list --json`; Tile = launcher
manifest slug(s); Tests = approximate test methods; Mobile = `Mobile/lib/features` folder
exists. `-` means none. Generated from the live tree on 2026-12-19.

| Module | API routes | Tile(s) | Tests | Mobile |
| --- | ---: | --- | ---: | :---: |
| Accounting | 231 | - | 121 | - |
| Ads | 22 | advertise | 28 | Y |
| Analytics | 0 | - | 9 | - |
| Applications | 0 | - | 34 | - |
| Assistant | 7 | - | 36 | - |
| Attendance | 10 | - | 4 | Y |
| Auth | 28 | - | 95 | Y |
| Authorization | 0 | - | 66 | - |
| Awards | 58 | awards | 96 | Y |
| Bills | 18 | bills | 24 | - |
| Bookings | 64 | events, stays | 86 | - |
| BusinessAccounts | 56 | vendor | 32 | - |
| Calendar | 36 | - | 24 | Y |
| Calls | 34 | calls | 94 | Y |
| Chat | 74 | chat | 291 | Y |
| Cinema | 58 | cinema | 43 | Y |
| Cloud | 44 | cloud-storage | 41 | - |
| Contacts | 8 | - | 65 | Y |
| Crm | 130 | - | 72 | - |
| Delivery | 65 | delivery | 63 | Y |
| Desk | 52 | - | 32 | - |
| Devices | 16 | - | 56 | - |
| Dictionary | 18 | dictionary | 56 | Y |
| Dining | 24 | dining | 40 | Y |
| DocScan | 100 | doc-scanner | 42 | Y |
| Donations | 48 | donation | 55 | Y |
| EBooks | 82 | - | 44 | - |
| Economy | 14 | go, income | 61 | - |
| Expo | 21 | expo | 16 | - |
| FlightRadar | 4 | flight-radar | 18 | Y |
| Games | 12 | games | 46 | Y |
| GoldPos | 66 | - | 28 | - |
| GrabIT | 36 | grabit | 27 | Y |
| GuestRequests | 8 | - | 4 | Y |
| Harvest | 0 | - | 62 | - |
| HelpCenter | 40 | - | 17 | - |
| HireMe | 124 | hireme | 104 | Y |
| Integrations | 10 | - | 262 | - |
| Invoices | 10 | - | 40 | - |
| Jobs | 188 | jobs | 122 | - |
| Learning | 58 | learning | 35 | Y |
| Legal | 14 | legal | 17 | Y |
| Live | 6 | live | 38 | Y |
| LostFound | 44 | lost-found | 24 | Y |
| MarketPrices | 36 | market-prices | 103 | - |
| Marketplace | 34 | marketplace | 60 | Y |
| Markets | 4 | - | 11 | Y |
| Mate | 91 | mate | 9 | Y |
| Meetup | 78 | meetup | 21 | Y |
| Memberships | 10 | membership | 363 | - |
| Mindfulness | 58 | mindfulness | 45 | Y |
| Mingalarpar | 148 | mingalarpar | 123 | Y |
| MiniApps | 74 | bus-guide, businesses, locations, nearby, promotions, restaurants | 679 | Y |
| Moments | 42 | moments | 52 | Y |
| MusicPlayer | 26 | music-player | 32 | Y |
| Notifications | 26 | notifications | 408 | Y |
| Organization | 0 | - | 18 | - |
| Payments | 30 | - | 112 | - |
| People | 36 | - | 25 | - |
| PointBid | 120 | pointbid | 32 | Y |
| PublicServices | 8 | public-services | 10 | Y |
| Reports | 6 | reports | 9 | Y |
| Rewards | 6 | rewards | 8 | Y |
| Savings | 12 | - | 22 | Y |
| Security | 0 | - | 88 | - |
| Settings | 4 | - | 183 | Y |
| Shared | 0 | - | 78 | - |
| Shop | 328 | books, coupons, music, resell, shop | 451 | - |
| Shorts | 38 | shorts | 42 | Y |
| Simulation | 0 | - | 8 | - |
| Subscriptions | 10 | - | 35 | - |
| Suite | 132 | suite | 379 | - |
| Taxi | 185 | taxi | 124 | Y |
| Territory | 12 | - | 45 | - |
| Tours | 22 | tours | 26 | Y |
| Trade | 330 | trade | 83 | Y |
| TripAlerts | 8 | trip-alerts | 30 | - |
| Users | 38 | - | 2905 | - |
| Voice | 17 | voice | 15 | Y |
| Vpn | 20 | vpn | 18 | Y |
| Wallet | 86 | red-packet, wallet | 851 | Y |
| Weather | 2 | weather | 43 | Y |
| Wellness | 24 | wellness | 27 | Y |
| Workflow | 0 | - | 16 | - |
