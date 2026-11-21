# STATE

Last updated: 2026-11-21

## Project

**Atutu** — Laravel 12 (PHP 8.3 required; the local XAMPP CLI is 8.2.12) mobile super-app backend + admin panel, running on XAMPP (`C:\xampp\htdocs\Atutu`).
Code is organized as `app/Modules/<Module>` (Auth, Chat, Calls, Wallet, Payments, Commerce, Jobs, HireMe, Marketplace, Taxi, Learning, Savings, Mingalarpar, Rewards, Ads, Trade, ...). Feature tests live in `tests/Feature` and run on SQLite `:memory:`.

Two tracks are active: **BusinessAccounts v2 enhancement** (landed; migration Ran on local MariaDB) and **Trade v2** (runtime landed: `2026_11_21_000001_create_trade_v2_tables` is Ran). HireMe v2 is implemented and stable. **Jobs v2** (saved/alerts, paid renew-repost-feature, ATS-lite, discovery) is landed; migration `2026_12_14_000001_enhance_job_board` is Ran. **Jobs v3** — LinkedIn parity (company pages + follow, Easy Apply with candidate profile and screening questions, faceted discovery with recommendations and saved searches, recruiter pipeline) — is landed; migrations `2027_01_16_000001`–`2027_01_16_000003` are Ran.

## Enterprise transformation — Phase 1 stabilisation (2026-11-06)

Phase 0 audit and Phase 1 safeguards are documented in `docs/atutu/` (`README.md` is the entry
point, `PROGRESS.md` is the phase log). Phase 1 changed no screens, routes, response shapes or
existing data.

- **Production guards:** the app refuses to boot in production while
  `ATUTU_OTP_FIXED_CODE` is set (unless `ATUTU_ALLOW_FIXED_OTP=true`), while the mock payment
  driver is configured, or when the PII blind index does not match the current key.
- **Identity recoverability:** `identity:check-key`, `identity:reindex --dry-run`,
  `data:export {user}`.
- **Schema integrity:** `vendors.business_id` restored as a nullable shadow column
  (`2026_12_09_000001`) and ledger `currency` / `reverses_transaction_id` /
  unique `(entry_group, wallet_id, type)` added (`2026_12_09_000002`). Both are applied to the
  local MariaDB; `SUM(wallets.balance)` is still zero.
- **Schema authority:** `docs/atutu/schema-baseline/schema.sql` (187 tables) is committed.
  `scripts/ci/verify-migrations.sh` rebuilds from migrations in a scratch database and passes
  with zero drift; `ledger:verify` confirms the ledger invariants.
- **Backup proof:** `scripts/ops/backup-database.sh` + `scripts/ops/restore-drill.sh` restore
  into a throwaway database and verify table count, users and zero-sum balances (PASSED).
- **Contract gate:** `ApiDocsTest` is green; all `/api/v1` routes are documented.
- **CI:** `.github/workflows/ci.yml` runs SQLite tests, the MariaDB lane (`phpunit.mysql.xml`),
  migration reproducibility, the destructive-migration guard and Pint on the Phase 1 paths.

Known gaps: PHP 8.3 is not installed locally (CI uses 8.3); PHPStan is not wired yet; Pint is
enforced only on Phase 1 paths because older files predate the style rule. This repository is
being developed concurrently, so the OpenAPI and schema gates must be re-run after external
changes.

## What Has Been Done

- **On the Go — one cockpit for a day of earning** (2026-11-20): members work
  across five apps in a day and had to open each to find out whether anything
  was waiting. Slice 1 of the "business on the go" program adds the `go` mini
  app as a read-only aggregate, not a new datastore. No migration.
  Services: `GoService` (`app/Modules/Economy/Services`) answers `overview()`,
  `queue()` and `monthEarned()` from `IncomeService::categoryTotals()`/
  `opportunities()` plus the rows that actually wait on the member —
  `hire_jobs` (assigned→in_progress HireMe requests), `shop_orders`
  (pending/processing vendor orders), `courier_runs`, `market_offers` and
  `job_applicants` — each carrying the `screen`/`params` that already handles
  it, so the cockpit never duplicates a flow. Money figures are the same ledger
  numbers the income hub prints; the tile badge uses the two light queries so a
  launcher render does not run the aggregate.
  Manifest: `GoManifest` (slug `go`, icon `bolt`, colour `#9D174D`, position 45,
  consumes `wallet.balance`, links home/queue/earn/cash_out); pinned in
  `MiniAppPalette` and the client `MODULE_PALETTE`, added to
  `MINI_HOME_INTENTS` (earn + business) and `MINI_SERVICE_MYANMAR`;
  `mini-apps:discover --sync` created its launcher row (registry is now 52 apps,
  46 tiles).
  Routes: `GET /api/go/overview` inside the authenticated group, documented as
  `/go/overview` in `docs/openapi.yaml`.
  PWA: `buildGo()` screen (metrics strip, "Needs you now" action rows, "Start
  earning" tiles, "Ways to earn" reusing `incomeOpportunityCard`) plus `.go-*`
  styles; `go` tile opens `goHomeView()`.
  Tests: `GoCockpitTest` (6) and the manifest/wiring/platform family are green.
  **Client bundle fix:** `public/web/app.js` did not parse — three syntax
  errors in the Suite screens (a backtick closing a quoted string at the rules
  card, an unclosed `root.append(` in `buildSuiteTags`, an apostrophe inside a
  single-quoted empty state). The whole PWA was dead on load; fixed and the
  shell cache bumped to `atutu-shell-v144` / `?v=20261120-go-cockpit`.
  Known debt, untouched by this slice: `MiniAppAccentTest` fails because the
  non-module client key `goldPos` borrows `public-services`' accent `#B45309`,
  and `ApiDocsTest` still lists six undocumented routes from earlier slices
  (`bus-network`, `bus-stops/directory`, four `suite/desk` paths and
  `suite/crm/leads/{lead}` DELETE), so the Phase 1 "ApiDocsTest is green" note
  above no longer holds.

- **People v2 — the roster, the day and the leave book** (2026-11-20): the People app was
  a member list with a check-in button; the Better HR reference (gtrack.better.hr) asks
  for the file an SME keeps on each person, a day register a manager can read in one
  look, and a leave book that knows an allowance. Migration
  `2027_03_25_000001_enhance_people_module` (Ran, batch 27) adds the halves of an HR file
  to `employee_profiles` (local and known name, phone, birth, gender, home address,
  nationality, job grade, probation and contract dates, leaving date), an
  `annual_allowance` to `hr_leave_types`, and `source`/`note` to `hr_attendance_records`,
  all guarded and additive.
  Services: `AttendanceService` stores attendance as instants and reads the day in the
  workspace timezone — under the settings bag (`workday_start` 09:00, `workday_hours` 8,
  `late_grace_minutes` 0) — with status precedence on leave, then late or present, absent
  while the day is still open, not in; `mark()` writes a manual day and refuses the
  future and a checkout before the check-in. `LeaveService` counts days inclusive,
  clipped per year, counts pending requests against the allowance, refuses an overlap
  with an approved span and reports balances per type.
  Routes: fourteen paths (eighteen route methods) under `/api/v1/suite/people` (and the
  `/api/suite` alias) —
  the dashboard, options, the employee list and form doors, the team/self attendance
  register, check-in, check-out, the manual mark, attendance settings, leave types and
  their edit door, leave requests, balances and review. `docs/openapi.yaml` documents all
  of them; `ApiDocsTest` is now down to the Desk canned responses and satisfaction, the
  portal satisfaction, `DELETE suite/crm/leads/{lead}` and the two bus paths.
  Permissions: `attendance.manage` joined the earlier `employees.view/manage`,
  `attendance.view`, `leave.review` and `leave.types.manage`, checked through
  `PermissionResolver::permits()` so an unconfigured workspace keeps its seat floors.
  PWA (`public/web/app.js`): the People block was rebuilt — a hero of the roster and the
  day, the stat strip (headcount, in today, late, on leave, absent, pending leave), this
  month's leave by type, the coming milestones, headcount by department and gender, then
  three tabs (Directory with search and filters, Attendance as a day register with
  Adjust/Mark, Leave with balances, types and review buttons), an employee page (service,
  age, thirty days of hours, leave bars, recent days), and four forms (employee,
  attendance mark, attendance settings, leave request, leave type). Times are rendered
  with `Intl` in the timezone the API returns, which is what fixed the day register
  showing Yangon check-ins in UTC.
  Tests: `SuitePeopleTest` 8 passed / 163 assertions on SQLite `:memory:`, including the
  new `timezone` keys on the dashboard, both register modes and the employee page; Pint
  clean on `app/Modules/People`, `routes/api.php` and the test. Checked in the in-app
  browser against local MariaDB end to end: an employee created through the screen,
  a manual day marked and adjusted, the grace setting changed and persisting, a leave
  type created and edited, a pending request raised and filtered, and every dashboard
  figure matching the day. The demo rows written during that pass (Aung Aung EMP-001,
  one manual day, Annual leave, a pending request) are still in the local database.

- **Business Suite on the quick-access rail** (2026-11-20): the suite was only one tap
  deep inside the Mini apps grid, which buried it next to shopping. `public/web/index.html`
  adds a `#suite-entry` button directly after `#miniapps-entry`, so the rail reads
  Mini apps → Business Suite → Moments → Wallet → Music. `app.js` collects the element,
  opens it with `openSuite()` (stage `suite`, stack reset to `suiteHomeView()`), highlights
  it in `updatePaneEntries()`, and hides the cart button on that stage; `.suite-entry-icon`
  uses the suite's royal blue from `MODULE_COLORS.suite`. Re-clicking the icon returns to
  the suite home from any screen inside it, and entering through the grid tile keeps the
  Mini apps highlight as it was. Assets cache-busted to `20261120-suite-rail`, shell cache
  `atutu-shell-v143`. Verified live in the in-app browser: the icon renders second in the
  rail, opens the TKLINN workspace home with its subtitle, stays lit through Books, and the
  cart reappears when switching back to Mini apps.

- **CRM Phase 2, slice 2 — the pipeline's own rules** (2026-11-20): gates, assignment,
  forecast and the merge of a list's copies, so the sales process decides what a stage
  is owed instead of a hallway conversation doing it.
  Three migrations: `crm_assignment_rules` (one field to look at, one pool, one sharing
  strategy, plus the round-robin's `cursor` and the `assigned_count` ledger on the row),
  `crm_stage_gates` (required fields, a least amount, the seats that may enter, the
  stages it may be entered from, and why), `crm_forecast_targets` (one per workspace,
  seat and month). All are guarded by `Schema::hasTable` and additive: no existing column
  or response shape changed.
  Services: `StageGateService` (checked on the move, the win and the loss, reading the
  deal as the request says it will be, so typing the amount into the move walks through
  and dragging a blank card does not; a gate that asks nothing is refused),
  `AssignmentRuleService` (rules tried in order, first match speaks, the pool re-read
  every time so a suspended or departed seat is never handed work, and a named owner is
  never overridden), `ForecastService` (buckets by expected close date and stage odds —
  committed at 75%, best case from 40% counted at half, still early, dated in another
  month, and undated ones named rather than dropped — plus the same month seat by seat),
  and `LeadDuplicateService` repaired (the union-find lost its writes, so no set was
  ever grouped; the readable "matched on the same email address" phrases, the nine-copy
  ceiling and the refusal to fold a copy into something that is itself a copy).
  `DealService::move()` now carries `amount`, `expected_close_on`, `notes`, `party_id`
  and `owner_member_id` through the gate, and every move, win and loss tells
  `AutomationService`, which a stage change is the event a rule cares most about.
  Routes: nine new paths under `/api/v1/suite/crm` (and the `/api/suite` alias) —
  `stage-gates[/{gate}]`, `assignment-rules[/{rule}]`, `assignment-rules/reorder`,
  `assignment-rules/balance`, `forecast`, `forecast/targets[/{target}]` — plus the two
  duplicate doors `leads/duplicates` and `leads/{lead}/merge`, all documented in
  `docs/openapi.yaml` with the grown `deals/{deal}/move` body.
  Permissions: `deals.gates.manage` and `deals.forecast` joined `PermissionCatalog`;
  checked through `permits()`, so an unconfigured workspace keeps the seat floors it had.
  PWA (`public/web/app.js`): four new CRM tabs — Forecast (buckets, attainment, per-seat
  rows, targets on the board), Assignment (load per seat, rules in order, hand out the
  unowned ones), Stage gates (read in pipeline order, ungated stages offered up), Copies
  (the sets, with what a fold moves) — three forms (`suite-crm-rule-form`,
  `suite-crm-gate-form`, `suite-crm-target-form`) and a gate read-back on the deal screen.
  Tests: `SuiteCrmDepthTest` 11 passed / 214 assertions on SQLite `:memory:`; the CRM group
  with Books depth 43 passed / 1094 assertions; `pint --test app/Modules/Crm` passes.
  Looked at in a browser, too, against the local MariaDB (the three tables arrived in
  migration batch 25): the workspace opened as its owner, all four tabs rendered, and a
  gate, a rule and a month's target were each written, changed and removed through the new
  screens — the floor of Ks 250,000 came off a gate, a rule's ceiling of 3 came off, a
  "City is Mandalay" rule was loosened to "anything at all arrives", the empty workspace's
  `assignment-rules/balance` returned 0 assigned without complaint, and the console was
  clean apart from the known local WebSockets failure. Everything written was deleted
  again, so the depth tables are back to zero rows.
  That pass found three things the SQLite tests had not: a form that emptied a field simply
  stopped sending the key, so an old value stayed put (`suiteForm` now has a per-field
  `clears`, and `StageGateService`/`AssignmentRuleService` read the key rather than its
  truthiness, with `test_letting_go_of_a_demand_is_said_rather_than_assumed` and
  `test_loosening_a_rule_lets_go_of_the_value_it_was_looking_for` holding the line); the
  rule form's "applies to everything" was only the blank the select opens on, so it could
  never be chosen and loosening a rule was refused as "Say which field the rule looks at" —
  it is an option with a value of `any` now; and a rule could be stopped but never removed,
  so the card has a Take it off next to Edit. `docs/openapi.yaml` had an unquoted `:` in a
  Gold POS description that made the whole spec unparseable; it is quoted now, and the gate
  PATCH says what a null actually does. `ApiDocsTest`'s two coverage assertions still fail,
  on the People app's eleven paths, Desk's canned responses and satisfaction, the portal's
  satisfaction post, `DELETE suite/crm/leads/{lead}` and the two bus paths — none of them
  from this slice's routes, which are all documented.

- **CRM Phase 2, slice 1 — leads** (2026-11-20): the Phase 2 master prompt asks for a
  Zoho-CRM-scale sales module; the decision recorded for it is to build on the Phase 1
  shared masters rather than the prompt's parallel `crm_contacts`/`crm_accounts`/
  `crm_products` tables, to keep the Blade + JSON-API stack, and to ship it as vertical
  slices. Leads is the first one, end to end.
  Three migrations put the depth on the existing tables: `crm_leads` gained the halves
  of a name, website/address/rating/employees/annual revenue, a score, a number
  (`LD-0001`, from `SequenceService`, per workspace), soft deletes and the duplicate
  pointer; `crm_lead_sources` and `crm_lead_statuses` made the two picklists
  workspace-owned (12 sources and 6 statuses seeded per workspace, reorderable, a
  retired row still readable on the leads that carry it); `crm_lead_history` records one
  row per changed field with actor and value before/after.
  Services: `LeadService` (save/score/convert/assign/trash/restore/bulk),
  `LeadConfigService` (picklists, keys derived from labels, collisions on either refused),
  `LeadScoringService`, `LeadDuplicateService` (warn on save, park a copy, merge sets
  without deleting anything), `LeadHistoryService` and `LeadImportExportService`
  (CSV in through the same rules as the form, CSV out of exactly the filtered list).
  `CrmPayload::lead()` grew accordingly, and every door is scoped by `workspace_id` —
  a foreign lead answers 404, never 403.
  Permissions: `leads.view/create/edit/assign/convert/delete/import/export/scoring/
  duplicates/settings.manage` joined `PermissionCatalog`, and the endpoints check them
  through the non-regressive `PermissionResolver::permits()`, so a workspace that has
  never opened the permissions screen keeps the seat floors it already had.
  Routes: 19 lead paths under `/api/v1/suite/crm` (and the `/api/suite` alias), all in
  `docs/openapi.yaml`.
  Tests: `SuiteCrmLeadsTest` 9 passed / 316 assertions, and `PermissionResolutionTest`
  grew 4 `permits()` cases (13 passed / 26 assertions); `SuiteCrmTest` stays green.
  Not done in this slice: the Blade lead screens (the tenant-facing suite web shell is
  still undecided — task #6), and the catalogue has not been synced into the local
  `atutu` database, so `suite_permissions` is empty there and the new keys cannot be
  granted from the UI until `php artisan db:seed --class=PermissionCatalogSeeder` runs.

- **Whole-system security pass** (2026-11-20): the perimeter was audited against the
  code that actually ships and the gaps that were real were closed. `GET /api/health`
  is still public and still answers uptime probes with `status`/`checks`, but
  `environment`, `name` and `details` (queue depth, failed-job count, scheduler
  heartbeat) now only appear outside production or for an authenticated admin —
  `tests/Feature/HealthExposureTest` pins all four cases. The static shell previously
  bypassed `SecurityHeaders` entirely, so `public/.htaccess` now applies nosniff, XFO
  DENY, no-referrer, Permissions-Policy, COOP and CORP to every static response
  (including extensionless uploads), and `web/index.html` carries a CSP
  (`script-src 'self'` plus the gtag/Firebase hosts, `frame-src https:` for organiser
  live embeds, `object-src 'none'`, `frame-ancestors 'none'`). The inline boot guard
  moved to `web/boot-guard.js` so no `'unsafe-inline'` script exception was needed;
  `sw.js` shell cache is v139. Verified in the browser: mini apps home, the OSM map
  view, and console show no CSP violations. The audit also re-confirmed the controls
  that already held: Sanctum abilities, banned-token deletion, ownership scoping,
  HMAC webhooks (Wave/trade), upload mime allow-lists without SVG/HTML, parameterised
  SQL, escaped/re-encoded raw Blade output, fixture-feed host allow-list, and
  `.env`/`composer.json`/`artisan`/logs denied at the repo root `.htaccess`.
  `CachePublicResponse` now derives its `Vary` header names from
  `markets.header_country`/`header_city`, so a renamed market header still cannot let a
  proxy serve one market's catalogue to another (`PublicHttpCacheTest`).

- **API contract and launcher palette sync** (2026-11-21): closed the drift the
  full suite exposed between shipped routes and `docs/openapi.yaml`. Newly
  documented: the YBS bus network and stop directory (`/bus-network`,
  `/bus-stops/directory`), desk satisfaction on both doors
  (`/suite/desk/tickets/{ticket}/satisfaction`,
  `/suite/portal/{workspace}/desk/tickets/{ticket}/satisfaction`), the canned
  response library (`/suite/desk/canned-responses` index/store and
  `/suite/desk/canned-responses/{response}` patch/delete), CRM lead deletion
  (`DELETE /suite/crm/leads/{lead}`), and the Shop reseller surface
  (`/reseller/overview`, `/reseller/catalogue`, `/reseller/programs/{program}/join`,
  `/reseller/links/{link}`, `/vendor/reseller*`). The public token preview (GET)
  and pause/resume (POST) share `/reseller/links/{link}` because OpenAPI treats
  paths that differ only by parameter name as one templated path. The launcher
  `goldPos` accent was `#B45309`, the same colour Public Services owns, and now
  uses antique gold `#8B6914`; `MiniAppAccentTest` passes again. `ApiDocsTest`
  and `MiniAppAccentTest` are green (14 tests, 255 assertions).

- **Live sports hub** (2026-11-19): `app/Modules/Live` makes every match watchable
  without Atutu hosting a single frame. `LiveMatch` carries the fixture (ten sports
  including lethwei, `access: free|members`, https-only `feed_url`/`replay_url` with
  `feed_kind` youtube/facebook/hls/embed) and derives `state`
  (`none → scheduled → live → result → replay`) from the clock rather than storing
  it, so nothing can claim to be live at 3am. The read split is the security design:
  `GET /api/v1/live` is the public, cacheable running order, while
  `GET /api/v1/live/{match}` and `POST .../watch` read a bearer token only to decide
  the door and are never cached — otherwise a members-only simulcast's feed address
  would be served to the next caller out of somebody else's cache entry. Viewer
  counts are a server-side ledger (`live_view_events`, salted `ip_hash`, never a raw
  IP) deduped per person inside `view_window_minutes`, with
  `watching_window_minutes` for the concurrent figure. `/admin/live` is the operator
  surface: New fixture needs only title/sport/kickoff, a second panel sets the door
  and the camera, publishing refuses a match with no kickoff or no feed, and per
  match the console posts a score, features the row and archives it.
  `php artisan live:import-fixtures` (scheduled 05:25 and 17:25; `--source`,
  `--path`/`--url`, `--limit`, `--dry-run`) writes somebody else's schedule without a
  human: only the columns a feed knows are touched, a fixture is matched on its own
  slug so the same read twice is a no-op, an operator-deleted row stays deleted, and
  a kickoff outside `ATUTU_LIVE_IMPORT_MAX_DAYS` is refused — so a remote host named
  in `ATUTU_LIVE_IMPORT_HOSTS` can fill the hub while scores, featured pins and
  publication states stay the operator's. A listing with a feed publishes itself
  unless `ATUTU_LIVE_IMPORT_AUTO_PUBLISH=false`; without one it waits as a draft.
  Launcher tile
  `live` (accent `#E8112D`, position 43) and the `live-match` second screen, which
  subscribes to the server-supplied `private-live.{id}.air` channel — authorised in
  `routes/channels.php` through the same door as playback. `LiveSeeder` ships seven
  demo fixtures.
  Verified by `LiveSportsHubTest`, `AwardsLiveChromeTest` (every screen the API can
  hand out has a builder, every class that builder emits has a rule) and
  `MiniAppAccentTest` — 24 tests across the two live-facing files, plus the
  launcher/manifest parity tests, pass. Clicked through in `/web/` in a real
  browser on 2026-11-20: the launcher `Live` tile and the hub render (16 fixtures,
  eleven sport chips), a sport chip filters the running order (Boxing → 2 of 16),
  and `?live={slug}` opens one fixture with the kickoff in Yangon time and a live
  countdown. Both doors were seen from the outside: a feedless fixture answers "No
  feed published yet", a members-only replay withholds the feed and offers the
  membership path. Not clicked: the broadcaster embed itself, because no demo
  fixture was inside its window while the check ran, and the realtime channel,
  which needs the Echo server on `ws://localhost:8080` — the only console errors in
  the whole pass were that socket failing to connect. `/admin/live` sits behind the
  admin sign-in, so the New fixture form is covered by its route, view and tests
  rather than by this session.

- **Shorts** (2026-11-19): `app/Modules/Shorts` is the vertical clip feed, built for
  creators publishing from a phone. Six rails (`for-you`, `trending`, `topic`,
  `following`, `creator`, `mine`) over `shorts` + `short_likes`/`short_comments`/
  `short_follows`/`short_view_events`, with likes, flat comments, follows, and share
  that returns Atutu's own `/web/?short={id}` link (and, given a `conversation_id`,
  sends it into a chat through the `chat.share` capability). Browsing is public
  because a clip is how a creator is found, but the audience rule travels with the
  bytes: `GET /api/v1/shorts/media/{short}` re-checks visibility on every request
  and answers `206` from a `Range`, so a `followers` clip has no URL that outlives a
  follow. Uploads go to private storage under the creator's key, ceilings come from
  `atutu.shorts` (500-char caption, 50 MB, 180 s), and a clip already shared never
  swaps its video — caption, topic and visibility are editable, the file is not. The
  client has both screens (`shorts` tile, accent `#111827`, position 44, and the
  `short-creator` upload desk) with Burmese search keywords, and the money half now
  has a UI: the clip rail carries a Tip button whose sheet previews both sides of
  `tip_fee_bps` before it posts, an owner-only Earnings link opens
  `GET /api/v1/shorts/creator/earnings`, and `/admin/shorts/creators` totals tips and
  settled-vs-owed play bonus from the ledger rather than a counter. A clip offers
  `tip_terms` only when its reader may tip, so the button never invites a doomed
  request. Tips and the play bonus (`short_tips`, `short_play_bonuses`,
  `atutu.shorts.tips_enabled`) ship config-gated: creator monetisation is one of
  the four directions chosen for Live/Shorts on 2026-11-19 (with fixture
  auto-import, verifying the screens in a browser, and writing the vision down),
  and `ATUTU_SHORTS_TIPS_ENABLED=false` keeps the module unpaid.
  `ShortsSeeder` publishes ten clips with engagement; `ShortsFeedTest` and
  `ShortsCreatorEarningsTest` cover it — 41 tests / 363 assertions. Clicked through
  in `/web/` in a real browser on 2026-11-20: `?short={id}` opens the deck (8 clips,
  every `<video>` decoding real bytes from the media route, none of them an error),
  the rails switch, Like moves 2 → 3 and holds `is-on`, the Tip sheet states both
  sides of the fee ("500 ATT leaves your wallet / 475 ATT reaches the creator"), the
  comments sheet shows a Burmese reply and a Post box, Share explains that the file
  never leaves the app and offers Copy link / Send to a chat, and New clip opens the
  upload desk with a working file input.

- **Awards ceremonies and live broadcast** (2026-11-19): `app/Modules/Awards` runs an
  edition end to end — categories, nominees, a nomination round, a public vote whose
  free allowance is a unique index on `(round, member, nominee, source, vote_day)`,
  jury weights, and sealed `award_results` revealed per category. `votes_per_att`
  prices a paid boost through the wallet, and the supporter board, the hall of fame
  and the ballot screen all read from that ledger. `/admin/awards` edits the
  catalogue, opens and closes rounds, enters jury scores and reveals results. The
  event second screen (`atutu.live`, `GET /events/{event}/live`) is the broadcast
  wall: cues reach every connected viewer as though they came from the stage. Demo
  data comes from `AwardsSeeder`; `AwardsDemoSeedTest`, `AwardsLiveChromeTest` and
  the awards API surface in `docs/openapi.yaml` cover it. (This entry was written
  after the fact — the work landed earlier the same day and was never logged.)

- **Group chat management in the web client** (2026-11-19): the API already knew
  how to run a group (`GroupController` create/add/remove/promote/demote/rename/
  avatar, owner transfer when the owner leaves), but nothing in
  `public/web/app.js` let anyone reach it — groups could not be created at all and
  "Manage" was a `window.prompt` rename. Three steps were added to the New chat
  dialog (`newGroupRow` → `pick` → `group-draft`): anyone can now tick members
  across searches, name the group and create it with `POST /api/conversations`
  `{type:'group'}`, which returns `my_role: 'owner'`. A group management page
  (`chat-group` in the mini router, opened from Group info → Manage) edits name
  and description, uploads the group photo, lists members owner-first with
  Make admin / Dismiss admin / Remove, and reaches Add members (`chat-group-members`,
  a searchable picker that skips people already inside) and Leave group. The same
  role actions sit on the member rows in the chat info panel, so `canManageMember()`
  is the one place that mirrors the server rules: owners run everything, admins
  look after ordinary members, nobody touches the owner. `index.html` and `sw.js`
  stamps moved to `?v=20261119-group-chat` / `atutu-shell-v124` so no cached bundle
  serves the old client. Verified by driving the DOM (the in-app viewport reports
  0x0, so no screenshots): create → promote → rename → photo → add → demote →
  remove → leave, and the verification group was removed again afterwards, leaving
  no test rows behind. `TelegramFeaturesTest` is 15 passed / 99 assertions.

- **Business Suite: Zoho-shaped core plus four flagship apps** (2026-11-19):
  `app/Modules/Suite` is the workspace layer — `SuiteWorkspace`, seats
  (`SuiteMember` with the `owner > admin > manager > agent > viewer` floor and
  per-app narrowing), per-app settings, and `SuiteApps` as the single list of
  what exists (name, owning module, API prefix, tile colour, write/manage role).
  Tenancy is carried by the `X-Atutu-Workspace` header or a `workspace_id`
  parameter, matched against the caller's seats by the `suite.workspace:<app>`
  middleware, so every record is filtered by membership before a query runs
  (`SuiteWorkspaceTest`, 11 tests). Above it sit four apps built to depth rather
  than eight built as shells: **Books** (`Accounting`, chart of accounts,
  invoices/bills/estimates/credit notes with issue + void, payments, bank feeds
  and reconciliation, five reports), **CRM** (leads, conversion into one contact
  and one party, deals, pipeline value, activities), **Desk** (tickets, SLA
  timestamps, internal notes, a resolve gate that refuses an empty answer) and
  **Support** (`HelpCenter`: categories, articles, readings and helpful votes).
  81 PHP files, 116 endpoints under `/api/v1/suite`, all in the OpenAPI
  contract.
- **Books writes the journal; the wallet stays the money authority**
  (2026-11-19): every Books document that moves money posts a balanced journal
  in its own ledger tables and never edits a wallet balance, so `ledger:verify`
  still nets every wallet to zero and groups every leg. Voiding reverses through
  a counter-posting rather than deleting. The two meet at `WalletSource`, which
  reads wallet money in as bank-feed evidence to be reconciled, never as truth
  the books must accept. Verified end to end in the browser: contact → invoice
  (issued, receivable appears on the dashboard) → void (back to zero).
- **Suite surfaces: launcher, PWA screens and the admin console**
  (2026-11-19): `SuiteManifest` registers the launcher tile (tiles come from the
  `mini_apps` table, so `php artisan mini-apps:discover --sync` projects the
  manifests; 50 manifests / 44 tiles now agree). The PWA gained 23 suite views in
  `public/web/app.js` (workspace switcher, seats and invites, per-app hubs,
  document/payment/lead/deal/ticket/article forms) with matching
  `.suite-*` styles, and `admin/suite/*` gives the platform a **read-only**
  console: workspaces, seats against plan, per-app configuration. Read-only on
  purpose — `SuiteWorkspace::STATUS_SUSPENDED` is recorded but no gate reads it,
  so suspending from the console would have been a button that lies.
- **Money split reaches the suite** (2026-11-19): a workspace opens its books in
  the market price currency (`atutu.suite.currency`, displayed `Ks`), while the
  wallet it settles into stays ATT, so the two are never the same field
  (`test_a_workspace_opens_its_books_in_the_price_currency`). The suite test
  fixtures now state `currency` explicitly instead of inheriting a column
  default, so a change of platform default cannot quietly rewrite what they
  prove.
- **The main currency is the workspace's to choose** (2026-11-19): Suite →
  Workspace settings now carries a **Main currency** picker that opens on
  `Ks` (`MMK`, the code stays three letters and only ever *reads* as Ks), and
  `PATCH /api/v1/suite/workspace` accepts it. Because a workspace can now hold
  its own currency, every place that stamped the *platform* default onto a
  record — a document, a bank account and its ledger line, a CRM lead and deal,
  a payment payload — takes `$workspace->currencyCode()` instead, so the label
  on an amount matches the books it belongs to
  (`test_the_owner_can_move_the_workspace_to_another_main_currency`). Picking a
  currency converts nothing: the amounts stay as they were.
- **Schema authority re-established** (2026-11-19): `accounting_bank_*` needed
  constraints added after its create migration had already run here, which an
  in-place edit can never deliver to an existing database — so
  `2027_03_15_000003_align_accounting_bank_constraints` adds the statement-date
  index, the `(bank_account_id, occurred_on)` index, the
  `(bank_account_id, external_id)` unique key that makes a feed replay
  idempotent, and the payment → bank-transaction foreign key, each guarded so a
  fresh install is untouched. `docs/atutu/schema-baseline/schema.sql` was
  regenerated from a scratch **migration rebuild** (359 tables), which is what
  `scripts/ci/verify-migrations.sh` compares against, and now passes;
  `SchemaBaseline` documents why dumping from an un-migrated database is the
  wrong source. This database still has another track's `create_live_hub_tables`
  pending.
- Verification for the above: 60 suite feature tests / 929 assertions green,
  `ApiDocsTest` green, `ledger:verify` green, migration reproducibility green.
  Seven `MiniApp*` tests are red for reasons outside the suite: a `live` app
  whose manifest has no launcher row and no `MODULE_PALETTE` entry, manifest
  counts pinned at 49 against 50, and a bus-guide label that still expects ATT
  after prices moved to `Ks`.

- **User info sheet enriched** (2026-11-18): the chat `User info` aside
  (`renderChatInfo` in `public/web/app.js`) now shows the peer's real profile
  instead of four rows. Opening a direct chat fetches `GET /users/{id}`
  (`loadPeerProfile`, cached on `conv.peer_profile`) so the sheet gets the
  verification, account-type and blocking facts the conversation payload omits.
  Added: Verified + account-type + Blocked chips under the name (`peerBadgeChips`),
  the bio as its own paragraph (`info-bio`, no longer an ellipsized row), Location
  with the city appended and de-duplicated, Website as a real `target=_blank`
  `rel=noopener noreferrer` link, Birthday with the computed age, Gender and
  Member since rows, plus a privacy note when the peer blocks messages
  (`is_blocked` / `is_blocked_by` / `can_message === false`). The action rail gained
  Call and Money (hidden when either side has blocked) and Block toggles to
  Unblock (`unblockPeer`), which clears the cached profile and reloads the list.
  Group info is unchanged apart from the shared fixes. Bug found while wiring this:
  `iconSpan()` never emitted the `ir-icon` class the stylesheet already styled, so
  every info row drew a default 300×150 px SVG — icons are now 20 px. Phone stays
  absent for peers (the API only returns it to the owner). Shell cache
  `atutu-shell-v113`, asset stamp `20261118-user-info` (the previous `app.js` stamp
  `20261118-att-currency` was folded into it — both changes ship together).
  Verified in Chrome against a live local session (real data plus a mocked
  `/users/{id}` payload for the fields the seeded demo accounts do not carry):
  chips, bio, website link, birthday/age, gender, member-since, blocked variant
  and the untouched Group info render; only the pre-existing Reverb WebSocket
  errors remain in the console. No PHP or API changes, so no new test coverage.

- **Sidebar entries became an icon-only swipe rail** (2026-11-18): the six stacked
  Mini apps / Moments / Wallet / Music Studio / Partner / Admin buttons under the
  `#sidebar-ad` advertise card are now wrapped in `nav#miniapps-rail`
  (`public/web/index.html`) and render as colour-filled 38 px gradient tiles with no
  captions or chevrons — horizontal `overflow-x` + `scroll-snap` rail (`.miniapps-rail`,
  hidden scrollbar) so the row swipes when it overflows, and `.music-entry-icon` moved
  from a pale tint to a rose gradient to match the other tiles. The removed text is not
  lost: each tile carries a `title`/`aria-label`, `updateWalletEntrySub()` now writes the
  live balance into `#wallet-entry`'s tooltip (the `#wallet-entry-sub` node is gone),
  `setMomentsBadge()` prefixes its count with *Moments —*, and the unread badge overlays
  the icon corner. Element ids, click wiring and `.active` state are unchanged. Asset
  stamp `20261118-icon-rail`, shell cache `atutu-shell-v110`. Verified in headless
  Chrome at 1280 px and 380 px: four tiles render icon-only below the Advertise card,
  hidden partner/admin entries collapse, badge sits on the Moments corner, tooltips carry
  the captions.

- **Admin image uploads for shop products and market-price items** (2026-11-18): admins can
  now attach a real photo in both catalogues instead of pasting URLs. Shop products: the
  admin editor's Media panel (`resources/views/admin/shop/products/form.blade.php`) takes an
  Image URL or a file upload (JPG/PNG/WebP ≤ 5 MB, live preview; an upload wins over the URL
  and replaces the stored file). The storage logic was extracted into shared
  `App\Modules\Shop\Support\ProductImageStorage` (on `ATUTU_SHOP_IMAGE_DISK`, files under
  `shop-products/{id}`, old file deleted only when the replaced URL points into that folder)
  and the vendor + contributor controllers now use it instead of their duplicated helpers.
  Market Prices: `market_price_items.image_url` (migration `2027_03_03_000001`, Ran on the
  local MariaDB), `App\Modules\MarketPrices\Support\MarketPriceImageStorage`
  (`ATUTU_MARKET_PRICES_IMAGE_DISK` / `_MAX_KB`, files under `market-prices/items/{id}`),
  upload + "Remove this image" on `/admin/market-prices/items` (upload replaces, delete
  purges the file), and `image_url` now flows in every item payload (board cards, detail,
  alerts, reports). The member web app renders the photo in the price-detail hero and report
  head (`priceItemMedia` with the old category-icon fallback, `.price-detail-photo`), shell
  cache `atutu-shell-v109`, asset stamp `20261118-item-images`. Ops fix found during live
  verification: `public/storage` was an empty real directory so every public-disk upload
  404'd — replaced with the `php artisan storage:link` junction and verified an uploaded PNG
  serves HTTP 200. Note: stored URLs use `APP_URL` (`http://atutu.myanmanetwork.com`), which
  does not resolve on this machine — point it at `http://localhost/Atutu/public` or add a
  hosts entry to see uploads locally (pre-existing convention for all public-disk images).
  Coverage: `AdminProductFormTest` (create-page upload field, upload-on-create, upload
  replaces URL + old file, non-photo rejected) and `MarketPricesTest` (upload/replace/remove
  cycle purges files, non-photo rejected, `image_url` reaches detail + board payloads); full
  suite green — 2 skipped, 1790 passed (18,275 assertions).
- **AI layout automation on Gemini** (2026-11-18): the platform AI key is live and the
  scheduler can now spend it on layouts. `AiClient` gained `generateJson(prompt)` —
  Gemini JSON mode (`responseMimeType`), fence-tolerant parsing, strict per-target
  normalisation, template fallback on any failure. New `ai:layouts:generate`
  (`app/Modules/Integrations/Console/Commands`), scheduled hourly
  (`routes/console.php`), gated by `atutu.ai_layout.enabled` (Settings → Integrations →
  AI assistant: enabled / apply / auto-queue / per-run budget). Three targets in
  `app/Modules/Integrations/Ai/Layouts`: `business_page` orders the public page blocks
  from `BusinessResource` reality and, when applying is on, writes
  `businesses.page_layout` (new migration) exposed in the business payload;
  `app_theme` proposes the platform palette and applies it through
  `SettingsRepository` (Settings → Theme); `cinema_seats` plans rows/seats/aisle for
  showtimes and applies through `CinemaTicketingService::generateSeats` only to empty,
  unsold screens. Suggestions land on `ai_layout_requests` (migration) with driver,
  model, attempts, error; manual `--enqueue`/`--refresh` regenerate one subject;
  manual rows jump the queue. Storage: the key/model wiring was re-verified live —
  `gemini-3.8-flash` (the shipped default) hangs from this network while
  `gemini-3.5-flash-lite` answers in ~1.5 s, so `.env` now pins
  `GEMINI_MODEL=gemini-3.5-flash-lite`; direct calls are region-blocked
  (400 `User location is not supported`) and the system-level `HTTPS_PROXY`
  (127.0.0.1:1080) carries traffic fine, including from Apache. The PHP CLI
  (winget 8.4) had no CA bundle — every artisan HTTPS call died with cURL 60 — fixed
  by pointing `curl.cainfo`/`openssl.cafile` at XAMPP's
  `apache\bin\curl-ca-bundle.crt`. Coverage: `AiLayoutTest` (11 tests: JSON-mode
  request shape, validation, fallbacks, applying, command gating and budgets,
  auto-queue dedupe); `AiIntegrationTest` and `DhammaAiTest` still cover the driver
  and chat flows.
- **Useful tile data + home price answer** (2026-11-18): the mini app tiles now answer a
  real question instead of showing counts alone, using the data each module already owns.
  Market Prices shows the newest approved reference quote (Diesel → Octane 92 → 24K gold)
  with its age (`Diesel 2,800 ATT · 1d`, warning after two days) and resolves the region
  from the member's city; Nearby counts places inside a 5 km walk (hidden without
  coordinates); Locations names the nearest township within 25 km (`Downtown · 1 km`);
  Bus Guide shows the cheapest YBS fare; Restaurants appends visible deals; Income totals
  this month's ledger earnings through `IncomeService` (same ledger as the Income hub);
  Lost & Found prioritises claims awaiting review, then the member's own open posts, then
  open posts within 10 km. Weather reads a new `weather:monitor` cache refreshed every 15
  minutes (scheduled in `routes/console.php`, config under `weather.monitor`) so status
  never calls upstream; Flight Radar reads the cached OpenSky snapshot (`cachedSummary()`)
  without spending a lookup, labelling sample data. The web mini home gained a
  **Today’s prices** strip from the public `/prices/meta` (Yangon default, region, items
  tracked, updated date) with cards opening the existing price detail; the shell was
  cache-busted for the change (now `20261118-item-images` / `atutu-shell-v109` after the
  later item-image pass). Coverage:
  `MiniAppUsefulStatusTest` (8 tests), plus monitor/flight-radar cases in `WeatherTest`
  and `FlightRadarTest`; `MiniAppStatusTest` updated for the restaurant deal suffix.
- **Automation + API/web-shell stabilisation** (2026-11-18): two finance checks that only
  existed as manual commands are now scheduled — `trade:reconcile --json` daily at 02:15
  and `ledger:reconcile --json` daily at 03:00 — and `composer dev` now starts
  `schedule:work` beside serve/queue/pail/vite. The full suite could not even load:
  `PointBidDisputeTest` ended a chained call without `assertOk()`, used the removed
  `PointBidPrivateTransaction::STATUS_PENDING`, and `ActivityOutcome` declared `acted()`
  both as a factory and a predicate (fatal when `model:prune` scans `app/Modules`); the
  test now asserts the empty open queue with `STATUS_AWAITING`, and the predicate is
  `isActed()`. The repaired suite surfaced a real API bug: `GET /api/v1/admin/pointbid/disputes?open_only=true`
  returned 422 because Laravel's `boolean` rule rejects the literal "true"; validation now
  accepts `true/1/'true'/'1'` and the false forms. `phpunit.xml` and
  `phpunit.mysql.xml` raise `memory_limit` to 1024M because the suite now exhausts 512M
  (1,745 tests / 18,047 assertions; the lone mid-run failure came from a Simulation file
  being rewritten concurrently and passed on re-run). Web shell: the sign-in method
  switcher is a proper tablist (roles, roving tabindex, Left/Right/Home/End), the skip
  link exists only after login, focus moves to `#main-view` on entering the app, and
  `app.js` is cache-busted at `20261118-ui-a11y` with shell cache `atutu-shell-v106`.
- **Yelp-style place detail pages** (2026-11-17): the Business detail screen is now
  a photo-mosaic header + rating/price/category head + action rail + tabbed
  Overview/Menu/Photos/Reviews/About/Nearby panes beside a sticky sidebar (Leaflet
  location card, hours, contact, *Good to know*), and the shared primitives behind
  it — `bizMosaic`, `bizTabs`, `bizMapPanel`, `photoLightbox`, `placeRow` — also
  style the Businesses and Nearby result rows. A new **Location detail** view
  (`location`, `openLocationDetail()`) gives each area the same treatment
  (stat chips, category chips, Overview/Places/Food/Photos panes with client-side
  search, an area map with a pin per place, and *Neighbourhoods nearby* ranked by
  Haversine distance); it is reached from the Locations cards and from Nearby's
  *Area guide* link. No endpoint or response shape changed — the location page is
  assembled from `GET /areas` + `GET /businesses?area=`. Client-only:
  `public/web/app.js`, `public/web/styles.css` (shell and the shared `?v=` asset
  stamp were bumped with the change). `public/web/preview-places.html` is a no-login
  style sheet for the three screens with a switcher: A = the shipped photo-first
  layout, B = compact single column, C = card wall (B and C are preview-only).
- **One pinned accent per module** (2026-11-17): `MiniAppPalette` is the authority
  for module colour. Manifests resolve through it, the admin launcher now refuses
  any colour another module owns (`MiniAppAccentService`; seeded slugs are locked,
  custom tiles draw from a reserved-free pool), `GET /api/v1/mini-apps` carries
  `gradient` beside `color`, and `GET /api/v1/app/config` ships
  `data.mini_apps.accents` so the Flutter client renders from the contract instead
  of hardcoded hexes. Web chrome was swept in `public/web/styles.css` (54
  declarations repainted by the audit plus 9 hand-checked follow-ups) and
  `public/web/app.js` (bills category/provider tiles off the Stays and Coupons
  accents, delivery map markers and courier defaults off Wallet teal / HireMe
  violet / Coupons cyan, PointBid's manifest off Dictionary violet, meditation now
  defaults to its own accent, shell cache bumped). Migration
  `2027_02_12_000001_align_courier_partner_colors` is Ran on MariaDB (2 rows).
  `tests/Feature/MiniAppAccentTest.php` → 8 tests / 192 assertions.

- **Jobs v3 — LinkedIn parity** (2026-11-15): the Jobs module now works the way
  LinkedIn does on all four surfaces.
  **Company pages**: `job_companies` + `job_company_follows`.
  `JobCompanyService::resolve()` attaches `job_postings.job_company_id` by
  business → slug → case-insensitive name and creates a page only for a
  genuinely new employer, so duplicate names never split a company.
  `POST /jobs/companies/{company}/media` stores logo/cover (temporary URLs, 6 h
  default), follows carry `notify`, and a new live posting fans out to followers
  unless disabled with `ATUTU_JOB_COMPANY_NOTIFY_FOLLOWERS=false`.
  **Candidate profile + Easy Apply**: `job_candidate_profiles` with
  `job_candidate_experiences` / `job_candidate_educations` (headline, skills,
  links, salary expectations, `open_to_work`, `is_discoverable`) and a resume on
  the private `local` disk (`ATUTU_JOB_RESUME_MAX_KB` 5 MB, 15-minute signed
  downloads). `job_screening_questions` (types `text|choice|yes_no`, max 8) are
  authored on the posting; `POST /jobs/{job}/apply` stores the answers plus a
  profile snapshot that only the employer can read.
  **Discovery**: `GET /jobs/recommended` scores a 120-posting window against the
  profile, skips applied-to and recently viewed postings and returns a `reason`
  per card; `GET /jobs` gains `workplace`, `seniority`, `company_id`, `posted`,
  `salary_min`, `easy_apply`, `following` and `exclude_applied`; saved searches
  (`job_saved_searches`, `filter_rules` JSON + `notify` + `last_seen_at`) are
  digested by `jobs:maintain`.
  **Recruiter pipeline**: `GET /jobs/{job}/pipeline` boards applicants
  Applied→Screening→Shortlisted→Interviewed→Offer→Hired,
  `POST /jobs/applications/{application}/stage` moves a card with a note,
  `PATCH .../annotate` sets tags (max 10) and a 1–5 rating, `POST .../chat`
  opens one thread per applicant pair, `GET /jobs/{job}/insights` reports the
  funnel, and `GET /jobs/candidates` is a talent search gated to employers with a
  posting that never returns resumes.
  Migrations `2027_01_16_000001_create_job_company_tables`,
  `2027_01_16_000002_create_job_candidate_tables` and
  `2027_01_16_000003_create_job_screening_tables` are **Ran** on local MariaDB
  (`migrate:status` reports zero pending). Admin gains **Jobs → Companies**
  (name/industry/status filters plus audited hide-publish and verify-badge
  toggles). The member web client adds the `job-profile`, `job-company`,
  `job-pipeline` and `job-search-results` screens. `docs/openapi.yaml` documents
  36 new operations. Tests: `JobCompanyPageTest` 8/79,
  `JobCandidateProfileTest` 6/94, `JobEasyApplyTest` 4/76, `JobDiscoveryTest`
  5/141, `JobPipelineTest` 5/146, `AdminJobTest` 5/34, `ApiDocsTest` 5/20 —
  **38 passed / 590 assertions**.

- **Hledan Market detail pass** (2026-11-13): the flagship street-market listing
  is no longer sparse. `HledanMarketSeeder` (local/testing, last in
  `DatabaseSeeder`) recategorises Hledan as `market`/`wet_market`, moves it to a
  new Kamayut area, writes a four-paragraph Hledan Junction guide, sets a
  06:00–22:00 schedule with an `hours_note`, seeds four photos under
  `public/web/media/hledan-market/`, facility/service/payment/tag chips, two
  stall promotions, three reviews attributed to the seeded demo accounts (4.3
  avg) and five days of produce quotes at the market coordinates. The business
  detail screen now shows **Prices at Hledan Market** (nearby price quotes
  filtered to the listing, produce-first, deep links to price detail), keeps
  About paragraphs separate, and renders the taxonomy/services/payment/tag
  blocks. `BusinessResource` expands relative media paths to absolute URLs
  (works under `/Atutu` without `storage:link`) and returns `rating_breakdown`
  keyed 5→1 via `$preserveKeys` (fixes the review bars). Tests: Business 68,
  MiniApps 28, MarketPrices 21 — all green. Assets `20261113-hledan-v4`, shell
  cache `atutu-shell-v96`.

- **System-wide platform polish** (2026-11-13): four tracks landed together.
  (1) *Public API performance* — `ConditionalGet` middleware adds `ETag`,
  `Cache-Control` (`public`/`private`, `max-age`, `stale-while-revalidate`)
  and `Vary` to read-only catalogue GETs; matching `If-None-Match` returns
  `304`. A `catalog-read` limiter (240/min per IP) emits `X-RateLimit-*`.
  (2) *Member PWA* — service worker gains a stale-while-revalidate runtime
  cache restricted to public catalogue paths (`atutu-api-v1`), a skip link,
  an offline banner, visible focus rings and notification skeletons/empty
  states. (3) *API platform* — legacy `/api` responses send `Deprecation`,
  `Sunset`, `Link rel="successor-version"` and `Warning`; `X-Request-Id` is
  documented alongside caching; admin gains a **System health** page
  (`admin/system/health`) reusing the public health checks plus failed-jobs
  visibility. (4) *Notifications* — `NotificationCategory` maps every type
  into seven groups; `/notifications` accepts `state|group|type|with_counts`,
  new `/notifications/counts` returns whole-inbox tallies, and
  `read-all` is scopeable by group/type. The PWA renders group chips with
  unread badges, scoped mark-all, realtime count sync and push deep links
  (`?notif_target=`); admin gains a **Delivery** tab (channels, device reach,
  push failures, 7/14-day volume). Config lives in `config/atutu.php` and
  `.env.example` (`ATUTU_HTTP_CACHE*`, `ATUTU_CATALOG_READ_PER_MINUTE`,
  `ATUTU_LEGACY_API_*`). Tests: `PublicHttpCacheTest`, `NotificationCenterTest`,
  `AdminSystemTest`; full suite **1,595 passed / 2 skipped / 15,611
  assertions**. Browser-checked as @aung: chips/counts, scoped mark-all
  (money cleared, work/social untouched), offline banner toggle. Assets
  `20261113-notify-v3`, shell cache `atutu-shell-v92`.

- **Income universe — Phase 3 of the jobs/economy vision** (2026-11-13): every
  way a member earns is now visible, comparable and searchable in one place.
  `IncomeService` maps wallet reasons into seven streams (work/HireMe, crew,
  business sales, creator, services & gigs, rewards, savings interest), nets
  reversal debits out of every figure and derives tiers from trailing-12-month
  income (`config/atutu.php` → `economy.tiers`: starter, earner, professional,
  high, elite). Members publish an opt-in `income_profiles` row (headline,
  chosen streams, monthly goal, currency, visibility, amount visibility). The
  public leaderboard only lists `is_public` profiles, shows rank/tier even when
  amounts are hidden, and always lets a member see their own amount. Endpoints:
  `GET /income/summary`, `/income/leaderboard` (period 30d/90d/12m/all,
  category, limit), `/income/opportunities`, `GET|PATCH /income/profile`, plus
  `GET /discover?q=&types=&group=&limit=` covering twelve types in five groups
  (jobs, crews, professionals, businesses, products, marketplace listings,
  courses, events, stays, tours, wellness venues and artists). Admin gains an
  **Income universe** console (`admin/economy`: platform stats, per-stream
  totals with shares, period filter, profile filters/sort, publish/hide and
  show/hide amount actions, profile drill-down with rank and six-month trend,
  profile and stream CSV exports) under Commerce. The member PWA gains an
  Income hub (tier, goal, streams, six-month chart, opportunities, leaderboard,
  recent income, public-profile card), a high-earners board, the public-profile
  editor and a universal search screen reachable from the home hero, an empty
  home search, wallet shortcuts and the seeded Income mini app. Browser-checked
  as @aung (hub, leaderboard with a published profile, profile save, search
  across jobs/businesses/marketplace/events/wellness, group filters and
  result navigation). README documents the endpoints, streams, tier thresholds,
  privacy rules, discovery groups and config. `MiniAppIconSet` gains
  `trending_up` (the seeded Income app) and `search` (the seeded Lost & Found
  app was also unrenderable), so `MiniAppWiringTest` now passes. Public
  discovery and the leaderboard never fall back to a member's phone number
  (name → `@username` → business name), and discovery prices show "per hour"
  for professionals. Tests: `IncomeUniverseTest` 8/97, `AdminEconomyTest`
  3/28, full suite **1,582 passed / 2 skipped / 15,517 assertions**, API
  docs/surface/admin smoke green. Assets `20261113-income-v2`, shell cache
  `atutu-shell-v90`.

- **Crew economy — Phase 2 of the jobs team vision** (2026-11-13): crews are now
  first-class economic units across Jobs, HireMe!, wallets, admin and the member
  PWA. A crew applies to a job or bids on a HireMe! request as one unit; the
  payout plan is snapshotted in basis points at application time (the lead takes
  the remainder so every plan totals 10000). When the invoice settles, earnings
  are split into member wallets under `WalletTransaction::REASON_TEAM_EARNING`
  (clearing account `hire_clearing`, reversal reason mapped too) with
  `job_team_earnings` audit rows unique on `(invoice_id, user_id)`. Both the
  modern `HireSettlementService` and the legacy escrow `HireMeService::complete`
  path are team-aware, and crew invoices carry `team_id`. Employers can review a
  crew after completed work; reviews refresh cached `rating_avg`/`reviews_count`
  and crews cache `completed_engagements` and
  `total_earnings`. Migration `2027_01_11_000001` adds
  `job_team_engagements.job_application_id` (backfilled from the old metadata
  JSON) so job applications expose `team` and `team_engagement` without N+1.
  Endpoints: `GET /job-teams` (filters/sort/cursor), `/job-teams/mine`,
  `/job-teams/slug/{slug}`, `/job-teams/earnings/mine`, `/job-teams/{team}/dashboard`,
  `/earnings`, `/reviews`, `/engagements`, `POST /job-teams/{team}/jobs/{job}/apply`,
  `POST /job-teams/{team}/hire-requests/{serviceRequest}/bids` (source `crew`
  allowed), `PATCH|DELETE /job-teams/{team}/members/{user}`, and
  `GET /engagements/mine`, `GET /engagements/{engagement}`,
  `POST /engagements/{engagement}/withdraw|review`. Admin gains a full crew
  console (`admin/jobs/teams`, show, verify/unverify, suspend/reactivate, review
  moderation, CSV export) with a Crews tab under Jobs. Members get Crews
  discovery, crew profile with payout plan editing, create/edit crew, crew
  earnings, apply/bid as a crew, and crew badges/review actions on employer
  application screens. Migration Ran; `JobTeamEconomyTest` 3/58,
  `JobTeamTest` 7/56, `AdminJobTeamTest` 4/30, docs/surface/admin smoke green;
  full suite **1,568 passed / 2 skipped / 15,365 assertions**. Browser-checked
  the PWA as @aung (Crews discovery, crew profile with payout plan, crew
  earnings, and the Apply-as-a-crew form) and removed the QA crew afterwards.
  Assets `20261113-crews-v6`, shell cache `atutu-shell-v87`.

- **Nearby / Businesses / Locations enhancement** (2026-11-13): the three
  discovery screens now surface backend capabilities that were previously
  unused. Nearby wires `q`, `open_now`, `price_level`, `sort`, `counts` and
  `total` into search/voice, chips, pickers and a result summary, with a
  widen-radius empty state. Businesses adds a city-grouped area picker,
  *Featured*, the full price/sort set, a live filter summary and *Clear filters*;
  business detail adds website, gallery, amenities and a review summary, plus a
  dedicated Reviews screen (breakdown bars, `my_review` prefill, star + comment,
  `before_id` pagination, update/delete). Locations gains city chips, a summary
  count, photo cards and a *Near me* Haversine sort. A second pass adds a
  Leaflet/OSM map toggle to Nearby (colour-coded pins, rating/distance popups,
  detail links, `mini.cleanup` teardown) with explicit-centre support, live
  review aggregates plus *Verified* / *Featured* / *Shop* / "N offers" badges on
  business cards, a *More places nearby* row on business detail, and a sort
  picker plus place totals on Locations. `BusinessController::index` now
  eager-counts visible promotions so `promotion_count` is populated; the OpenAPI
  contract is unchanged. Assets `20261113-places-v4`, shell cache
  `atutu-shell-v85`.

- **Discovery filters, distance and pagination** (2026-11-13): a second pass over
  Nearby / Businesses / Locations / Restaurants. `BusinessController` adds
  `city`, `min_rating`, `has_promotions`, `verified`, optional `lat`/`lng`
  distance annotation, `radius_km`, `sort=distance`, offset `page`, and returns
  `total`/`page` (cursor `before_id` still works); business cards now carry
  eager `reviews_count`, visible `promotions_count` and `reviews_avg_rating`.
  Business reviews accept `page`, `rating` and `sort` (`newest|highest|lowest`)
  and return `filtered_count` alongside the global rating summary. Nearby adds
  `featured`, `has_promotions`, `verified`, `min_rating`, `page` and
  `has_more` with the 500-row in-memory cap preserved. Restaurants add
  `offers` (platform or vendor coupons with remaining uses), `page`, and return
  `total`/`has_more`/`page`; `RestaurantResource` exposes `has_offers` plus the
  linked business township/coordinates, and coupon decoration is prefetched once
  per page instead of per vendor. Areas expose `restaurant_count` next to
  `business_count` (cache key `atutu.miniapps.areas.v2`). The PWA wires these
  into Nearby (*Deals* / *4★+* chips, paging, clear/widen states), Businesses
  (*Nearest* with geolocation, deals/rating chips, totals), Business Reviews
  (rating chips + sort + paged *Load more*), Restaurants (city-grouped township
  picker, *Deals*, *Newest*, paged results, summary and township on cards) and
  Locations (*Most restaurants* sort plus per-card counts). OpenAPI updated;
  assets `20261113-discovery-v5`, shell cache `atutu-shell-v86`. Tests:
  `MiniAppsTest`, `RestaurantTest`, `ApiDocsTest`, `ApiSurfaceContractTest` pass.

- **Live status on Mini app tiles** (2026-11-13): `GET /api/v1/mini-apps/status`
  returns a per-member summary map for the active registry, and every launcher
  tile renders its `label`, `tone` and optional count badge under the app name.
  `MiniAppStatusService` derives each entry from the same records the module
  screens read: wallet balance (with a frozen warning), rewards points,
  membership and Mingalarpar expiry, cart and active orders, red packets sent,
  bill accounts, delivery and taxi in-flight state, upcoming stay, event ticket,
  dining, cinema, tour and wellness bookings, job applications and postings,
  trade and marketplace inquiries/offers, HireMe offers and jobs in progress,
  courses, today's Paded beads, moments from the last day, trip alerts, ads,
  market-price alerts and catalogue counts for the discovery apps. Apps with no
  signal are omitted, so the client falls back to the plain tile; the status
  request fails soft without breaking the registry grid. Assets
  `20261113-mini-status`, shell cache `atutu-shell-v82`; OpenAPI and README
  updated. Tests: `MiniAppStatusTest` (4 tests, 20 assertions) pass.

- **Full mini-app wiring pass** (2026-11-13): all 38 seeded mini apps now resolve
  consistently across the registry, launcher and notification deep links.
  `MiniAppPalette` gained `dining`/`cinema`/`tours`/`wellness` and the local
  `mini_apps` rows were reseeded so every tile uses its canonical colour.
  `MiniAppIconSet` gained `self_improvement`, `hotel`, `ticket`, `movie`, `tour`,
  `spa` and `price_check` line icons, and the client `MINI_APP_ICONS` map now
  covers `campaign` (Advertise) and `image` (Moments). `MINI_SERVICE_MYANMAR`
  gained mindfulness and trip-alert aliases, and `MINI_HOME_INTENTS` grew from
  five to seven lenses (adding **Enjoy** and **Money**) so every seeded slug is
  reachable from at least one intent. `notificationTargetView` now deep-links
  bills (`bill-payment` by `payment_id` or the category-filtered `bills` list),
  delivery (`delivery-detail` by id or tracking code), donations
  (`donation-campaign` / `donation-mine`), PointBid (`market-detail` via the
  marketplace listing) and reports (notification inbox), and the handler is
  shared with the service worker. `sw.js` adds `push` and `notificationclick`
  handlers plus a `NOTIFICATION_CLICK` message bridge so a tapped push focuses
  the app and opens the target screen (shell `atutu-shell-v79`).
  Tests: `MiniAppWiringTest` (38-app palette/icon coverage, client
  palette/icon/search/intent coverage, and every API notification screen has a
  client deep link). Full suite: 1553 passed / 15,178 assertions (2 skipped).

- **Cinema v2 — reserved seating, waitlists and provider operations** (2026-11-13):
  migration `2027_01_08_000001_enhance_cinema_ticketing` adds venue
  `description`/`phone`/`amenities`, showtime `seat_layout`/`cancelled_at`/
  `cancel_reason`/`cancelled_by`/`reminder_sent_at`, per-showtime
  `cinema_showtime_seats` and the `cinema_watchlist_entries` /
  `cinema_waitlist_entries` tables. `CinemaTicketingService` gained `seatMap`,
  `generateSeats`, `createShowtime` (overlap check and derived `ends_at`),
  `rescheduleShowtime` (notifies buyers), `cancelShowtime` (full refunds and
  waitlist closure), `settleShowtime`/`settleOrder` and `checkIn`, while
  `purchase` locks seats, validates exact seat selection, releases seats on
  refunds and converts the buyer's waitlist entry. Public routes add
  `GET /cinema/venues`, `/cinema/venues/{slug}` and
  `/cinema/showtimes/{id}/seats`; authenticated routes add watchlist
  (`GET|POST /cinema/watchlist`, `POST .../toggle`, `DELETE .../{slug}`),
  waitlist (`GET /cinema/waitlist`, `POST|DELETE /cinema/showtimes/{id}/waitlist`)
  and provider operations (`dashboard`, create/reschedule/cancel showtime,
  check-in, settle and showtime orders). Admin `/admin/cinema` gains
  create/status forms for venues and movies, showtime scheduling, reschedule,
  cancel, check-in and forced refunds. The PWA adds `cinema-venues`,
  `cinema-venue` and `cinema-watchlist` screens, an interactive seat map with
  max-per-order enforcement, waitlist join/leave, watch toggles, e-ticket
  passes with QR and copy, and a grouped showtime picker on venue pages
  (assets `20261113-cinema-v4`, shell cache `atutu-shell-v81`). `CinemaSeeder`
  is idempotent, schedules through the service (seat rows and derived
  `ends_at`) and seeds two venues, three movies and eight showtimes (two with
  reserved layouts, one sold out). `php artisan cinema:showtime-reminders` is
  scheduled every 30 minutes and reminds each showtime once. OpenAPI documents
  all new paths. Tests: `CinemaModuleTest` 10 passed / 217 assertions;
  `BookingModulesTest`, `ApiDocsTest`, `ApiSurfaceContractTest` and
  `AdminPanelSmokeTest` pass together (24 passed / 1561 assertions).

- **Road-only taxi routes in Ride details** (2026-11-13): `TaxiRouteService` now tries
  `ATUTU_TAXI_ROUTING_FALLBACK_URLS` (default `https://routing.openstreetmap.de/routed-car`)
  when the primary OSRM host times out or rejects the request, with a configurable connect
  timeout, so a slow public demo router no longer forces a straight line. The rider ride
  screen accepts only `source=osrm` geometry: a failed or fallback response keeps the last
  road line, shows a *Road route · Retrying…* chip and retries with backoff (3 s → 30 s), and
  the dashed driver→pickup/dropoff link is fetched from the same router (refreshed after
  roughly 100 m of driver movement) instead of being a straight segment. Tests:
  `TaxiMapTest` 11/58 including the fallback-router case. Assets
  `20261113-taxi-road-route`, shell cache `atutu-shell-v77`; README and `.env.example`
  updated. Live-checked on ride 7: `/taxi/route` returned 200 and the ride map built the
  solid blue road polyline plus snapped access links (the in-app browser viewport is 0×0,
  so path geometry could not be visually sized).

- **Realtime location sharing with per-viewer permissions** (2026-11-13): migrations
  `2027_01_09_000001_add_location_privacy_to_users` and
  `2027_01_09_000002_create_location_shares_tables` add `users.location_privacy`
  (`everyone|contacts|nobody`), `location_shares` and `location_share_updates`.
  `LocationShareService` posts a `location` chat message and owns the share
  lifecycle: start (static or live with a capped duration), coordinate pushes,
  stop/revoke, lazy and scheduled expiry (`locations:expire` every minute), and
  superseding a previous live share in the same chat/source. Access is evaluated
  per viewer from conversation membership, an optional `selected` audience,
  contact visibility, and two-way blocks; removed participants and blocked users
  lose access immediately. Coordinates are never placed in message payloads —
  they are read from `GET /location-shares/{share}` or delivered on each
  authorised viewer's private `user.{id}` channel as `location.started`,
  `location.updated` and `location.ended`, so excluded participants never receive
  them over the conversation channel. Routes: `GET|POST
  /conversations/{conversation}/locations`, `GET|POST /location-shares`,
  `GET /location-shares/{share}`, `POST /location-shares/{share}/updates|stop`.
  The generic `POST /location-shares` accepts `visible_to` and
  `source_type`/`source_id` so other modules (Taxi, Delivery, HireMe, …) can
  start and stream a share without a conversation. Feature coverage:
  `tests/Feature/LocationShareTest.php` (14 scenarios, 120 assertions).

- **Lost and found with escrowed reward transfer** (2026-11-13): migration
  `2027_01_06_000001_create_lost_found_tables` adds `lost_found_posts` and
  `lost_found_claims`. `LostFoundService` owns the full lifecycle: publish,
  edit (reward deltas re-escrow/refund correctly), claim, accept, reject,
  withdraw, handover cancel, one-time-code confirm, dispute, admin
  release/refund, force cancel and scheduled expiry. Lost posts escrow the
  reward at publish; found posts escrow the owner's offered reward when the
  finder accepts. Escrow/paid/refund use `found_lost_reward_escrow`,
  `found_lost_reward_paid`, `found_lost_reward_refund` against the new
  `found_lost_clearing` system account, so the double-entry ledger stays
  balanced. Confirmed handovers pay the finder and award loyalty points via
  `found_lost_return` (once per claim). Routes are `GET|POST /lost-found`,
  `/lost-found/meta|mine|claims`, `/lost-found/{post}`,
  `/lost-found/{post}/cancel|claims`, `/lost-found/claims/{claim}` and
  `accept|reject|withdraw|cancel|confirm|dispute`; admin routes live under
  `/admin/lost-found` (list, claims, stats, cancel, resolve).
  `php artisan lost-found:expire` runs every ten minutes and refunds expired
  posts and unconfirmed handovers. The member PWA now ships the `lost-found`
  mini app (browse/search/near-me filters, create/edit with photo, post detail,
  claim form, my posts, claims inbox and claim actions with handover-code
  confirm), the mini-app registry exposes it with a status badge, `lost_found.*`
  notifications deep-link to `lost-found-post`/`lost-found-claim`, and the admin
  web console at `/admin/lost-found` adds filtered post/claim lists, detail
  pages, force cancel with refund and release/refund resolution. Feature
  coverage: `tests/Feature/LostFoundTest.php` (13 scenarios, 174 assertions)
  plus `tests/Feature/AdminLostFoundWebTest.php` (3 scenarios, 26 assertions)
  and the admin smoke-test route sweep.

- **Dining, cinema, tours and wellness booking verticals** (2026-11-13): four new
  modules extend the booking family alongside Stays and Events. Migrations
  `2027_01_05_000001_create_dining_tables`, `…_000002_create_cinema_tables`,
  `…_000003_create_tour_tables` and `…_000004_create_wellness_tables` add
  `dining_venues/tables/reservations`, `cinema_venues/movies/showtimes/orders/tickets`,
  `tours/departures/bookings` and `wellness_venues/services/appointments`. Public
  browsing (no token): `GET /dining/meta|venues|venues/{slug}|venues/{slug}/availability`,
  `POST /dining/venues/{slug}/quote`; `GET /cinema/meta|movies|movies/{slug}|movies/{slug}/showtimes`,
  `POST /cinema/movies/{slug}/quote`; `GET /tours/meta|tours|tours/{slug}|tours/{slug}/departures`,
  `POST /tours/{slug}/quote`; `GET /wellness/meta|venues|venues/{slug}|venues/{slug}/availability`,
  `POST /wellness/venues/{slug}/quote`. Authenticated endpoints create and manage
  bookings: `/dining/venues/{slug}/reservations`, `/dining/reservations[/{id}/cancel|seat|complete]`,
  `/cinema/showtimes/{id}/orders`, `/cinema/orders[/{id}/cancel]`, `/cinema/tickets[/{code}]`,
  `POST /tours/{slug}/bookings`, `/tour-bookings[/{id}/cancel|complete]`,
  `/wellness/venues/{slug}/appointments`, `/wellness/appointments[/{id}/cancel|check-in|complete]`.
  Provider/admin listing endpoints cover reservations, showtime orders, tour bookings and
  appointments. Services `DiningReservationService`, `CinemaTicketingService`,
  `TourBookingService` and `WellnessBookingService` own inventory locking, wallet debits,
  refunds and settlement; each has clearing accounts (`dining_clearing`, `cinema_clearing`,
  `tour_clearing`, `wellness_clearing`), platform-fee bps config and dedicated ledger
  reasons (`dining_*`, `cinema_*`, `tour_*`, `wellness_*`). Refund windows follow
  `atutu.dining.refund` (4h full), `atutu.cinema.refund` (24h full / 2h 50%),
  `atutu.tours.refund` (72h full / 24h 50%) and `atutu.wellness.refund` (12h full).
  Admin gains `admin.dining.index`, `admin.cinema.index`, `admin.tours.index` and
  `admin.wellness.index` with create/status/booking-action forms and nav entries under
  Commerce. Seeders `DiningSeeder` (3 restaurants), `CinemaSeeder` (2 venues, 3 movies,
  4 showtimes), `TourSeeder` (3 tours with departures) and `WellnessSeeder` (3 venues,
  6 services) run from `DatabaseSeeder`; `MiniAppsSeeder` registers `dining`, `cinema`,
  `tours` and `wellness`. The PWA adds `dining`, `dining-detail`, `dining-mine`, `cinema`,
  `cinema-detail`, `cinema-mine`, `tours`, `tour-detail`, `tours-mine`, `wellness`,
  `wellness-detail` and `wellness-mine` screens with search chips, live availability and
  quotes, wallet checkout and cancellation (cache `20261113-miniapp-icons`,
  shell `atutu-shell-v75`; `MINI_APP_ICONS` maps the seeded `movie`, `tour` and `spa`
  icon names to the film, route and meditation glyphs). OpenAPI documents all 52 new
  `/api/v1` paths and README has the module sections. Tests: `BookingModulesTest` 14
  passed / 206 assertions; `ApiDocsTest`, `ApiSurfaceContractTest` and
  `AdminPanelSmokeTest` (now rendering the four new pages) pass.

- **Mindfulness module and offline Padee counter** (2026-11-13): new `app/Modules/Mindfulness`
  module (tables `mindfulness_items` and `mindfulness_paded_sessions`, migration
  `2027_01_04_000001_create_mindfulness_tables`; `MindfulnessSeeder` seeds Dhamma books,
  MP3 talks, videos and practice entries). Member API: `GET /mindfulness/meta`, `/home`,
  `/items` (type/topic/search/page filters), `/items/{slug}` with related items, public
  range-capable media/cover streaming, and authenticated Padee `GET/POST /paded/sessions`
  plus `GET /paded/stats` (lifetime/today totals, streak). POST accepts a batch of up to 25
  locally recorded sessions and upserts on `(user_id, client_uuid)` so retries never
  duplicate. Admin CMS at `/admin/mindfulness` uploads covers and media to the configured
  disk and manages publish/feature/position. The `mindfulness` mini app adds home, library
  with topic/search filters, item detail (audio/video/PDF/practice), a bead counter
  (7/9/21/27/54/108 beads × up to 108 rounds, tap-to-count ring or Mala dots or Calm glow,
  chime, timer, notes), six colour themes and history.
  Sessions are stored offline in `localStorage` (`atutu.paded.v1`, `atutu.paded.active.v1`,
  legacy keys kept through the Padee rename) and sync when online, so counting works
  without a network. Assets
  `20261113-padee`, shell cache `atutu-shell-v73`; OpenAPI and README updated.
  Tests: `MindfulnessTest` 9 passed / 65 assertions. `ApiDocsTest` was briefly failing on the
  concurrently added tour/wellness/dining/cinema routes, which are now documented and pass. Live-verified in the browser: home, Padee counting/save/sync, history,
  theme and bead-look switching, mid-session round-target changes, library filters and
  item detail render with seeded content.

- **Consistent product vocabulary** (2026-11-13): added
  `docs/atutu/TERMINOLOGY.md` and aligned visible copy across the member app, admin
  console and merchant/partner portals. Voice search is now **Voice input** (member
  and admin mic controls, toasts and shortcuts), **Contributor** is **Creator** in
  shop royalty and book copy, the shop **Submissions** tab is **Contributions**, and
  visible **Users** labels are **Members** (aggregate stats use **User base**).
  **Live** stays the UI word for active/now while **Realtime** is reserved for the
  connection status and technical docs; **Rewards** remains points and **Earnings**
  remains money. API fields, DB columns, routes and code identifiers are unchanged.
  `php artisan view:cache` passes; focused admin/shop tests 36 passed / 726
  assertions.

- **Stays bookings and event ticketing** (2026-11-13): a new `Bookings` module
  adds two verticals. **Stays** lets members browse published properties
  (`GET /stays/meta`, `/stays/properties`, `/stays/properties/{slug}`,
  `/availability`, `POST …/quote`), book a room type and pay from the wallet
  (`GET /stays/bookings`, `/stays/provider/bookings`,
  `POST /stays/properties/{slug}/bookings`, `GET /stays/bookings/{stay}`,
  `…/cancel`, `…/review`, `…/check-in`, `…/check-out`). **Events** mirrors
  SISTIC-style ticketing (`GET /events/meta`, `/events`, `/events/{slug}`,
  `/events/{slug}/tickets`, `POST …/quote`; `GET /tickets/orders`,
  `POST /tickets/events/{slug}/orders`, `GET /tickets/orders/{order}`,
  `…/cancel`, `/tickets/mine`, `/tickets/codes/{code}`) plus organizer
  endpoints under `/tickets/organizer/*` for stats, door check-in, settlement
  and refunds. Inventory is concurrency-safe (`booking_room_inventory`
  `insertOrIgnore` + `lockForUpdate`; `quantity_sold` on locked ticket types),
  and every money move is double-entry through `WalletService` with dedicated
  clearing accounts and reasons (`stay_payment/refund/earning/fee/revenue`,
  `ticket_payment/refund/earning/fee/revenue`). Migration
  `2027_01_01_000001_create_booking_module_tables` is Ran. Admin gains
  Commerce → Stays, Commerce → Events and Commerce → Ticket orders pages;
  `BookingsSeeder` seeds three properties, six room types, past stays with
  reviews, three events with tiers and one paid demo order; `MiniAppsSeeder`
  registers `stays` and `events`. The PWA adds `stays`, `stay-detail`,
  `stays-mine`, `events`, `event-detail` and `tickets-mine` screens with live
  quotes, city/category filters, wallet checkout and cancellation. Invoice
  registry gains `stays` and `tickets` adapters. OpenAPI documents every new
  `/api/v1` path, README has the env table and module sections. Verified in the
  in-app browser against the local server: property list/detail with a live
  2-night quote, event list/detail with tier stock, no console errors beyond the
  pre-existing Reverb socket failure. Feature tests landed: `BookingsTest`
  (11), `EventTicketingTest` (11) and `AdminBookingsPanelTest` (3) pass with
  203 assertions, and `AdminPanelSmokeTest` now renders all ten booking admin
  pages. Testing found and fixed two real defects: the ticket purchase
  transaction did not capture `$totalQuantity` for its ledger metadata, and
  `BookingEventResource` called `count()` on a `MissingValue` whenever ticket
  types were not eager-loaded (500 on purchase responses).

- **Multi-market foundation and market-aware money** (2026-11-13): Atutu now
  runs as one global deployment with Myanmar, Thailand, Singapore and Malaysia
  seeded. New `countries` / `cities` tables (currency, dial code, timezone,
  locales, coordinates) with `MarketsSeeder` (idempotent), `CurrencySeeder`
  gaining MYR, and a local/testing-only `ExchangeRateSeeder`. `users` gained
  nullable `country_code` / `city_id`, editable via `PATCH /api/v1/me`.
  `ResolveMarket` middleware resolves a request-scoped `MarketContext`
  (headers `X-Atutu-Country` / `X-Atutu-City` → profile → phone dial code →
  `ATUTU_DEFAULT_COUNTRY`) and overlays the market currency onto every module
  currency config key; an empty directory falls back to `ATUTU_CURRENCY`.
  New endpoints `GET /api/v1/markets`, `/api/v1/market` and
  `/api/v1/currencies/rates?base=`. Money paths now quote the market currency
  instead of hardcoded `ATT`; wallet ledger legs always record the wallet
  currency and system contra accounts for non-base currencies use suffixed
  codes (`escrow:THB`). `CurrencyService::convert` scales by `minor_units` and
  can invert a stored FX pair (`ATUTU_FX_ALLOW_INVERSE`); cross-currency wallet
  moves are rejected. `MarketsTest`, `MarketCurrencyTest` and the extended
  `CurrencyTest` cover this (26 tests); broad regression 606 passed / 2
  skipped, `verify-migrations.sh` reproducible after regenerating the schema
  baseline (263 tables). Still open: cross-currency wallet migration when a
  user switches market, and multi-currency pricing/payout rollouts per module.

- **Voice search across the mini modules** (2026-11-13): every mini search bar now
  accepts voice input in **English or မြန်မာ**. A shared `voiceSearchControls` /
  `voiceSearchInput` module in `public/web/app.js` renders a language chip (current
  language, tap to switch) and a mic button; the choice persists in
  `localStorage` as `atutu.voice.lang`. `startVoiceSearch` drives the Web Speech
  API (`en-US` / `my-MM`), marks the mic while listening, stops a previous
  recognition, and maps `not-allowed`, `no-speech`, `audio-capture`, `network`
  and `language-not-supported` to explicit messages. Transcripts are applied
  through each surface's normal input handler, so the dictionary flips its search
  direction, shop navigates to the browse query and the rest re-run their typed
  search/typeahead. The services home additionally matches Burmese aliases per
  app and intent (ဈေး → Shop/Marketplace, ဘတ်စ်ကား → Bus Guide, အလုပ် → Jobs,
  အဘိဓာန် → Myanmar Dictionary, …) next to the English registry text. Wired into
  the services home, shop (home + browse), bills, dictionary, market prices,
  places, restaurants, menus, areas, bus guide, jobs, trade, marketplace,
  learning, partners, offers, donations, receipts and music. Assets
  `20261113-voice-search`, shell cache `atutu-shell-v61`; README updated.
  Verified in the in-app browser with a simulated `SpeechRecognition` result:
  the listening state, recorded language, Burmese filtering on the home,
  dictionary direction switch (`ဈေး` → Myanmar → English) and shop navigation
  (`coffee beans` → browse query) all passed, with no console errors beyond the
  expected Reverb WebSocket failure.

- **Voice search on every remaining search surface** (2026-11-13): the same
  `voiceSearchControls` helper now also drives wallet recipient and transaction
  search, the chat sidebar and new-chat searches, taxi pickup/dropoff, and the
  bus planner's start/destination stop pickers. A `compact` variant renders a
  short language pill (`EN` / `မြန်`) for narrow fields. The admin console loads
  `public/admin-voice-search.js` from the shared layout and auto-enhances every
  `input[type="search"]` (119 blades) with the same bilingual toggle; GET filter
  forms submit after a transcript, while `[data-auto-search]` fields keep their
  existing debounce. Assets cache-busted (shell `atutu-shell-v65` at the time of
  writing); README updated. Verified in the in-app browser with a
  simulated `SpeechRecognition`: chat search switched `my-MM` → `en-US` and back,
  Burmese `ဈေး` applied, wallet send/history, taxi place and bus stop mic
  controls filled their inputs with the recorded language, and the admin
  campaigns form submitted `?q=atutu` after an English/Myanmar transcript.
  `AdminPanelSmokeTest` passes (3 tests, 356 assertions).

- **Intent-led Mini apps home** (2026-11-13): the member home in `public/web/` now greets the
  member by name, searches the live `/mini-apps` registry as you type, and groups services into
  Find, Guide, Earn, Learn and Business. Intent cards and chips filter one services grid, a
  *Jump back in* row reads the last apps opened from `localStorage` (`atutu.mini.recent`), Enter
  opens the first search result, and the empty state offers suggestions. Grouping is
  client-side, so there is no API or schema change; unmapped registry apps still appear under
  *All services*. Assets `20261113-home-intents`, shell cache `atutu-shell-v60`; README updated.
  Verified in the in-app browser (LAN URL, temporary Sanctum token, now removed): 28 services,
  Find = 10, Guide = 5 (includes Public Services), search `job` = 1 result, no-match empty
  state, recents persisted after opening Jobs and Taxi. Screenshot unavailable because the
  in-app browser viewport is 0×0; console shows only the pre-existing Reverb WebSocket
  failures. No PHP/API changes.

- **Taxi estimates before the ride, invoices after it** (2026-11-13): the
  member invoice registry now treats only completed trips as invoices.
  `TaxiRideAdapter::listFor` / `findFor` filter to `completed` rides with a
  `final_fare`, so an in-flight ride stays a fare estimate and is absent from
  `/invoices?service=taxi` (and `GET /invoices/taxi/{id}` 404s until the trip
  ends). The ride screen labels the pre-trip card **Estimated fare** with a
  note that the final fare is invoiced on completion, hides that card for a
  completed ride, and auto-loads the single **Invoice** section (rider) or
  driver statement; the rider document is now labelled `Ride invoice` (it stays
  `Ride receipt` for a cancelled ride). Cancelled rides keep their cancellation
  receipt. Assets
  `20261113-taxi-invoice-estimate`, shell cache `atutu-shell-v78`.
  `TaxiInvoiceShareTest` extended (active ride absent from the registry and
  404 on detail); taxi + invoice suites 64/732 green.

- **Taxi invoice sharing for riders and drivers** (2026-11-13): completed and
  cancelled rides now expose a shareable invoice artifact. `TaxiInvoiceService`
  builds a rider receipt or driver statement (fare, tip, commission and net
  earnings), and `GET /taxi/rides/{ride}/receipt` adds `audience`, `document` and
  a `share` block. `POST|DELETE /taxi/rides/{ride}/invoice/share` mints or
  revokes an unguessable 40-character token (rotating when the other participant
  shares; TTL from `ATUTU_TAXI_INVOICE_SHARE_DAYS`, `0` = no expiry);
  `POST /taxi/rides/{ride}/invoice/email` emails the PDF to any address. Public
  consumers are the HTML page `/invoice/{token}`, JSON
  `GET /taxi/invoices/{token}` and PDF `GET /taxi/invoices/{token}/pdf`; public
  payloads drop rider phone/email, add `noindex`, and 404 after revocation or
  expiry. The ride screen replaces the old text-only Share button with a sheet
  that sends through Atutu chat (conversation picker + message API), WhatsApp,
  Viber, Telegram, Messenger, email, SMS, the native share sheet, copy link and
  PDF, and lets either participant stop sharing. The invoices registry
  (`/invoices?service=taxi`) now includes rides where the caller is the driver
  and labels them with the driver audience plus earnings. Migration
  `2026_11_29_000001_add_invoice_sharing_to_taxi_rides` (re-dated after the taxi
  table migration so `RefreshDatabase` works). Assets
  `20261113-taxi-invoice-share`, shell cache `atutu-shell-v58`; OpenAPI, README
  and `.env.example` updated. Tests: `TaxiInvoiceShareTest` 5/88 and
  `TaxiParityTest` + `InvoiceApiTest` re-run green.

- **Taxi route snaps to the road network with traffic-aware ETA** (2026-11-13): `TaxiRouteService`
  now requests OSRM alternatives, keeps the quickest road route and parses the response
  `waypoints` so pickup, stops and dropoff are snapped to the nearest drivable road; each
  endpoint returns `snapped`, `offset_m` and `road`, while `GET /taxi/route` adds `pickup`,
  `dropoff`, `base_duration_minutes` and a `traffic` block (`level`, `label`, `multiplier`,
  `delay_minutes`, `window`) from a configurable time-of-day model (`ATUTU_TAXI_TRAFFIC_*`,
  morning/evening rush, weekend lower). `duration_minutes` now includes that traffic delay.
  Rider web draws the road line, a dashed access link plus road dot when a pin is off-road,
  sets fit bounds to include both original pins, and labels the ETA chip
  `Light/Moderate/Heavy traffic · +N min · Follows roads`; the ride screen adds the same
  access links and a Traffic chip. Laravel's default TLS 1.2 pin was relaxed
  (`crypto_method => null`) because the OSRM demo host rejects TLS 1.2 from the XAMPP cURL
  build. Assets `20261113-taxi-route-snap`, shell cache `atutu-shell-v56`; OpenAPI, README
  and `.env.example` updated. Tests: `TaxiMapTest` 10/53 (new snapping/best-route and rush-hour
  cases); taxi suites 77/712 green. Live-verified in the in-app browser: Sule Pagoda → Yangon
  Airport drew a 489-point OSRM route, ETA `19.5 km · 49 min`, sub-label `Light traffic ·
  Follows roads`, dashed 351 m dropoff access link, route request 200 and auto-quote 201. The
  in-app browser viewport is 0×0, so Leaflet path geometry could not be visually sized.

- **Dictionary browse, quiz and asset management** (2026-11-13): built on the full-data
  import. `GET /dictionary/meta` now returns `alphabet.en`/`alphabet.my` (initial letters
  with entry counts, cached 10 minutes and invalidated by imports/admin writes) plus
  `stats.illustrated`. `GET /dictionary` accepts a single Myanmar letter (validation now
  allows any Unicode letter) and infers `direction` from the query or letter; Myanmar
  letter browsing orders by `myanmar`, and `before_id` cursor mode is a valid newest-first
  cursor instead of mixing an id filter with word ordering. `GET /dictionary/{entry}` adds
  lightweight `neighbors.previous`/`neighbors.next`. `GET /dictionary/quiz` accepts
  `direction=en|my`, returns `prompt`/`prompt_language` and guarantees four unique option
  labels (category/part-of-speech weighted distractors with a random fallback). Member UI
  now wires the previously unused `/dictionary/suggest` endpoint into a debounced typeahead
  dropdown, switches the letter browser between A–Z and က–အ, shows previous/next navigation
  on entries, and offers an English→Myanmar / Myanmar→English quiz switch. Admin entry
  editing gained `definition_html`, `keywords`, `frequency`, an illustration preview with
  `remove_image` (file deleted from the dictionary disk; single and bulk deletes also remove
  images), `quality=missing_definition|missing_keywords|missing_image` filters, and CSV
  export columns Source/Keywords/Frequency/Illustrated. Assets `20261113-dictionary`, shell
  cache `atutu-shell-v57`; OpenAPI and README updated. Tests: `DictionaryTest` 28 +
  `AdminEverydayModulesTest` 13 = 41 passed / 260 assertions; JS syntax checked. Live HTTP
  check with a demo token: meta returns 26 English + 60 Myanmar initials and 835 illustrated,
  `letter=က` returns Myanmar-ordered rows, suggest ranks `hello` first, reverse quiz returns
  four unique options, entry 1 shows `hellish`/`helm` neighbours. `ApiDocsTest` now fails only
  on the concurrently added invoice routes (all dictionary routes are documented); the
  concurrent invoice-sharing migration was later re-dated to
  `2026_11_29_000001_add_invoice_sharing_to_taxi_rides`, after
  `2026_11_17_000001_create_taxi_tables`, so `RefreshDatabase` suites run again.

- **Full English–Myanmar dictionary** (2026-11-12): the Dictionary module now ships the
  complete data from `soeminnminn/EngMyanDictionary` (21,984 SQLite rows → 20,940
  headwords, 835 base64 illustrations) and `saturngod/ornagai-V2` (English and
  Myanmar TSV indexes, Zawgyi transliterated to Unicode via an adapted MIT-licensed
  `ZawgyiConverter`), merged into the 120 curated entries instead of replacing them.
  Migration `2026_12_12_000001_add_full_data_to_dictionary_entries` (**Ran** on local
  MariaDB) adds `myanmar_search`, `definition_html`, `keywords`, `source`
  (default `atutu`), `source_ref`, `image_path`, `image_mime`, `frequency`,
  `is_curated`, a unique `(source, source_ref)` and a `source` index.
  `php artisan dictionary:import` (`--source=both|engmyan|ornagai`, `--download`,
  `--fresh`, `--no-images`, `--limit`) caches archives in
  `storage/app/dictionary-source` and decodes illustrations to the configured disk.
  Local result: **35,221 entries** = 121 curated + 20,940 engmyan + 14,160 ornagai,
  835 images. `DictionaryEntry::search()` is direction-aware (`en`/`my`, auto-detected
  from Myanmar code points) with exact > prefix > contains ranking; new
  `GET /api/dictionary/suggest` typeahead; `GET /api/dictionary` accepts
  `direction` and `letter`; `GET /api/dictionary/{entry}` returns the full
  `definition_html`, `keywords`, `myanmar_search`, `frequency` and a signed
  `image_url`. Member UI gained an Auto/English→Myanmar/Myanmar→English switch, a
  DOMParser-sanitized rich definition renderer (allowlisted tags), source/curated
  badges and entry illustrations; admin gained source filters, curated/illustrated
  stat cards, an entries-by-source panel and 20,000-char definitions.
  Tests: `DictionaryTest` 24 passed / 112 assertions (adds direction, suggest,
  full-definition and importer coverage with a temporary SQLite fixture);
  `AdminEverydayModulesTest` 12 / 80. `dictionary:import --fresh` is idempotent.
  Env: `ATUTU_DICTIONARY_SOURCE_DIR`, `ATUTU_DICTIONARY_IMAGE_DISK`,
  `ATUTU_DICTIONARY_IMAGE_URL_TTL`, `ATUTU_DICTIONARY_IMAGE_MAX_BYTES`.

- **Daily market prices** (2026-11-08): new `MarketPrices` module with migration
  `2026_12_26_000001_create_market_price_tables` (`market_price_categories`,
  `market_price_items`, `market_price_quotes`, `market_price_alerts`) and
  `MarketPricesSeeder` (8 categories, 41 commodities, 30 days × 6 regions of sample
  quotes in local/testing). Public API: `prices/meta`, `prices/items`,
  `prices/items/{slug}`, `prices/items/{slug}/history`, `prices/nearby`; member API:
  `prices/alerts` (GET/POST/DELETE), `prices/submissions` and
  `POST prices/items/{slug}/reports` (pending until admin approval when
  `require_approval` is on; report writes are throttled). `MarketPriceService`
  aggregates latest price and change, region comparison, history low/high/average,
  Haversine nearby shops and alert notifications (one per new quote).
  Admin `/admin/market-prices`: overview, item CRUD + CSV import/export, quote
  ledger with filters/CSV and publish/approve/reject/delete, member alert list;
  settings group at `/admin/market-prices/settings`. Web SPA: `prices`,
  `price-detail`, `price-report`, `price-alerts` and `price-nearby` screens
  (region/category chips, search/sort, featured and mover cards, 7/30/90-day chart,
  region comparison, report form with optional GPS pin, alert manager, nearby
  shops) plus a Mini apps tile. OpenAPI documents all 10 endpoints. Tests:
  `MarketPricesTest` 18/227, `ApiDocsTest` and `AdminPanelSmokeTest` green; live SPA
  smoke passed (board, detail, alert save, report submission and alerts list).
  Assets `20261108-marketprices1`, shell cache `atutu-shell-v49`.

- **Delivery operations parity with the marketplace spec** (2026-11-08): migration
  `2026_12_23_000001_enhance_delivery_operations` is **Ran** on local MariaDB (SQLite tests
  migrate it too; `starts_at`/`ends_at` use `dateTime` so MariaDB accepts the second window
  column). It adds `delivery_stops` (ordered, max 5), `warehouse_slots` (per-partner pickup
  windows generated on demand for 7 days, capacity 10), goods-receipt columns
  (`receipt_status/condition`, `received_by/note/at`), COD columns and nullable unique
  `client_id` keys on `delivery_events`/`delivery_track_points`. `DeliveryService` books and
  releases slots on create/cancel/reschedule, enforces in-order stop `arrive`/`depart`, blocks
  delivery while stops are pending, confirms/disputes receipts (note required for
  damaged/partial), records COD collection, emits one geofence event+notification per pickup/
  stop/dropoff radius entry, and dedupes replayed offline actions/pings by `client_id`. New
  endpoints: `GET /api/delivery/slots`, `POST /api/delivery/deliveries/{id}/receipt`,
  `POST /api/delivery/partner/sync` and
  `POST /api/delivery/partner/deliveries/{id}/stops/{stop}`; booking accepts `stops`,
  `warehouse_slot_id` and `payment_method` `cash`/`cod`; `meta` exposes receipt options and
  `policy.max_stops/geofence_radius_m`. Web SPA: booking stop rows, payment select and slot
  picker; detail route stops (plus map markers), COD/slot fare lines and a goods-receipt form;
  partner console stop actions, COD reminders, and an offline queue with "Sync now". Admin
  detail adds a route-stop table, receipt/COD/slot summaries; CSV export gains stops, slot, COD
  and receipt columns. OpenAPI/README updated. Tests: `DeliveryOperationsTest` 6/85 (slot
  reservation, stop order/delivery gate, receipt confirm/dispute, COD, offline dedupe, geofence
  once); delivery/partner/docs/admin suites 58 passed; full suite **1,288 passed / 12,115
  assertions** (2 skipped). Assets `20261108-deliveryops1`, shell cache `atutu-shell-v45`.

- **Job sharing, referral rewards and work teams** (2026-11-08): jobs can now be shared
  by link or into a team, and the sharer earns when someone they referred is hired.
  Migrations `2026_12_24_000001_create_job_team_tables` and
  `2026_12_24_000002_create_job_share_tables` add `job_teams`, `job_team_members`,
  `job_shares`, `job_share_rewards` and `job_applications.job_share_id` (all Ran on the
  local MariaDB). New `JobReferralService` issues 26-char ULID share tokens, attributes
  an application through `share_token`, blocks self-referral and employer self-shares,
  and pays rewards only on `status = hired`: `JobShareReward` rows plus a wallet credit
  under `WalletTransaction::REASON_JOB_REFERRAL_REWARD` (platform revenue counter-account).
  Payouts are idempotent (`unique(job_application_id, user_id)` + `lockForUpdate`), capped
  per user per month, and split `team_applicant_bps` (40%) to an active teammate applicant
  when the share came from a team. `JobTeamService` handles create/update/join (8-char
  case-insensitive invite code)/leave/remove and member caps. Endpoints:
  `GET /job-shares/{token}` (public), `POST /jobs/{job}/share`, `GET /jobs/shares/mine`,
  `GET|POST /job-teams`, `GET /job-teams/mine`, `GET|PATCH /job-teams/{team}`,
  `POST /job-teams/join`, `POST /job-teams/{team}/leave`,
  `DELETE /job-teams/{team}/members/{user}`, `GET /job-teams/{team}/shares`.
  Config/env: `atutu.jobs.referral.*` (`ATUTU_JOB_REFERRAL_ENABLED`, `_REWARD`,
  `_MONTHLY_CAP`, `_TEAM_BPS`, `ATUTU_JOB_SHARE_URL`), `atutu.jobs.teams.max_members`,
  `atutu.limits.job_shares`. Tests `JobReferralTest` (9) and `JobTeamTest` (7) pass with
  the existing jobs and docs suites (57 passed / 568 assertions). Vision and landing copy
  live in `docs/vision/ATUTU_VISION.md` and `docs/vision/LANDING_COPY_MM.md`.
  Known gaps: rewards are not reversed automatically when a hire is undone, there is no
  admin void endpoint for a paid reward, and invite codes cannot be rotated.
- **Rewards earned across every service** (2026-11-08): loyalty points are now awarded when
  the transaction completes, not only for shop/donations/wallet/membership. New
  `App\Modules\Rewards\Support\EarnProgram` resolves per-source earning rules from
  `config/atutu.php` → `loyalty.sources` (label, optional `earn_amount`,
  `points_per_amount`, `enabled`; global defaults inherited), and `LoyaltyService`
  (`pointsForSpend`, `awardSpend`) plus `PricingService` delegate to it so quotes and
  awards share one rate. Hooks added: taxi ride completion (`taxi_ride`, rider, final
  fare), bill payment (`bill_payment`, total), delivery completion (`delivery`, fee),
  Trade escrow full release and government completion (`trade_order`, total converted
  to shop currency via `FxService`), Marketplace sale status (`marketplace_sale`,
  accepted offer amount; private/PointBid listings excluded and ACTIVE restores the
  reversal), ad settlement (`ad_campaign`, actual `spent`), paid course enrolment
  (`course_enrollment`, price) and HireMe invoice settlement (`hire_invoice`, total,
  deduped across both completion paths). Idempotency stays on the
  `loyalty_source_unique` index; refunds reuse `reverseSpend`. `GET /api/rewards` now
  returns the resolved program under `data.sources` and history rows carry
  `source_label`; the web rewards screen lists "Where you earn". Config, README and
  OpenAPI updated. Tests: the nine affected feature suites
  (104 tests, 1,134 assertions) plus the full suite **1,240 passed / 11,622
  assertions** (2 skipped), OK.

- **Mingalarpar wording is card-based** (2026-11-07): Membership plans stay Atutu-only; every
  Mingalarpar member/partner/admin surface now says card, tier or cardholder instead of
  membership/member (eligibility and redemption messages, web mini-app and partner console,
  merchant portal, admin console, settings description, seeder and the local `mini_apps` row).
  API keys (`requires_membership`, `membership_required` / `membership_tier_too_low`) and the
  wallet `membership` payload key are unchanged for client compatibility. Assets
  `20261107-mingalarpar-cards`, shell cache `atutu-shell-v40`. Tests: Mingalarpar + Market +
  merchant portals + AdminMingalarpar 83 passed; `ApiDocsTest` + `AdminPanelSmokeTest` 8 passed.

- **Delivery lifecycle enhancement** (2026-11-07): parcel courier module now covers the full
  operations loop. Migration `2026_12_20_000001_enhance_delivery_lifecycle` is **Ran** on local
  MariaDB: `deliveries` gains driver, accepted/picked-up/in-transit/arrived/delayed/failed
  timestamps, failure reason, POD recipient/notes/GPS, rating, current location and indexes;
  `delivery_proofs.kind` distinguishes photos from signatures; `delivery_events` gains actor and
  coordinates; new `delivery_track_points`. Lifecycle is
  `confirmed → assigned → picked_up → in_transit → out_for_delivery → delivered`
  (declines return to `confirmed`; failures and cancellations are terminal). Endpoints:
  shipper `reschedule`, `rate`, `tracking`; partner console `GET /api/delivery/partner`,
  `GET .../jobs`, `GET/POST .../partner/deliveries/{id}/{accept,reject,pickup,transit,arrive,delay,deliver,fail,location}`.
  POD files are private (`ATUTU_DELIVERY_POD_*`), served through short-lived signed URLs with
  mime/size/count limits and deleted when the DB write fails. Driver pings are throttled by the
  `delivery-location` limiter, pruned to `points_limit` and broadcast on `delivery.{id}`;
  notifications fire for requested/assigned/declined/picked-up/in-transit/arriving/delayed/
  delivered/failed/cancelled/rescheduled/rated. Admin gained `/admin/delivery` (stats,
  courier/status/date filters, sort, CSV) and `/admin/delivery/{delivery}` (POD gallery, timeline
  with actors, route, driver, ping summary). Web SPA: live Leaflet map with trail and stale-signal
  notice, driver card, POD gallery, one-time star rating, reschedule form, and a partner job board
  with tabbed queue/active/done, one-tap lifecycle actions, location sharing and a POD capture form.
  `DeliverySeeder` back-fills drivers, lifecycle timestamps, POD, ratings and live track points, and
  generates seven demo POD photos plus a recipient signature (the eight-proof cap; GD, skipped
  when unavailable) so the admin gallery renders with real signed URLs.
  Tests: `DeliveryLifecycleTest` 8/100 (including the eight-proof cap: 8 photos pass, 9 photos and
  8 photos + signature are rejected with no files left behind), `DeliveryTest` 10,
  `AdminPanelSmokeTest` 3/346 (new pages and export), `ApiDocsTest` 8; full suite 1188 passed /
  2 skipped. Assets `20261107-pod-photo-limit`, shell cache `atutu-shell-v39`. OpenAPI, README,
  `.env.example` and admin nav updated.

- **Jobs v2 enhancement** (2026-11-07): saved jobs + category/keyword alerts, paid
  renew/repost/feature (wallet ledger reasons `job_renewal` / `job_feature`), expiry
  reminders via `jobs:maintain --reminder-days`, applicant withdraw, employer
  private notes and interview scheduling with a status timeline, and discovery
  (skills/tags, category + type + location counts, salary/ending sort, similar jobs).
  Migration `2026_12_14_000001_enhance_job_board` is Ran on local MariaDB
  (`saved_jobs`, `job_alerts`, `job_application_events` + posting columns). Admin
  Jobs settings exposes renew/feature fees, featured days, reminder window and the
  alert fan-out cap; the posting form accepts up to 12 comma-separated skills.
  Web mini-app gained Saved / My postings / My applications / Job alerts tabs,
  application detail with timeline + interview form, and the new discover filters.
  `docs/openapi.yaml` documents every new path. `tests/Feature/JobsEnhancementTest`
  → 8 passed / 98 assertions. Re-saving an unchanged employer form no longer
  duplicates timeline events or re-notifies the applicant.

- **API integration correctness sweep** (2026-11-07): the three live surfaces were verified.
  Legacy `/api` and `/api/v1` expose the same 655 paths with identical methods, and all 220
  distinct API paths called from `public/web/app.js` resolve on the legacy surface.
  `tests/Feature/ApiSurfaceContractTest.php` locks both invariants, and `ApiDocsTest` now
  checks HTTP methods (not only paths) against `docs/openapi.yaml`. Provider readiness:
  `/health` accepts Firebase SMS when project ID + API key are set and degrades when an
  enabled Wave gateway is missing credentials; `POST /auth/otp/request` returns 422 while
  Firebase Phone Auth is active instead of silently logging an undeliverable code. PHPUnit
  pins `SMS_DRIVER` / `PUSH_DRIVER=log` so the suite no longer inherits local integration
  settings. Full suite **1,112 passed / 2 skipped / 10,302 assertions**. Live probes: both
  health surfaces return 200 with `sms=firebase`; v1 responses stay enveloped and legacy
  responses stay raw. **Known blocker unchanged:** Firebase web phone login cannot succeed
  until a Web app is registered on `atutu-300cb`; the configured app ID is Android-only and
  the current API key returns `CONFIGURATION_NOT_FOUND` from Identity Toolkit.

- **Google Analytics in Settings** (2026-11-07): the existing `conversions`
  group is now labelled **Settings → Analytics & conversions** and its
  "Google Analytics & tags" section actually works. `tracking_enabled` and
  `ga_measurement_id` map to `atutu.analytics.enabled` /
  `atutu.analytics.google_analytics_id` (env fallbacks
  `ATUTU_ANALYTICS_ENABLED`, `ATUTU_GA_MEASUREMENT_ID`), the GA4 ID is
  validated (`G-…`), and `GET /api/auth/config` plus `GET /api/v1/app/config`
  expose an `analytics` block. `public/web/app.js` injects the gtag.js snippet
  on boot only when tracking is enabled and an ID is set; leaving the ID blank
  keeps the tag off. Verified live: saving `G-TEST12345` produced
  `analytics.enabled=true` and a `googletagmanager.com/gtag/js` script tag in
  the rendered web app, then the test values were removed. Tests:
  `AdminSettingsTest` / `ClientConfigTest` → 20 passed / 148 assertions.

- **AI integration — Gemini is the platform default** (2026-11-07): new
  `app/Modules/Integrations/Ai` (`AiClient` contract, `AiManager`,
  `GeminiClient`, `DisabledAiClient`) bound in the container like SMS/push;
  modules call `generate(prompt)`. Config `services.ai.*` (`AI_DRIVER=gemini`,
  `GEMINI_API_KEY`, `GEMINI_MODEL=gemini-3.8-flash`, `GEMINI_BASE_URL`,
  `GEMINI_TIMEOUT`); the key lives in `.env` only. Settings → Integrations
  gained an "AI assistant" section (provider, encrypted key with
  leave-blank-to-keep, model, base URL, timeout) that overrides config when
  saved. **Live caveat:** the Gemini API rejects this server's region
  (`User location is not supported for the API use`); the key/model wiring is
  verified end-to-end but real generations need `GEMINI_BASE_URL` pointed at a
  proxy in a supported region. `gemini-2.5-flash` is retired for new keys —
  Google directs new users to `gemini-3.8-flash`. Tests: `AiIntegrationTest`
  8/24; full suite **1,039 passed / 9,214 assertions** (also documented the
  concurrent-dev `GET /moments/media/{media}` route in `docs/openapi.yaml`
  to keep `ApiDocsTest` green). README and `.env.example` updated.

- **Admin panels for Bills, Weather, Dictionary and Public services** (2026-11-07):
  the five mini-app backends already existed; this adds the missing management
  surfaces. `/admin/bills` (overview stats + chart, provider/product visibility
  toggles, payment ledger with filters and CSV export), `/admin/weather`
  (provider status, city list, alert thresholds) plus a new `weather` settings
  group (`/admin/weather/settings`, label "Weather & alerts") that overrides
  `weather.*` config, `/admin/dictionary` (overview, entry CRUD + featured toggle,
  CSV import with header aliases and a 5,000-row cap, CSV export, favourites
  ranking) and `/admin/public-services` (overview, service CRUD with documents/
  steps/office link, office CRUD, CSV exports; deleting an office unassigns its
  services). Nav entries live under **Commerce** with new inline SVG icons; all
  writes are audit-logged and `dedupe`-throttled. Two import bugs surfaced by the
  new tests were fixed: a missing optional CSV column (`synonyms`/`featured`)
  raised an undefined-key warning, and a clean import flashed an empty error bag.
  Tests: new `AdminEverydayModulesTest` (9 tests / 75 assertions);
  `AdminPanelSmokeTest` 3 / 349; related module suites (Bills, Dictionary,
  PublicServices, Weather, AdminSettings) green. The previously flagged
  `ApiDocsTest` gap for `moments/new-count`, `moments/friends`, `moments/seen`,
  `moments/{moment}/edit` and `moments/{moment}/media/{media}` is now **closed**
  (2026-11-07): those five routes are documented in `docs/openapi.yaml`, plus the
  `PATCH /moments/{moment}` operation, sharing a new `MomentUpdate` request-body
  component. `ApiDocsTest` 4 / 19 green; `--filter=Moment` 26 / 339 green.
- **Wallet Mini App production enhancement** (2026-11-06): the existing wallet
  was extended rather than rebuilt. Migration
  `2026_12_08_000001_enhance_wallet_mini_app` (**Ran** on local MariaDB) adds
  `wallets.status/restricted_at/restriction_reason`, `users.wallet_pin_hash`
  (bcrypt only) + `wallet_pin_set_at`, `wallet_withdrawals.fee/net_amount/
  cancelled_at`, `wallet_transfers.fee`, and `payments.reference/cancelled_at`
  with a backfill of `DEP-YYMMDD-NNNNNN` numbers. New/extended APIs: dashboard
  overview (`available`, `reserved`, pending totals, 6-month statistics,
  account number, `pin_set`), transaction filters/search/detail/receipt,
  manual deposit options + receipt upload + history + cancel + admin approval,
  withdrawal quote/fee/net + cancel refund, instant transfers with fee,
  recipient resolution, signed QR pay codes with `is_self`, transaction PIN
  lifecycle, `GET /wallet/pending`, and transfer/withdrawal lists. A frozen
  wallet rejects every debit while credits still land. Admin console gains
  wallet controls (freeze/unfreeze, reason), account filters, deposit review
  with receipt, withdrawal approve/reject, ledger adjustments with reason,
  transfers/red packets/system accounts/reports pages. The `public/web` wallet
  mini-app was rebuilt into Deposit/Withdraw/Transfer/Receive/Scan/History/
  Security screens with QR SVG, receipt viewer, filters and paging (assets
  `20261106-walletpro2`, shell cache `atutu-shell-v27`). Integration status is
  verified and documented honestly: only the **mock card gateway** and
  **manual KBZPay / KBZ Bank receipt review** are operational; Wave Money, AYA,
  CB and UAB are not integrated and are rejected as unconfigured providers.
  Tests: `WalletLogicTest` + `WalletMiniAppTest` (11 new tests) plus the
  payment/red-packet suites; full suite **868 tests / 8,042 assertions, OK**.
- **WavePay hosted checkout (real provider adapter)** (2026-11-06): the first
  real payment provider integration. `app/Modules/Payments` gained a
  `HostedPaymentGateway` contract plus `WavePaymentGateway` (HMAC-SHA256 request
  hash, redirect to `/authenticate?transaction_id=…`, callback hash verified with
  `hash_equals`, `PAYMENT_CONFIRMED`-only success), `HostedPaymentGatewayManager`
  and `HostedPaymentService`. New public endpoint `POST /api/payments/wave/callback`
  and authenticated `POST /api/wallet/topups/wave`; `POST /api/orders/{order}/pay`
  accepts `provider=wave` and returns `202` with `redirect_url` (mutually exclusive
  with `use_wallet` / `payment_method_id`). Settlement is callback-driven only:
  wallet top-ups credit the wallet inside one row-locked transaction (replays are
  no-ops) and order payments call `CheckoutService::markPaidFromGateway()` (also
  now used by saved-method checkouts). A failed settlement after a verified
  payment keeps the payment `succeeded` and records `metadata.settlement_error`
  rather than losing money. Config lives under `atutu.payments.hosted.wave`
  (`ATUTU_WAVE_*`); the gateway refuses to run unless enabled and fully
  configured, and never fabricates success. **Live staging is not verified yet** —
  it needs the staging URL plus sandbox credentials in the staging `.env` (not the
  repo), and Wave requires a public HTTPS port-443 callback with a CA-issued
  certificate. Tests: `WavePaymentTest` 5 passed / 38 assertions with `Http::fake`
  (no live Wave call). KBZPay direct, CB Pay, AYA Pay and UAB Pay remain
  unimplemented: they need their merchant API specs/onboarding (or an aggregator
  such as 2C2P) before an adapter can be written. Docs: `README.md`,
  `.env.example`, `docs/openapi.yaml`, `docs/shop/SHOP_INTEGRATIONS`,
  `SHOP_SECURITY`, `SHOP_API`, `SHOP_DEPLOYMENT`, `SHOP_TESTING`,
  `SHOP_IMPLEMENTATION`. (Supersedes the "Wave Money … not integrated" line in
  the wallet entry below.)

- **Shop Phase 0 + 3 enhancement** (2026-11-06): the Shop mini-app is now a
  production-shaped marketplace experience without changing existing routes,
  envelopes or Flutter contracts. Backend: variant-aware cart identity
  (`cart_items.variant_key`), server-side effective/sale price and "from" price
  in `ProductResource`, gallery (`product_images`), wishlist
  (`wishlist_items`), recently viewed (`product_views` upsert), featured flag,
  filters (`price_min/max`, `brand`, `rating_min`, `condition`, `featured`,
  `on_sale`), `shop/home`, `shop/products/suggestions`, `shop/brands`,
  `shop/recently-viewed`, verified-buyer reviews with moderation, helpful votes
  and abuse reports, and idempotent `POST orders` / `POST orders/{order}/pay`.
  Unpaid orders now reserve stock for `ATUTU_SHOP_PAYMENT_WINDOW_MINUTES`
  (default 60) and `shop:release-abandoned-orders` releases it every five
  minutes; paying an expired order is refused. `NotificationTarget` now deep-links
  `return.*` / `shop.return.*` to the order screen. Client: `public/web` gained
  shop home, wishlist, search history + suggestions, advanced filters,
  gallery/variant product page, review UI and a pay-now button; assets bumped to
  `20261106-shopcomplete1`, shell cache `atutu-shell-v25`. Migration
  `2026_12_08_000001_enhance_shop_experience` is **Ran** on local MariaDB
  (backup `storage/backups/atutu-before-shop-phase0-20261106.sql`; seven pending
  migrations applied, including `2026_11_21_000001_create_trade_v2_tables`).
  Local data has no variant products, so variant UI is covered by tests, not a
  live click-through. Verified live: shop home sections, 14-card catalog,
  price_min filter (9 items), "Lamp" suggestion + result, product detail with
  reviews and stock, wishlist save/list, add-to-cart/remove; test wishlist row
  and cart line cleaned up. Tests: `--filter=Shop` 55/639,
  `ShopExperienceTest` 6/61, `NotificationTest` 6/61, `ApiDocsTest` 4/19 (after
  documenting the vendor variant/gallery and trade-v2 runtime routes); clean
  full suite 866 passed / 8,034 assertions with one unrelated long-run flake
  (`AvatarPrivacyTest` private-disk assertion, 6/6 alone; earlier runs also
  showed `AdminMingalarparPanelTest` and, when files were edited mid-run, stale
  `BusRoutesTest` classes — all pass in isolation). Docs: `docs/shop/SHOP_ARCHITECTURE`,
  `SHOP_DATABASE`, `SHOP_API`, `SHOP_INTEGRATIONS`, `SHOP_SECURITY`,
  `SHOP_TESTING`, `SHOP_DEPLOYMENT`, `SHOP_IMPLEMENTATION`; `openapi.yaml`,
  `README.md`, `.env.example` updated.

- **YBS stop details** (2026-11-06): `bus_routes` gains a nullable `stop_details` JSON column (migration `2026_12_09_000001_add_stop_details_to_bus_routes`, **not yet run on local MariaDB**). A 333 KB snapshot at `database/data/ybs/route-stops.json` holds 116 matched route directions (6,596 stop entries, 1,396 unique stops, 711 with coordinates) built from current yangonbusroute.com sequences joined to `thantthet/YBS-Data` coordinates/English names (CC BY-SA 4.0); `database/data/ybs/SOURCE.md` documents the attribution, matching rules and the 25 unmatched catalogue rows. `php artisan ybs:import-stops` (registered through `bootstrap/app.php`) fills `stops` + `stop_details` by `line_number + origin + destination`, skips rows that already have details unless `--force`, and supports `--dry-run`/`--path`. API detail now returns `stop_details` (normalised, optional keys omitted) and search also matches roads/townships/English names; `has_details`/`stop_count` use the detail fallback. Admin edits that change the stop list clear stale details; the "With details" stat counts them. Member web renders English name, road · township and an "Open in Maps" link per stop; assets `20261106-ybsstops1`, shell cache `atutu-shell-v26`. OpenAPI and README updated. Tests: `BusStopImportTest` plus the existing bus suites.

- **Shop post-purchase, returns, seller inventory and analytics API** (2026-11-06): the Shop backend now covers the full order lifecycle beyond checkout. Buyers get `GET /orders/{order}/tracking` (order events + real `vendor_shipments` only — no fabricated tracking, return eligibility and window), line-item returns split per vendor (`POST /orders/{order}/returns`, `GET /shop/returns*`), vendor follow/unfollow (`shop/following`), review helpful votes/abuse reports/my-reviews, `shop/brands`, standalone `shop/recently-viewed` and wishlist move-to-cart. Vendors get RMA handling (`vendor/returns*` approve/reject/ship-receive), an inventory ledger (`vendor/products/{product}/inventory`, `vendor/inventory`) written on checkout reservation, cancel/expiry release, return restock and manual adjustment, plus `vendor/analytics`. Admins get marketplace-wide return review and refund (`admin/shop/returns*`); refunds use the original payment channel (wallet credit or `PaymentService::refund`), never exceed the server-computed `meta.payable` share, restock physical items and reverse vendor/platform earnings. Two guarded migrations were added (`2026_12_08_000004_enhance_product_reviews`, `2026_12_08_000005_create_shop_return_items`). Tests: `ShopPostPurchaseTest` 6/96 plus the existing Shop suite (`php artisan test --filter='Shop'` → 55 passed / 639 assertions). Docs: `docs/shop/SHOP_API.md`, `docs/shop/SHOP_IMPLEMENTATION_PLAN.md` §13, `docs/openapi.yaml`.

- **Courier partners are real businesses** (2026-11-06): Atutu Delivery no longer ships static Express couriers. `courier_partners` rows point at a user and their Shop `Vendor` (unique per user), carry brand colour plus base/per-kg/per-km rates, and `deliveries.courier_partner_id` snapshots the chosen partner. The existing `2026_12_07_000001_create_courier_partners` migration is **Ran** and its local MariaDB schema matches. Applying requires an **active** business profile (`Vendor::STATUS_ACTIVE`); pending/rejected partners can resubmit, active partners can edit rates, suspended partners need support. New member endpoints: `GET/POST/PATCH /api/delivery/courier-partner`; `meta` now reports `courier_partner.{eligible,has_profile,status}` and only lists partners whose vendor is active. Quotes/bookings take `courier_partner_id` and recompute fees from the partner's rates (static `config/delivery.php` courier list removed in favour of `courier_defaults`). Admin review lives at `/admin/delivery/courier-partners` plus `GET /api/admin/delivery/couriers`, `GET .../export` and `POST .../{partner}/review` (approve, reject with note, suspend, reactivate; audit + `courier.partner_*` notifications; approvals refuse inactive vendors). Member web adds the partner console (`delivery-partner`) and swaps the booking/compare selects to partner ids; assets bumped to `20261106-courierpartners1`, shell cache `atutu-shell-v22`. `DeliverySeeder` now creates active vendors/partners for the demo users (Aung Express, Golden Duck Couriers) and back-fills demo deliveries. Verified live via the in-app browser: delivery home lists the two partners, booking quotes Aung Express 4,300 ATT and compares both, the partner console shows active status/rates and saves a tagline edit. Tests: `DeliveryTest` 8, `CourierPartnerTest` 10/55, `AdminPanelSmokeTest` 3/344 (new page + export), `ApiDocsTest` 4; full suite **805 passed / 7,498 assertions**. OpenAPI, README, `.env.example` and admin nav updated.

- **Four new mini-apps + Taxi restructure** (2026-11-06): Weather & Alerts, Delivery & Logistics, Myanmar Dictionary and Public Services are registered in `MiniAppsSeeder` and live in `public/web/` with Mingalarpar-style screens. Backend: `GET /api/weather` with a labelled sample fallback; `delivery` bookings, quote, cancel and public tracking (`deliveries`, `delivery_events`, `courier_partners`); `dictionary` search in both languages, favourites and quiz (`dictionary_entries`, `dictionary_favorites`, `DictionarySeeder` 120 entries); `public-services` directory, offices and per-service documents/steps (`public_services`, `public_service_offices`, `PublicServicesSeeder`). The pending `2026_12_07_000001_create_courier_partners` migration is now **Ran** on local MariaDB after the Delivery screen surfaced the missing table live. The Taxi mini-app was split into `taxi` (Mingalarpar-style home with active ride, activity bar, fixed routes and recent rides), `taxi-book` (the previous form), `taxi-saved`, `taxi-routes` and `taxi-fares`, reusing `/taxi/meta`, `/taxi/stats`, `/taxi/routes`, `/taxi/rides` and `/taxi/saved-places` with no new endpoints. `docs/openapi.yaml` now documents all new endpoints plus the previously missing `admin/taxi/*` routes, so `ApiDocsTest` is green in the full suite (794 passed / 7,433 assertions; one unrelated `PrivacyTest` avatar-storage assertion flaked in the long run and passed on re-run). Assets bumped to `20261106-miniapps1`, shell cache `atutu-shell-v20`. Live verification in the in-app browser: the four tiles render, weather/cities, delivery home + booking form, dictionary search/detail/quiz and public-service detail all work; Taxi home, saved places add/remove, fixed routes empty state, fare guide (5 ride types), history empty state and a live quote (Bike 13,250 ATT for 19.5 km) all render; console clean apart from the known Reverb WebSocket failure. README documents the new modules and Taxi screens.

- **Grab-style taxi map, road route and live tracking** (2026-11-07): new `TaxiRouteService` fetches road geometry from a configurable OSRM-compatible router (cached 24 h, thinned to `ATUTU_TAXI_ROUTING_MAX_POINTS`) while distance/time always come from `TaxiPricingService`, so the drawn line agrees with the quote; `GET /taxi/route` accepts pickup/dropoff plus up to `ATUTU_TAXI_MAX_STOPS` intermediate stops, documents itself in OpenAPI and falls back to a smoothed line when the router is unreachable. `/taxi/meta` now exposes a top-level `map` block (tiles, defaults, landmarks). Rider web: the booking map draws the real route with a distance/ETA chip, quick picks fill pickup then dropoff, and fares auto-quote about 450 ms after both points settle; the ride screen keeps a persistent Leaflet map (blue planned route, green tracked path, rotated driver marker, dashed driver→pickup line, ETA/remaining/meter/progress chips) polling every 5 s without rebuilding; the taxi home shows nearby drivers (`/taxi/nearby`, 10 km, 20 s) with a "Where are you going?" overlay and locate button. Admin `/admin/taxi/live` gained a Leaflet map of driver and ride pins. Assets `20261107-taxi-live-map`, shell cache `atutu-shell-v37`; `.env.example` documents the routing vars. Tests: `TaxiMapTest` 8/35, `TaxiTest` + `TaxiAdminPagesTest` 17/214, `ApiDocsTest` 5/20. Live-verified through the API and in-app browser: OSRM 15.9 km / 40 min Shwedagon→Airport (446 points), auto bike quote 11,000 ATT, home map "3 taxis nearby", and ride-map chips/lines/marker with 5 s polling across assigned → in-progress → completed. The in-app browser viewport is 0×0, so Leaflet geometry could not be visually sized.

- **Bus Guide reads live fare/hours data** (2026-11-06 19:25): the guide's hardcoded 300/600 A, 5:00–21:00 and "fares apply from September 2026" figures are gone. `public/web/app.js` now aggregates `/bus-routes` (200/page, up to 2,000 lines) into a fare range, the widest service window and a detailed-line count for the guide stats and copy; the routes list footer and line-detail hero use the same helpers, and any missing fare or hours reads "Ask the conductor" (the hero collapses to one line instead of repeating it). Verified live in the in-app browser with the current data (Ask conductor / Varies / 0 detailed) and with fares temporarily set on two lines (300 A – 600 A, 05:00 – 21:00, 2 detailed), then reverted; console clean apart from the known Reverb WebSocket failure. README updated.

- **Bus Guide completed end to end** (2026-11-06): bus routes gained real detail data and a full client. Migration `2026_12_04_000001_add_details_to_bus_routes` is **Ran** on local MariaDB (adds `fare`, `service_start`, `service_end`, `stops` JSON, `notes`, `position`, `is_active`; applied with `php artisan migrate --path=...` because an unrelated pending migration could not run at the time — `migrate:status` is now clean). API: `GET /api/v1/bus-routes` supports multi-term `q` (line number, termini, stops, notes; wildcards escaped portably with `escape '!'` so SQLite and MariaDB agree), relevance ordering (exact/prefix line number first), `page`/`limit` (1–200) and returns `{data, meta:{total,page,limit,returned,has_more}}`; `GET /api/v1/bus-routes/{route}` returns full detail plus active same-line `variants` and 404s for hidden routes. Admin console `/admin/miniapps/bus-routes` adds fare/hours/stops/notes fields, filters (search, state, sort), stats including "With details", CSV export and an all-or-nothing CSV import (5,000-row cap, header aliases, per-row errors, upsert, audit). Member web UI renders lazily-loaded route detail (fares/hours/stops/notes are never fabricated when absent), sibling variant switching, favourites, saved filter and recent searches persisted in `localStorage` (`atutu.bus.*.v1`); assets bumped to `20261106-bus-guide2`, shell cache `atutu-shell-v16`. OpenAPI documents both endpoints and the summary/detail/variant/list-meta schemas; README has a Bus Guide section. Tests: `BusRoutesTest` 12/82, `BusRoutesAdminTest` 8/57; full suite 765 passed / 7,314 assertions with the single pre-existing `ApiDocsTest` gap (35 undocumented non-Bus routes: weather, public-services, delivery, dictionary, admin/taxi). Local data: 141 active routes, none with fare/stops yet (seed caveat documented in README).

- **Mobile & Bills mini app** (2026-11-06): new `app/Modules/Bills` module. Migration `2026_12_05_000001_create_bills_tables` creates `bill_providers`, `bill_products`, `bill_accounts` and `bill_payments`; `BillProvidersSeeder` seeds 11 providers (MPT/ATOM/Ooredoo/Mytel mobile with top-ups and data packages, MPT Fibre/5BB/Global Net internet, YESC/MESC electricity, YCDC/MCDC water) and `MiniAppsSeeder` registers the `bills` tile. Provider catalog, quote and pay endpoints live under `POST /api/bills/{quotes,payments}` plus accounts CRUD and history; mobile numbers normalise to `+959…`, utility totals are always re-looked up server-side through the deterministic `MockBillerGateway` (`ATUTU_BILLER_DRIVER=mock`), and `WalletService` gained the `bill_clearing` system account plus `bill_payment` ledger reason. Payments save the account, debit the wallet in the same DB transaction and send a `bill.paid` notification (`bills` deep link). The `public/web` mini app adds a category/provider browser, saved accounts, data packages, mobile top-up/data tabs, utility bill preview and pay flow, receipts and paged history (`.bill-*` CSS, assets bumped to `20261106-bills`, shell cache `atutu-shell-v17`). OpenAPI now documents `/bills*` and the `bill.paid` integration event; README documents the module. `BillsTest` 11 tests / 105 assertions, OK.

- **Mingalarpar demo merchant login** (2026-11-06): the seeded demo merchants were owned by a phone-only user, so nobody could sign in at `/merchant/login` ("These credentials do not match a Mingalarpar merchant account."). `MingalarparMarketSeeder` now gives that local demo owner an email (`market.merchant@mingalarpar.test`) and password when missing, leaving existing credentials untouched on re-runs. Applied to the local MariaDB; verified live via curl (login 302 → dashboard 200 showing Golden Duck Bistro, create/edit offer pages 200, logout 302 → login) and `MerchantPortalTest` + both offer portal suites (26 tests / 105 assertions) still green.

- **Membership purchase lock** (2026-11-06): a member now holds one active subscription per plan. `MembershipService::subscribe()` closes lapsed active rows before the check, locks the current subscription row, and rejects re-buying the same plan while its paid period is still running — any billing cycle, canceled included — with a message naming the end date. Once `ends_at` passes (grace window included) the plan can be bought again as monthly or yearly; the lapsed row is marked expired (or cancelled on overlap) and only the new row stays active. `public/web/app.js` disables both cycle buttons while the plan is active and shows `Active until <date>` on the other cycle. README and OpenAPI updated. `MembershipV2Test` 14 tests / 103 assertions, OK.

- **Partner console in the web app** (2026-11-06): partner-linked business users can now run member-card redemptions from `public/web/`. The sidebar gains `#partner-entry` (storefront icon, amber `.partner-entry-icon` gradient), shown only when `/me` returns the new self-only `is_mingalarpar_partner` flag (`UserResource` computes it with `MingalarparService::partnerForUser()?->isUsable()`, so regular members never trigger a 403 `/mingalarpar/partner` probe) and hidden again in `clearSession()`. The `partner` mini-app stage shows the business, today's visits/discount/savings against daily and monthly limits, terms and recent redemptions; `partner-redeem` pastes a member QR, calls `POST /mingalarpar/partner/quote` to show member, tier, bill, discount, final amount and any ineligibility warning, then confirms through `POST /mingalarpar/partner/redeem`; `partner-redemptions` lists recent visits with an inline void form posting `/mingalarpar/partner/redemptions/{id}/void`. CSS adds `.partner-*` rules. Verified live in the in-app browser as a QA partner account: entry hidden for non-partners, quote priced a Platinum 15% discount on 50,000 as 7,500 off / 42,500 final, redemption and void both succeeded, console clean; QA redemptions, notifications, temp vendor/pivot and tokens were removed. `docs/openapi.yaml` now documents `POST /membership/auto-renew` and the self-only `is_mingalarpar_partner` user field, and `VendorShopTest`'s platform-fee case posts the full required shop settings payload. Full suite 733 tests / 6,938 assertions, OK.

- **Sponsored card in the web sidebar** (2026-11-06 08:10): the member web app now advertises above Mini Apps. `public/web/index.html` adds `#sidebar-ad` between the chat search box and the *Mini apps* entry; `public/web/app.js` caches it, calls `loadSidebarAd()` from `enterApp()`, serves via the existing `GET /api/ads/serve?slot=mini_apps` (impression counted) and renders a compact `Sponsored` card with image/headline/tagline that posts `POST /ads/{id}/click` before opening `link_url`. When no campaign is deliverable (null serve or error) it renders an *Advertise — Put your business here* house card (dashed border) that opens the Advertise mini-app via `miniGo()`. CSS (`.sidebar-ad*`) reuses the theme variables so light/dark both work; asset query strings bumped to `20261106-sidebar-ad` and the service worker shell cache to `atutu-shell-v10`. Verified live in the in-app browser: fallback card renders above Mini apps and opens the Advertise flow, and with the demo user temporarily located in Yangon the live `local brand` campaign renders as a sponsored card (white card in dark mode was only a frozen transition in the hidden test viewport); temp location reverted.

- **Coupon bill proof + admin approval** (2026-11-06): completing a market coupon with a bill amount now needs a receipt photo and an admin decision before savings are credited. Migration `2026_12_01_000001_add_bill_proof_to_mingalarpar_market_redemptions` is **Ran** on local MariaDB (`bill_proof_path`, `bill_submitted_at`, `bill_reviewed_at`, `bill_reviewed_by` FK, `bill_review_note`). New `MarketRedemption::STATUS_PENDING` (counted toward per-member/per-offer limits, excluded from savings); `MarketBillProofStorage` stores/uploads on the configured market disk in `mingalarpar/bills/{merchant_id}/{redemption_id}` and serves signed temporary URLs. `MarketRedemptionService::complete()` (merchant) now validates that a proof exists (422 `bill_proof` otherwise), moves the coupon to `pending`, records `bill_submitted`, audits and notifies the member; it no longer credits savings or bumps `redemption_count`. `approveBill()` completes the redemption, credits `MarketSavings` + a transaction, increments the offer count, notifies `coupon_used`; `rejectBill()` clears the bill figures, returns the coupon to `active` (or `expired` if it lapsed) and notifies `bill_rejected`. `void()` also accepts pending redemptions. Merchant API `POST /mingalarpar/merchant/redemptions/{reference}/complete` is now multipart with a required `bill_proof` (JPG/PNG/WebP, 5 MB) and returns `savings` + `pending_savings`; admin API gains `POST /mingalarpar/admin/market/redemptions/{id}/bill/{approve,reject}` and the admin console redemption page a "Bill proof" panel with the image, review metadata and Approve/Reject forms (web routes `admin.mingalarpar.redemptions.bill.approve|reject`). Wallet exposes a Pending tab (`counts.pending`) in the API and `public/web/app.js`; admin and merchant lists show amber pending badges plus a "Bill review" stat. OpenAPI and README updated. Tests: `MingalarparMarketTest` 20/204, `AdminMingalarparPanelTest` 16/136; full suite 721 tests / 6,790 assertions, OK.

- **Mingalarpar usage caps scoped per card** (2026-11-06): `MingalarparService::evaluate()` now counts the partner daily, partner monthly and tier monthly allowances against `card_id` instead of `user_id`, so a member's other cards are no longer blocked by a redemption made with a different (including cancelled) card; the reason texts read "This card has already been used at this partner today." and "This card has reached the monthly limit at this partner." `overview()` keeps member-wide savings/visit stats but reports the primary card's monthly usage in `benefit` and `usage`. Partner and tier limits treat `null` and `0` as unlimited via `positiveLimit()`, fixing the `0 >= 0` trap that blocked every member when an admin saved a zero cap. `upsertPartner()` is now partial-safe: omitted columns keep their values and defaults apply only on create, so changing one limit can no longer reactivate a suspended partner or wipe overrides. OpenAPI descriptions updated. Tests cover per-card daily/partner-monthly/tier-monthly tracking, zero-means-unlimited, void releasing a partner-monthly slot, primary-card overview usage and partial upsert; `MingalarparTest` 20/174, `--filter Mingalarpar` 56/514, full suite 721 tests / 6,790 assertions, OK.

- **Many-to-many shops ↔ businesses** (2026-11-06): a shop can now be linked to several businesses and a business can host several shops. Migration `2026_11_30_000003_create_business_vendor_table` is **Ran** on local MariaDB (backup `storage/backups/atutu-before-business-vendor-pivot-20261106.sql`): it creates the `business_vendor` pivot (`business_id`, `vendor_id`, unique pair, cascade deletes), backfills from `vendors.business_id` and drops that column/FK (SQLite keeps the legacy column because its FK cannot be detached; the pivot is authoritative). `Business::vendors()` and `Vendor::businesses()` are `BelongsToMany` ordered by id; `withActiveShop()` matches any active shop. Admin vendor page has a "Linked businesses" panel with per-business Unlink actions and a live business search picker; the vendor list shows a Businesses column and the "Any business link" filter; `linkBusiness` validates active businesses and uses `syncWithoutDetaching`, `unlinkBusiness` takes the business route param, and the CSV export emits `Business IDs`. Vendor filters and Mingalarpar partner lookup now use the pivot (`whereHas`/`whereDoesntHave`, all linked business ids). `BusinessResource` keeps `has_shop`/`shops_count`/`vendor` (representative) plus `vendors`; `VendorResource` adds `businesses` next to the primary `business`. `BusinessVendorLinkTest` 15 tests / 98 assertions; full suite 722 tests / 6,799 assertions, OK.

- **Marketplace member experience in the web app** (2026-11-06): the Mingalarpar mini-app now ships the full member marketplace on top of the existing API. New vanilla-JS views in `public/web/app.js` (`mp-discover`, `mp-offers`, `mp-offer`, `mp-wallet`, `mp-coupon`, `mp-favorites`, `mp-savings`, `mp-merchant`) cover discovery with category chips, debounced search, sort and paging; offer detail with server eligibility, favourite toggle and one-tap redeem; QR coupon display with copy, wallet tabs (active/used/expired/cancelled) and cancellation; savings charts (6-month bars, per-category, recent) and merchant profiles. Entry points live on the Mingalarpar hero ("Discover deals") and the shortcut grid; CSS extends `styles.css` (`.mp-coupon*`, `.mp-actions`, `.mp-wallet-tabs`, `.mp-bars`). Backend additions this pass: `mingalarpar_market_offer_views` migration + `MarketOfferView` model, `MarketMemberService::recordView/recentlyViewed/wallet()` and extended `savings()` (monthly/category/recent), `GET /api/mingalarpar/market/{wallet,recently-viewed}`, home personalisation (`popular_categories`, `recommended_offers`, `recently_viewed_offers`). OpenAPI, README and `docs/implementation/progress.md` updated. Verified live in the browser as `+959100000002` (Su Su): discover → offer → redeem (coupon `MP-…`, QR) → wallet → coupon → cancel → savings → favourites → merchant; console clean. Tests: `MingalarparMarketTest` 18/160; full suite 701 tests / 6,506 assertions, OK.
- **Web app admin navigation** (2026-11-05 23:45): staff accounts now reach the admin console from the member web app. `public/web/index.html` gained a sidebar entry `#admin-entry` (shield icon, `.admin-entry` gradient in `styles.css`) and a *Staff tools* section `#staff-section` with `#admin-console-link`; `app.js` adds `ADMIN_URL` (`${BASE_PATH}/admin`), caches the three nodes, toggles them from `renderSelf()` via `setAdminToolsVisible(!!state.me.is_admin)` (hidden again in `clearSession()`), and navigates to the console on click. Verified live in the in-app browser: non-admin session (Su Su) shows both hidden, seeded admin (`+959900000001`, OTP fixed code) shows the entry at `display:flex` with `href /Atutu/public/admin`, and clicking it lands on the admin login (console keeps its own session auth). QA token revoked; README admin-panel section notes the entry.
- **Merchant offer edit UI** (2026-11-06): `/merchant/offers/{offer}/edit` (GET) and `PUT /merchant/offers/{offer}` let a merchant revise an offer. `MerchantOfferController` gained `edit` (loads ownership via `offerFor`, current cover preview through `MarketOfferImageStorage::url`) and `update` (same validation as create, ownership guard, `updateOffer` with location sync; replacing the cover stores the new file and deletes the previous one; live offers flipped to `pending` by the service get a "back in review" flash). The create/edit forms now share `merchant/offers/partials/form.blade.php` (parameterized by `$offer`, `$action`, `$formMethod`, `$submitLabel`, `$coverPreviewUrl`) so both keep the cover upload, schedule, branch selection and per-field errors. Dashboard offer rows gain an "Edit" link except archived offers; edit page shows status and review note. Verified live via curl (edit 200 with existing values, multipart PUT with `_method=PUT` updated title/discount/locations and stored+previewed a new cover; temp fixture and image removed) and `MerchantOfferEditPortalTest` (7 tests / 32 assertions) plus `MerchantOfferPortalTest` (11 tests / 39 assertions); full suite 700 tests / 6490 assertions, OK.
- **Merchant offer create UI** (2026-11-06): `/merchant/offers/create` lets an approved merchant draft market offers from the web portal. New `MerchantOfferController` with `create` (categories, locations, tiers), `store` (server-side validation mirroring the API: discount type/value, percent cap 100, end-after-start, location ownership via `MarketMerchantService::createOffer`) and `submit` (`merchant/offers/{offer}/submit` → `submitOffer`, ownership enforced). Routes `merchant.offers.create|store|submit`; the dashboard offers panel gained a "New offer" button and a "Submit for review" action on drafts, and the sidebar a "New offer" link. The cover is a real file upload (`cover_image`, JPG/PNG/WebP max 5 MB) stored through `MarketOfferImageStorage` on the configured disk and serialized as a signed URL by `MarketOfferResource`/catalog search; `cover_url` holds the stored path (legacy http(s) values pass through). Form uses `admin.css` `.form-grid`/`.field`/`.check-grid`, shows per-field errors and keeps old input. Verified live via curl (form 200, real PNG uploaded through the form, signed cover URL served 200, draft created and shown on dashboard, submit → pending; temp fixture removed) and `MerchantOfferPortalTest` (11 tests / 39 assertions); full suite 700 tests / 6490 assertions, OK.
- **Mingalarpar merchant web portal** (2026-11-06 00:20): session-auth portal at `/merchant` separate from the admin panel. `MerchantAuthController` (`/merchant/login`, logout) authenticates any user who owns a market merchant or is active staff (`MarketMerchantService::merchantFor()`), throttled by the new `merchant-login` limiter; `EnsureUserIsMingalarparMerchant` middleware (alias `merchant`) guards the dashboard, redirects guests to `merchant.login`, logs out banned users, and 403s non-merchants. `MerchantDashboardController` reuses `MarketMerchantService` (`stats`, `offers`, `redemptions`, `locations`) and renders `merchant/dashboard.blade.php` (status banner, 5 stat cards, 30-day redemptions chart, top offers, profile/locations, offers and recent redemptions) using the shared `admin.css` design language. Guest redirect in `bootstrap/app.php` now routes `merchant/*` to `merchant.login`. Verified live via curl (login 200, POST login 302 → dashboard 200 with seeded data, temp fixture removed) and `MerchantPortalTest` (8 tests / 34 assertions); full suite 671 tests / 6308 assertions, OK.

- **Mingalarpar admin console completed** (2026-11-06): `/admin/mingalarpar` now has Categories (create/edit/delete with parent, ordering, visibility, featured), merchant detail (`merchants/{id}` with branches, offers, redemptions and approve/reject/suspend/reactivate), offer detail (`offers/{id}` with terms, media, approve/reject/suspend and feature toggle), redemption detail (`redemptions/{id}` with coupon and event timeline) and CSV export. List rows link to detail pages; the tab bar counts pending merchants/offers. Mutations reuse `MarketAdminService` (audit log + notifications) behind the admin middleware. `AdminMingalarparPanelTest` 11 tests / 83 assertions; `AdminPanelSmokeTest` + `ApiDocsTest` 7 tests / 308 assertions; Blade cache compiles.

- **Mingalarpar marketplace backend** (2026-11-05): additive market layer on top of the legacy Mingalarpar card programme. Migration `2026_11_29_000001_create_mingalarpar_market_tables` is **Ran** on local MariaDB (14 `mingalarpar_market_*` tables: categories, merchants, merchant users, locations, hours, offers, offer locations, offer media, coupons, redemptions, redemption events, favorites, savings, savings transactions); `MingalarparMarketSeeder` ran on MariaDB (9 categories, 3 demo merchants, 3 locations, 3 published offers under `APP_ENV=local`). Public catalog (`/api/mingalarpar/market/{home,categories,offers,merchants,search}`), member flow (eligibility, redeem with `lockForUpdate` + unique coupon code/48-char token hash, redemptions, cancel, favorites, savings), merchant portal (profile, locations, offers + submit, validate/complete/void, stats) and admin API (`/api/mingalarpar/admin/market/*`) are live; admin actions are audit-logged and send `mingalarpar.*` notifications. Rate limiters `mingalarpar-redeem` (10/min) and `mingalarpar-validate` (60/min); `mingalarpar:market:maintain` scheduled every minute publishes/expires offers and expires overdue coupons. OpenAPI, README and `.env.example` updated. Tests: `MingalarparMarketTest` 15 tests / 114 assertions; `--filter Mingalarpar` 28 tests / 228 assertions; full suite 663 tests / 6274 assertions, OK.
- **Mingalarpar admin console** (2026-11-05 23:40): new `/admin/mingalarpar` console in the Commerce sidebar group (`AdminMingalarparController`, 5 routes `admin.mingalarpar.index|cards|merchants|offers|redemptions`) with tabs Overview (member/card/merchant/offer/redemption stats, savings-per-day chart, top merchants, recent redemptions, cards and pending merchants), Member cards, Merchants, Offers and Redemptions — each with search, status/category/sort filters, date filters and pagination. Added `MingalarparCard::STATUSES`; market migration `2026_11_29_000001_create_mingalarpar_market_tables` is now **Ran** on local MariaDB. Verified live (all 5 pages 200, sidebar active state) and via `AdminMingalarparPanelTest` (3 tests) + `AdminPanelSmokeTest`; `--filter Mingalarpar` → 31 tests, 246 assertions, OK.
- **Moments admin console tabbed** (2026-11-05 22:31): `/admin/moments` now mirrors the Taxi console — shared tab bar (`admin/moments/partials/tabs.blade.php`) with Overview, Posts, Comments, Reactions, Media, Audience, Reports and Settings plus live counts on Posts/Reports. `index` is now the overview (stats, posts-per-day chart, top authors, recent posts, open moment reports); the previous filterable list moved to `posts`. New `AdminMomentController` actions (`posts`, `comments`, `reactions`, `media`, `audience`, `reports`, `settings`) and routes `admin.moments.posts|comments|reactions|media|audience|reports|settings`; moment detail routes are now `whereNumber`-constrained. The detail page carries the tab bar. Verified live in the browser (all 7 tabs return 200 with correct active state) and via `AdminPanelSmokeTest` / `AdminModulesTest`; full suite 645 tests, 6132 assertions, OK.
- **Devices admin console tabbed** (2026-11-05 22:08): `/admin/devices` now mirrors the Taxi console — shared tab bar (`admin/devices/partials/tabs.blade.php`) with Overview, Installs, Claimed, Active 24h, Anonymous, Uninstalled, Events and a Locations cross-link, plus shared stats partial. Added overview page (new-install chart, latest installs, top app versions, top events), device directory (`list.blade.php`), event stream (`events.blade.php`) and per-install detail with event filters. Routes `admin.devices.installs|claimed|anonymous|active|uninstalled|events` were already registered; `AdminDeviceController` gained overview/directory/events actions. Verified via live browser render and `AdminPanelSmokeTest` / `AdminModulesTest` (2 tests, 257 assertions, OK).
- Platform modules, API (`routes/api.php`) and admin panel (`routes/web.php`) are implemented and covered by a large feature-test suite.
- Ads admin flow: `2026_11_13_000001_create_ads_tables.php`, `AdminAdCampaignController`, admin views, and `AdsTest` / `AdminAdsTest` / `AdminPanelSmokeTest` (last touched 2026-11-05 12:32).
- **Ads v2 enhancement landed** (2026-11-05 18:14–18:40): migration `2026_11_23_000001_enhance_ads_module.php` (duration/pause/review columns on `ad_campaigns`, new `ad_daily_metrics` + backfill) is **Ran** on local MariaDB; `AdService` adds pause/resume/approve/reject, per-advertiser open-campaign limits, lifecycle notifications, banned-advertiser delivery exclusion and daily metric writes; `AdCampaignController` adds pause/resume/stats; admin console adds review queue, pause/resume, approve/reject, metric charts and CSV; OpenAPI, README, `.env.example` and notification targets (`ad.*` → screen `ad`) updated. Full suite: 564 tests, 5110 assertions, OK.
- HireMe v2 design package written in `docs/hireme/`:
  - `00-architecture.md`, `01-schema.sql`, `02-api-state-machine.md`, `03-mobile-ux.md`, `README.md`.
- HireMe v2 **phase 1 DB layer landed** (2026-11-05):
  - Migration `database/migrations/2026_11_20_000001_add_hire_me_offers_and_sessions.php`: `hire_offers`, `hire_job_sessions`, `hire_invoice_sessions`; request lock/agreement columns; bid→conversation link; per-session invoices; review/rating fields; payment confirmation timestamps; one-accepted-offer unique index (MariaDB generated column / SQLite partial index); legacy backfills.
  - Models created: `HireOffer`, `HireJobSession`, `HireInvoiceSession`; extended `HireServiceRequest`, `HireInvoice`.
  - `config/atutu.php` → `hire_me` (commission bps, posting fee, offer TTL, limits...).
  - `WalletTransaction` reasons `hire_posting`, `hire_posting_refund` (+ existing hire reasons).
- HireMe v2 **runtime landed** (2026-11-05): `HireOfferService`, `HireSessionService`,
  `HireSettlementService`, `HireReviewService`, `HireStatusService`,
  `HireRequestProjector`; controllers/resources; events; `hire:expire` scheduled
  every minute. API routes cover offers, sessions, per-session invoices with dual
  confirmation, and per-invoice reviews. Migration `2026_11_20_000001` is **Ran** on local MariaDB.
- HireMe **admin dispute API + queue UI** (2026-11-05):
  - `GET /api/v1/admin/hire/disputes`, `POST /api/v1/admin/hire/disputes/{invoice}/resolve`
    (`release|refund|rework`), `POST /api/v1/admin/hire/invoices/{invoice}/void` and
    `POST /api/v1/admin/hire/invoices/{invoice}/settle-offline` — all in `HireAdminController`,
    admin-only, audit-logged, with JSON payloads carrying dispute/resolution metadata.
  - Dispute queue now has inline Release / Refund / Rework actions (`quick-actions` in
    `public/admin.css`).
  - Fixed `HireSettlementService`: settling a disputed invoice now clears the
    `metadata.disputed` flag on its sessions, so the request projector no longer leaves the
    request stuck in `disputed` after release.
  - `phpunit --filter HireMe` → 41 tests, 771 assertions, OK; admin console tests → 8 tests, 107 assertions, OK.
- Legacy HireMe v1 flows still pass: `phpunit --filter "HireMeTest|AdminHireMeTest"` → 10 tests, 176 assertions, OK.
- HireMe **completion auto-invoicing** (2026-11-05 19:00): `HireSessionService::complete()`
  now calls `HireSettlementService::issueForSessions(..., system)` immediately, so a
  completed session goes to `payment_pending` (or `approved` while a milestone is still
  accumulating), the request goes to `awaiting_payment`, and the customer can pay at once.
  The customer Approve step remains as a legacy fallback for uninvoiced rows; rework after
  invoice issuance is replaced by the invoice dispute path. The web client shows
  "Invoice … issued" after completion and the request's next action becomes `pay_invoice`.
  Tests updated (`HireMeOfferFlowTest`, `HireMeV2FlowTest`, `HireMeScheduledJobsTest`);
  full suite: 571 tests, 5205 assertions, OK.
- Live HireMe data settled (2026-11-05 19:06): requests 1–3 (all `work_completed`) were
  invoiced (`HINV-000001-01`…`-03`), paid from the customer wallet and confirmed by the
  professional; all sessions `settled`, requests `completed`/`paid`, commission 10% collected.
- HireMe **earnings + admin API completion** (2026-11-07): new `GET /api/v1/hire/earnings`
  (`HireEarningsService`) returns lifetime/6-month payouts, pending commission, awaiting
  payment/confirmation totals, session counts, blocked status and recent invoices/reviews.
  The remainder of the §4.11 admin JSON surface is live in `HireAdminController`:
  `GET /api/v1/admin/hire/metrics`, `POST /professionals/{profile}/adjust` (wallet
  credit/debit), `PATCH /professionals/{profile}/commission`, `POST /professionals/{profile}/unblock`.
  Admin console profile page now shows wallet balance, commission owed, recent ledger rows
  and a manual adjustment form. Web: new HireMe **Earnings** screen (6-month chart, blocked
  top-up prompt, invoices, reviews), live offer countdown, milestone-billing banner, and the
  dead first-generation HireMe screens (~550 lines) were removed.
  Posting fee rollout: `.env` sets `ATUTU_HIRE_ME_POSTING_FEE=1000` and
  `ATUTU_HIRE_ME_POSTING_REFUND_MINUTES=60` (tests pin both to 0 in `phpunit.xml`).
  `php artisan test --filter=HireMe` → 62 tests, 1104 assertions, OK.
- **Firebase Phone Authentication for OTP** (2026-11-07): the SMS settings group
  (`/admin/settings/sms`) gains a `firebase` driver plus a "Firebase Phone Authentication"
  section (API key, auth domain, project ID, app ID, messaging sender ID) mapped to
  `services.firebase.*`; `.env.example` documents the `FIREBASE_*` defaults. New public
  `GET /api/v1/auth/config` advertises `otp_provider` (`sms`|`firebase`) and the Firebase
  web config pre-login (the authenticated `/app/config` also carries the `auth` block).
  `POST /api/v1/auth/firebase/verify` accepts a Firebase ID token: `FirebaseIdTokenVerifier`
  checks the RS256 signature against Google's securetoken JWKS (cached 6 h, openssl only —
  no new dependency), `aud`/`iss` against the project ID, expiry, `sign_in_provider=phone`
  and the verified `phone_number`, then `OtpService::verifyFirebase()` reuses the normal
  resolve-user/ban/registration gates and `AuthController::issueSession()` issues the same
  Sanctum token + push/install/audit trail as the SMS flow. The web SPA lazy-loads the
  Firebase compat SDK, runs invisible reCAPTCHA + `signInWithPhoneNumber` (E.164 normalization
  with the configured country code) and exchanges the ID token; the SMS/log flow stays the
  fallback whenever Firebase is not configured. OpenAPI documents both new routes.
  Tests: `FirebaseIdTokenVerifierTest` (8) + `FirebaseOtpTest` (11) → 19 tests, 61 assertions, OK;
  full suite **1,096 passed / 9,598 assertions** (2 skipped), OK.
- **Web Firebase auth/configuration-not-found (2026-11-07):** the project had no Authentication
  set up and only an Android app registered, so Identity Toolkit answered
  `CONFIGURATION_NOT_FOUND` for every key (verified against `getProjectConfig`/`recaptchaParams`).
  Fixed: enabled Authentication + Phone provider on `atutu-300cb`, registered the `Atutu` Web app
  (app ID `1:40653514121:web:f367642f1767c04ad76d58`, web API key `AIzaSyCV-…`), and wrote the Web
  `firebaseConfig` to `.env` and the `sms.firebase_*` settings (cache flushed). `getProjectConfig`
  now returns authorized domains `localhost`, `atutu-300cb.firebaseapp.com`, `atutu-300cb.web.app`.
  The web client also maps `auth/configuration-not-found` and `auth/unauthorized-domain` to
  actionable messages, `ClientConfigController` only advertises an app ID matching `1:<number>:web:`,
  and the admin settings help and `.env.example` call out that the Firebase **Web app** config is
  required and that authorized domains accept hostnames, not IPs. `FirebaseOtpTest` 12 tests OK.
  Localhost is the only dev host usable with Firebase; the LAN IP cannot be an authorized domain.
  New projects have a 10 SMS/day quota until a billing account is linked.
- Notification deep links (2026-11-05): every notification payload now carries `target: {screen, params}` from `app/Modules/Notifications/Support/NotificationTarget.php`; new `GET /api/notifications/{id}` opens one notification (marks it read) so the app can jump straight to chat, orders, wallet, jobs, HireMe, etc. Full suite: 499 tests OK.
- **Donation v2 enhancement landed** (2026-11-05): migration `2026_11_24_000001_enhance_donation_module.php`
  is **Ran** on local MariaDB (backup at `storage/backups/atutu-before-donation-v2-20261105.sql`,
  3 legacy donations got `DON-YYYYMMDD-XXXXXXXX` receipts, goal-reached backfilled). Adds campaign
  lifecycle (`paused_at`/`closed_at`/`halfway_notified_at`/`goal_reached_at`/`created_by`), donation
  receipts/currency/refund columns, `donation_recurring_plans` and `donation_campaign_updates`.
  Code: thank-you/receipt + 50%/100% milestone notifications, campaign updates feed, top-donor
  leaderboard, `donations:process-recurring` (every 15 min, wallet debit, failure→pause), refunds
  (wallet credit + loyalty reversal under a derived `<source>_refund` source to respect the
  `loyalty_source_unique` index), admin JSON API (`/api/v1/admin/donations/*`) and admin web
  console (`/admin/donations`), CSV exports, OpenAPI + README updated. Note: MariaDB caps index
  names at 64 chars — the updates index is explicitly named
  `donation_campaign_updates_campaign_published_index`; SQLite tests do not catch this.
- **BusinessAccounts v2 enhancement landed** (2026-11-05): migration
  `2026_11_25_000001_enhance_business_accounts_module.php` is **Ran** on local MariaDB
  (adds `auto_renew`, `renewal_count`, `renewal_failures`, `expiry_reminder_stage`,
  `proration_credit`, `renewed_from_id`, `renewed_at` and broadcast
  audience/status/schedule columns). `BusinessAccountService` adds auto-renew,
  `renewDueSubscriptions`, proration credit on plan switches, staged 7/3/1-day reminders,
  overdue expiry and payment history; `BusinessBroadcastService` adds customer segments
  (all/recent/top buyers), drafts, scheduled sends, cancellation and quota accounting
  (sent + scheduled); analytics supports 7/30/90-day or explicit date ranges with a daily
  series, repeat/top customers and CSV export. New commands `business-accounts:renew`,
  `business-accounts:remind`, `business-broadcasts:dispatch`; admin JSON API
  (`/api/v1/admin/business/*`) and web console (`/admin/business`); OpenAPI, README,
  `.env.example` and notification types (`business.*`) updated. Tests:
  `BusinessAccountV2Test` + `BusinessAdminTest` (15 tests) and the existing
  `BusinessAccountTest` (7) pass; admin smoke test covers the new page/export.
- **Trade v2 design package landed** (2026-11-05) in `docs/trade/`:
  - `00-architecture.md` — scope mapping, domain model, organization/KYB, escrow money model, commission, B2B/B2C/G2B/G2G flows, security, rollout.
  - `01-schema.sql` — 30 new tables + additive changes to `trade_listings` / `trade_inquiries`; generated-column uniqueness for accepted quote and open dispute; hash-chained `trade_audit_events`.
  - `02-api-state-machine.md` — endpoint catalogue, 11 state machines, permission matrix, payload examples, error codes, realtime events, scheduled jobs.
  - `03-mobile-ux.md` — navigation, buyer/supplier/agency/admin journeys, 41-screen inventory, status→UI mapping, edge states.
  - `README.md` — package index, implementation phases, exit criteria, open decisions.
  - Schema syntax-checked against local MariaDB in a throwaway database: 39 tables (with stubs), 112 FKs, both generated columns present. Scratch DB dropped; project DB untouched.
  - **No runtime code, migration, routes or config yet** — `docs/trade/README.md` is the source of truth.

- **Wallet minimum balance** (2026-11-05 21:39): `config/atutu.php` → `wallet.min_balance`
  (`ATUTU_WALLET_MIN_BALANCE`, default `10000`) is a locked reserve. `WalletService::withdraw()`
  locks the wallet row and rejects payouts that would leave less than the reserve;
  `GET /api/wallet` returns `min_balance` and `withdrawable`. README, `.env.example` and
  OpenAPI updated; `WalletLogicTest` (reserve + endpoint) and `AtutuPayTest` adjusted.
  Full suite: 638 tests / 6016 assertions, OK.

- **Membership v2** (2026-11-06): plan fields `trial_days`, `min_spend_for_discount`,
  `max_discount_amount`, `tier_level`, `is_featured`; subscription lifecycle columns
  (`auto_renew`, `renewal_count`, `renewal_failures`, `expiry_reminder_stage`,
  `proration_credit`, `is_trial`, `trial_ends_at`, `grace_ends_at`, `is_comped`,
  `renewed_at`, `refunded_at`, `switched_from_plan_id`, `granted_by_id`, `refunded_by_id`).
  Migration `2026_12_02_000001_enhance_memberships_module` is Ran on MariaDB.
  Lifecycle: trial days on the first membership, plan-switch proration credited to the
  wallet, in-place auto-renew with grace window and staged 7/3/1-day reminders, plus
  admin pause/activate, duplicate, reorder, bulk update, comped grant, extend, refund
  (reverses loyalty) and force-expire. Scheduler: `memberships:renew` (hourly at :10),
  `memberships:remind` (daily 08:15), `memberships:expire` (hourly).
  `MembershipV2Test` (11 tests) passes; README, `.env.example` and OpenAPI updated.

- **Admin console parity** (2026-11-06): every data-bearing Blade admin module now follows the
  Mingalarpar console anatomy (overview + tab bar with live counts, stat grid, chart,
  filtered lists, detail pages, inline actions, CSV export, Settings tab). Added the
  shared module settings controller/view (`admin.modules.settings`) driving settings
  groups for ads, business, calls, conversations, devices, donations, hireme, learning,
  locations, marketplace, memberships, miniapps, notifications, payments, shop, taxi,
  trades, wallets and webhooks; added a `decimal` settings type so taxi money/ratio
  fields keep their precision. Shop gained a real Overview at `/admin/shop`
  (`admin.shop.index`, trend chart, top products, recent orders, pending vendors) and
  CSV exports were added for savings accounts/transactions, taxi rides, mini-app
  businesses and webhook deliveries. `AdminPanelSmokeTest` covers every page, filter
  variant, export and bulk endpoint → 3 tests / 314 assertions OK; live console
  verified on `https://10.133.69.157/Atutu/public/admin` (shop overview, wallet/taxi
  settings render and save).

- **Trip alerts / destination reminders** (2026-11-13): members set their own arrival
  reminder before a taxi, bus or any other ride and are notified on approach and on
  arrival. New `TripAlerts` module (`trip_alerts` table, migration
  `2027_01_03_000001_create_trip_alerts_table`, Ran locally; schema baseline
  regenerated to 266 tables). API: `GET/POST /api/trip-alerts`,
  `POST /api/trip-alerts/ping`, `DELETE /api/trip-alerts/{alert}`. Ride-linked taxi
  alerts are judged from the assigned driver's pings in
  `TaxiRideService::recordTrackPoints()` (works with the app backgrounded) and are
  resolved by `complete()`; all other alerts use the member's position from
  `/devices/locations` uploads or the foreground ping. Approach/arrival are claimed
  with conditional updates so each fires once. Notifications `trip.approaching` /
  `trip.arrived` target the new `trip-alerts` mini app (seeded tile, bell icon,
  PWA screen with destination search, radius/lead/TTL options, watcher and cancel).
  Taxi ride screen has an "Arrival alert" action; Bus Guide offers "Alert me at this
  stop". `trip-alerts:expire` runs every 10 minutes. Config under `trip_alerts` in
  `config/atutu.php` and `.env.example`. Tests: `TripAlertTest` 8 tests / 46
  assertions; `TaxiTest` + `DeviceLocationTrackingTest` 24 tests / 250 assertions
  still pass. PWA screens were not exercised in a browser (no JS runtime available
  locally).

- **Customer & booking alerts across modules** (2026-11-13): the Trip Alerts engine now
  serves both sides of a booking, not just travel. `trip_alerts` gained `context`
  (travel/hire/dining/market/delivery/cinema), `audience` (customer/provider), `kind`,
  `mover` (self/counterparty), `source_type`/`source_id` and `counterparty_user_id`
  through migrations `2027_01_07_000001_extend_trip_alerts_for_customer_alerts` and
  `2027_01_07_000002_add_mover_to_trip_alerts` (both Ran locally).
  `TripAlertService` now resolves each booking source into coordinates and copy and
  opens a de-duplicated alert per recipient; auto-tracking is wired into
  `HireOfferService::accept()` + `HireSessionService::start()`,
  `DiningReservationService::create()`/`cancel()`,
  `MarketRedemptionService::redeem()`/`cancel()`/`void()`/`approveBill()`,
  `DeliveryService::create()`/`ping()`/`cancel()`/`fail()`/`deliver()` and
  `CinemaTicketingService` order purchase/cancel.
  `POST /trip-alerts` accepts `context`/`source_type`/`source_id`/`audience` for
  manual booking alerts, `GET /trip-alerts` filters by `context`, and the ping
  response reports `relayed` when the caller's movement resolved someone else's
  alert. Notification types: `trip.*` (travel customer), `alert.approaching` /
  `alert.arrived` (booking customer), `alert.customer_nearby` /
  `alert.customer_arrived` (provider); all route to the `trip-alerts` screen via
  `NotificationTarget`. PWA cards show context icons, audience labels and a link
  back to the booking, and only start the foreground watcher for `mover=self`
  alerts. Config adds `auto_track` and `booking_grace_minutes`. Tests:
  `TripAlertTest` 8 / 46 and `CustomerAlertTest` 7 / 59 pass, the full suite is
  1,515 passed / 14,471 assertions (2 skipped). The Trip Alerts screen was
  loaded in the in-app browser (empty state, new copy, no console errors); card
  rendering with live booking data was not exercised there.

- **Book / Menu / Order are in-app on business profiles** (2026-11-17): the
  directory page no longer sends members to a venue's own website. `native.book`,
  `native.menu` and `native.order` in `BusinessResource` describe what Atutu can
  do itself — reservations come from the linked Dining venue, menu and ordering
  from the linked restaurant vendor. New nullable `businesses.dining_venue_id`
  (migration `2027_02_11_000001_link_businesses_to_dining_venues`, Ran on
  MariaDB) owns the venue link; `Business::diningVenue()` and
  `Business::restaurantVendor()` read it, and `BusinessController`
  (index/show), `NearbyController` and `BusinessShopController` eager-load
  `diningVenue` so lists carry the same payload without extra queries. Admin
  gained `POST /admin/mini-apps/businesses/{business}/venue`
  (`admin.miniapps.businesses.venue`, published venues only, audited as
  `admin.business_venue_linked`) and the business page now shows In-app badges
  instead of outbound links. `booking_url` / `menu_url` / `order_url` keep their
  data but drive no member-facing action: the external anchors in
  `public/web/app.js` were replaced by `miniGo()` to `dining-detail` (Book),
  `restaurant` (Menu / Order) and the in-app cart flow. Tests:
  `BusinessNativeActionsTest` 4 / 22, `BusinessVendorLinkTest` 15 / 98,
  `AdminConsoleModulesTest` 4 / 115, `BookingModulesTest` 14 / 206,
  `RestaurantTest` 18 / 282 and `RestaurantWebPortalTest` 9 / 69 all pass.
  `app.js` loads with no console errors; the
  business detail screen itself was not clicked through, and no local business
  has a venue link yet, so every `native.*` still reports `available: false` on
  the live database (0 restaurant vendors, 3 dining venues).
  Follow-up for the interconnection programme: this uses a direct
  `MiniApps → Dining` model import, which plan A replaces with a capability
  handler.

- **Mindfulness is open to the community** (2026-11-19): the Dhamma library's
  tagline is now *every one can contribute*, and members can actually do it.
  Migration `2027_03_07_000001_add_contribution_review_to_mindfulness_items`
  (Ran) adds `origin` (admin|community), `status` (pending|approved|rejected),
  `source_url`, `created_by`, `reviewed_by`/`reviewed_at`/`review_note`, and a
  `guide` content type joins book/article/audio/video/practice. `is_published`
  stays the single visibility gate — every existing read path (home, library,
  detail, media/cover streams) hides an unreviewed offering without a new
  check, and `status` only explains why an item waits. Member API:
  `GET /api/mindfulness/contributions/meta` (types, topics, languages, cover
  limit, approval mode, reward, quota), `POST /api/mindfulness/contributions`
  (JSON or multipart with an optional `cover`; ≥40-character description for
  guide/article/practice, mandatory `source_url` for book/audio/video —
  contributors never upload media), and `GET /api/mindfulness/contributions`
  for the caller's own items with counts. `MindfulnessContributionService`
  enforces the daily cap and per-member duplicate titles, notifies the
  contributor and the admins, and on approval credits
  `LoyaltyTransaction::SOURCE_MINDFULNESS_CONTRIBUTION` (25 points, idempotent
  on source + item id, so restore→re-approve cannot pay twice). Admin queue at
  `/admin/mindfulness/contributions` (`admin.mindfulness.contributions.approve|
  reject|restore`, all behind `dedupe` and audited) filters by state, shows the
  contributor and the external link, and links from an "Offerings to review"
  tile plus an `awaiting` filter on `/admin/mindfulness`. The PWA gained the
  `mindfulness-contribute` screen (`buildMindfulnessContribute`, type-aware
  fields, live cover preview, quota line, "My offerings" tab) plus attribution
  on cards and in the reader; the bundle currently ships as
  `?v=20261119-dhamma-home` with shell cache `atutu-shell-v118`. `.env.example` documents
  `ATUTU_MINDFULNESS_CONTRIBUTIONS|REQUIRE_APPROVAL|DAILY_CONTRIBUTIONS|CONTRIBUTION_POINTS`,
  OpenAPI covers all three endpoints (JSON + multipart) and `MindfulnessSeeder`
  now includes an approved community guide. Tests:
  `MindfulnessContributionTest` 14 passed / 92 assertions, `MindfulnessTest` 9
  passed / 65 assertions and `MindfulnessSeederTest` 2 passed / 12 assertions
  (36 passed / 674 with `MindfulnessArticlesTest` and `MiniAppManifestTest`). Verified live in the
  browser: member submits an offering → toast → row shows "Waiting for review"
  and quota drops 5/5→4/5, then an admin approves it from the queue and it
  appears in the library with "Offered by …" (smoke rows deleted afterwards).
  `MindfulnessSeeder` has now been run once against the shared local MariaDB, so
  the three sample articles exist. Only one counter pair differs from this file —
  `five-precepts-in-daily-life` is at 1288 likes / 95 comments against the
  1287 / 94 declared here (a member like and comment left over from verifying the
  comment-delete flow) — and that single row is what a re-seed must not rewind.
  The other two pairs (`path-to-true-happiness` 2532/186,
  `metta-meditation-for-beginners` 943/58) match the file exactly and are invented
  demo figures, not accumulated community engagement, so they should not be read
  as organic activity. `MindfulnessSeeder` was made non-destructive accordingly:
  on a slug that already exists it drops `likes_count` / `comment_count` and keeps
  the live `is_published` / `published_at`, so a re-run restates the text fields
  without republishing what an editor pulled — pinned by
  `tests/Feature/MindfulnessSeederTest.php`. The approved community guide it also
  carries is still absent from this database (`type=guide` count 0) because that
  row landed after the run, and `php artisan db:seed` is refused by the permission
  guard in the current Desktop mode — the owner should run it locally, where it is
  now safe for the engagement counters (`DatabaseSeeder:33` already calls this class).

- **Mindfulness now reads as a Dhamma app** (2026-11-19): the mini app was
  restyled to the gold/cream Dhamma look and gained Dhamma Articles as a real
  content type. Migration `2027_03_09_000001_add_dhamma_articles_to_mindfulness`
  (Ran) adds `excerpt`, `likes_count` and `comment_count` to `mindfulness_items`
  plus `mindfulness_item_likes` (unique per item+member) and
  `mindfulness_item_comments`. `TYPE_ARTICLE` sits in `TYPES`/`TYPE_META`
  (ဓမ္မဆောင်းပါးများ) beside the existing `guide`, and articles join
  `WRITTEN_TYPES` in the contribution controller, so a contributed article needs
  ≥40 characters of text and gates through the same review queue — no second
  status vocabulary. Engagement routes: `POST /api/mindfulness/items/{id}/like`
  (toggle, returns `liked_by_me`), `GET`/`POST
  /api/mindfulness/items/{id}/comments` and
  `DELETE /api/mindfulness/items/{id}/comments/{comment}`; reads are public,
  writes are authenticated, counters move inside the same transaction, and
  `scopeWithLikedBy` resolves the viewer's like with one subquery instead of a
  per-row count. `MindfulnessItemResource` exposes `excerpt`, `likes_count`,
  `comment_count`, `liked_by_me`; the admin form has an Excerpt field and drops
  the media input for article/guide.
  On the client (`public/web/app.js`) `dhammaHero` (Buddha banner with serif
  title, quote and the shared `module-hero-tagline` pill), `dhammaQuickTiles`
  (Listen Dhamma · Meditation · Dhamma Articles · Ask AI), `dhammaNowPlayingCard`
  (progress + play/pause over the existing media stream), `dhammaTabbar`
  (Home · Meditation · Q&A · Profile, sticky and stack-resetting),
  `dhammaArticleCard`, `dhammaAiBanner` and the new `mindfulness-profile` screen
  (streak/minutes/points, activity grid, settings rows) sit on top of the
  existing data calls; the Q&A and meditation screens keep their endpoints.
  Bundled artwork is eight WebP files in `public/web/media/dhamma/` resolved
  through `dhammaAssetUrl` (it needs `BASE_PATH`, since `MEDIA_ORIGIN` is only
  the host and the app can live under `/Atutu/public`), and article cards
  without a cover rotate through that set instead of repeating one image.
  Tests: `MindfulnessArticlesTest` 5 passed; run together with
  `MindfulnessContributionTest`, `MindfulnessTest`, `MindfulnessSeederTest` and
  `MiniAppManifestTest` the merged tree is 36 passed / 674 assertions. Browser verification was DOM and
  computed-style only (the in-app viewport reports 0x0, so no screenshots):
  like 1287→1288, comment post 94→95 then delete 95→94 with the row removed,
  tabs swap views, and the hero/tile/pill CSS resolves. Those checks left two
  live artifacts on the shared database — @aung likes `five-precepts-in-daily-life`
  (1288) and one of its comments (count 95) — which were not removed because
  deleting shared rows was not requested.

## What We Are Doing Right Now

- **WavePay hosted checkout is implemented and unit-tested; staging is not
  connected yet.** `WavePaymentTest` is 5 passed / 38 assertions with
  `Http::fake`, and Shop/Wallet suites are green. Blocked on the owner: the
  staging base URL and Wave sandbox merchant id/secret must be placed in the
  staging `.env` (never in chat or the repo), and the callback URL must be public
  HTTPS 443 with a CA-issued certificate. Once those exist, the smoke check in
  `docs/shop/SHOP_DEPLOYMENT.md` is: top up, follow the redirect, pay in the Wave
  sandbox, confirm the callback lands and the wallet/order settles. KBZPay direct,
  CB, AYA and UAB need merchant API specs or an aggregator before adapters.
- **Shop Phase 0 + 3 is implemented, migrated and verified locally.** The clean
  full suite is recorded in `docs/shop/SHOP_TESTING.md` (866 passed / 8,034
  assertions; one unrelated `AvatarPrivacyTest` long-run flake that passes
  alone). Next: seed a product with variants so the variant UX can be clicked
  through live.
- **Mingalarpar marketplace is complete in code, tests, docs and the local database.**
  Migration `2026_11_29_000001_create_mingalarpar_market_tables` is Ran on MariaDB;
  `php artisan db:seed --class=MingalarparMarketSeeder` populated 9 categories and
  (local only) 3 demo merchants/offers. `php artisan test --filter MingalarparMarket`
  → 15 tests / 114 assertions OK; full suite 663 tests / 6274 assertions OK.
- **BusinessAccounts v2 is complete in code, tests and the local database.**
  Migration `2026_11_25_000001_enhance_business_accounts_module` is Ran on MariaDB;
  `php artisan test --filter=Business` → 40 tests / 357 assertions OK.
  Scheduler: `business-accounts:renew` (hourly at :05), `business-accounts:expire`
  (hourly at :20), `business-accounts:remind` (daily 08:00),
  `business-broadcasts:dispatch` (every minute).
- **Donation v2 is complete in code, tests and the local database.** Migration
  `2026_11_24_000001_enhance_donation_module` is Ran on MariaDB; `php artisan test` →
  590 tests / 5381 assertions OK; `php artisan test --filter=Donation` → 26 tests /
  211 assertions OK. Campaign browsing (list, detail, updates, leaderboard) is public
  (no token) and live-probed 200; donations, receipts and recurring plans still require
  `auth:sanctum` (401). `donations:process-recurring` is queued every 15 minutes.
- **Ads v2 enhancement is complete in code, tests and the local database.** Migration `2026_11_23_000001_enhance_ads_module` ran on MariaDB; `ad_campaigns` has the new lifecycle/review columns and `ad_daily_metrics` exists (1 historical row backfilled).
- New HireMe admin controllers landed (~16:55–17:06): `AdminHireOfferController`, `AdminHireSessionController`, `AdminHireInvoiceController`, `AdminHireReviewController`; tests `AdminHireMeConsoleTest` / `AdminHireProfessionTest` were added and `AdminHireMeTest` updated. Not re-run in this session.
- `tests/Feature/IntegrationEventsTest.php` was extended (18:13) for integration events/webhooks/push.
- **Trade v2 is design-complete and waiting for review.** Scope is all four modes (B2C, B2B, G2G, G2B), delivered design/schema-first.

## What Is Next

### Mingalarpar marketplace

1. Keep `php artisan test --filter MingalarparMarket` green (15 tests, 114 assertions as of 2026-11-05).
2. Follow-ups: real media uploads for offers, Redis-cached catalog responses, export CSV for the admin ledger, and merchant payout/settlement reporting.
3. The Flutter client should read eligibility/discount data from the API only — never infer membership or redemption state locally.

### BusinessAccounts v2

1. Keep `php artisan test --filter=Business` green (40 tests, 357 assertions as of 2026-11-05).
2. Optional follow-ups: expose receipt PDFs, per-broadcast delivery stats, and
   let sellers choose the reminder lead times instead of the fixed 7/3/1 days.
3. Wallet must stay funded for auto-renew; failure notifications use
   `business.plan_renewal_failed` / `business.addon_renewal_failed`.

### Donations v2

1. Campaign browsing is public (`GET /api/v1/donation-campaigns` + detail/updates/leaderboard,
   `security: []` in OpenAPI). Donating, receipts and recurring plans stay authenticated.
2. Consider exposing receipt PDFs / emailed receipts (currently in-app notifications only).
3. Keep `php artisan test --filter=Donation` green (26 tests, 211 assertions as of 2026-11-05).

### Ads v2

1. Set `ATUTU_ADS_REQUIRE_REVIEW=true` if campaigns should require admin approval before delivery; otherwise they go live immediately.
2. Keep `./vendor/bin/phpunit --filter "AdsTest|AdminAdsTest"` green (22 tests, 146 assertions as of 2026-11-05).

### Trade v2

1. Resolve the open decisions in `docs/trade/README.md`: commission rates, gateway escrow model, e-signature legality, treasury integration, escrow licensing, supported currencies/FX.
2. Back up the `atutu` database, then convert `docs/trade/01-schema.sql` into `database/migrations/2026_11_21_000001_create_trade_v2_tables.php` and run it on staging first.
3. Phase 1 runtime: `OrganizationService`, `VerificationService`, `CatalogService`, `RfqService`, `QuoteService`; policies; API controllers/resources; admin verification queue.
4. Extend `docs/openapi.yaml`, `NotificationTarget`, chat special-message types and tests as each phase lands.
5. Phase 2: orders, `trade_clearing` wallet account + escrow reasons, contracts, shipments, disputes, reviews.
6. Phase 3: G2B tenders, G2G agreements, government approvals, GRN/treasury recording, audit export.
7. UX implementation follows `docs/trade/03-mobile-ux.md`.

### HireMe v2 (follow-ups)

1. §4.11 admin JSON endpoints are now complete (`metrics`, wallet `adjustments`,
   `PATCH .../commission`, `POST .../unblock`, plus disputes/resolve/void/settle-offline).
2. Posting fee rollout is configured locally: `ATUTU_HIRE_ME_POSTING_FEE=1000`,
   `ATUTU_HIRE_ME_POSTING_REFUND_MINUTES=60`; set production values before deploy.
   Still open: decide per-invoice vs final-settlement rating prompts.
3. Keep `./vendor/bin/phpunit --filter HireMe` green (62 tests, 1104 assertions as of 2026-11-07).

## Commands

```bash
php artisan migrate:status
php artisan migrate
php artisan shop:release-abandoned-orders
php artisan test --filter=Shop
php artisan test --filter=Donation
php artisan test --filter=Business
php artisan donations:process-recurring
php artisan business-accounts:renew
php artisan business-accounts:remind
php artisan business-broadcasts:dispatch
php artisan mingalarpar:market:maintain
php artisan db:seed --class=MingalarparMarketSeeder
php artisan test --filter MingalarparMarket
./vendor/bin/phpunit --filter "HireMeTest|AdminHireMeTest"
./vendor/bin/phpunit --filter "JobReferralTest|JobTeamTest|JobsTest|JobsEnhancementTest|AdminJobTest|ApiDocsTest"
./vendor/bin/phpunit --filter "JobCompanyPageTest|JobCandidateProfileTest|JobEasyApplyTest|JobDiscoveryTest|JobPipelineTest|AdminJobTest|ApiDocsTest"
./vendor/bin/phpunit --filter "Ads|AdminAds"
./vendor/bin/phpunit

# Trade schema check (throwaway DB; never run against `atutu`)
mysql -u root -e "CREATE DATABASE atutu_trade_schema_check"
mysql -u root atutu_trade_schema_check < docs/trade/01-schema.sql
mysql -u root -e "DROP DATABASE atutu_trade_schema_check"
```

## Notes / Constraints

- XAMPP serves several Laravel apps (Atutu, gOS, …) from the same Apache workers.
  Dotenv's putenv adapter persists another app's variables in a worker, and its
  short-circuit then skipped Atutu's `.env`, intermittently pointing the
  connection at another app's database (`Table 'gos.personal_access_tokens' does
  not exist`). `bootstrap/app.php` now calls `Env::disablePutenv()` and preloads
  `.env` into `$_SERVER` whenever `APP_ENV` is absent there, so resolution stays
  request-scoped.
- Local MySQL (XAMPP MariaDB) runs without a Windows service; restart via `mysqld --defaults-file` if needed. Back up the DB before running migrations.
- Feature tests run on SQLite `:memory:` and apply every migration, so a migration that is Pending on MariaDB can still be "green" in tests — verify the real schema separately.
- Money paths: wallet ledger account `hire_clearing`, commission in bps snapshot on invoice; external payments create commission debt (negative balance up to `commission_credit_limit`).
- No escrow for v2 jobs (`payment_timing = postpaid`); legacy escrow rows stay readable.
- Trade v2 runtime has landed: `2026_11_21_000001_create_trade_v2_tables` is Ran
  on local MariaDB and the `/api/v1/trade/*` routes are registered (documented in
  `docs/openapi.yaml` on 2026-11-06). The earlier "design-only" note is historical;
  treat the runtime and `docs/trade/*` as the current contract.
- Shop variant data is absent in the local database: tests prove the flow, but a
  live demo needs a seller to create variants first.
- Trade schema requires MariaDB 10.4+ (generated stored columns, CHECK constraints); existing spot-board endpoints/tests must keep passing.
