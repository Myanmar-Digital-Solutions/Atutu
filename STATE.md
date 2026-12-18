# STATE

Last updated: 2026-11-24

## Project

**Atutu** — Laravel 12 (PHP `^8.3`; the CLI here is 8.4.27, XAMPP's own 8.5.12) mobile super-app backend + admin panel, running on XAMPP (`C:\xampp\htdocs\Atutu`).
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
- **Schema authority:** `docs/atutu/schema-baseline/schema.sql` (471 tables — 370 on the platform
  connection, 101 on `business`), regenerated on 2026-11-23 from a scratch rebuild; the copy in
  `HEAD` recorded 359. `scripts/ci/verify-migrations.sh` rebuilds **both**
  scratch schemas from migrations and passes with zero drift; `ledger:verify` confirms the ledger
  invariants and `identity:check-key` the blind-index key. The gate had been blind since
  `business:split`: `schema:baseline` dumped the default connection only, so the 21 suite tables
  created on `business` were missing from the snapshot and no rebuild could ever match it. The
  **live** databases were brought up to that same set on 2026-11-23 (6 migrations; `migrate:status`
  now reports nothing pending) after full dumps into `storage/app/premigrate-2026-11-23/`.
- **Backup proof:** `scripts/ops/backup-database.sh` + `scripts/ops/restore-drill.sh` restore
  into a throwaway database and verify table count, users and zero-sum balances (PASSED).
- **Contract gate:** `ApiDocsTest` is green; all `/api/v1` routes are documented.
- **CI:** `.github/workflows/ci.yml` — the file Phase 1 recorded as shipped but that was never in
  the tree — runs five jobs: Pint on the enforced paths, the destructive-migration guard, the
  applied-migration immutability guard (TD-41) and migration reproducibility, the OpenAPI
  contract, the SQLite suite and the MariaDB lane. The
  repository has no remote, so `scripts/ci/run-all.sh` runs the same gates here
  (`--full`, `--mysql`, `--rebuild`, or `--everything`).
- **MariaDB lane:** runnable for the first time. `phpunit.mysql.xml` pinned `DB_DATABASE` to a
  scratch schema but let the second `business` connection fall through to `.env`, so a lane run
  replayed 46 migrations into the live `atutu_business` schema; and `migrate:fresh` resets only
  the default connection, so both scratch schemas must start empty
  (`scripts/ci/reset-mysql-test-databases.sh`, called by CI and `run-all.sh`). Running it found
  defects SQLite cannot see — see `docs/atutu/PROGRESS.md`.

Known gaps: PHPStan is not wired; Pint is enforced only on paths that are already clean. The
MariaDB lane measured 2,625 passed / 5 failed / 2 skipped on 2026-11-23, down from 61 failures on
the first runnable pass — and **none of the five left are MySQL-only**: the same five fail on the
SQLite lane, inside three features other agents were editing at the time. The live schemas are now
**current**: after `mysqldump` backups of `atutu` (42 MB) and `atutu_business` (190 KB) into
`storage/app/premigrate-2026-11-23/`, the 5 pending migrations plus a new `award_votes` rescope ran
on 2026-11-23, so the G2G order CHECK accepts `g2g_agreement`, `crm_stages.position` is a real
`int unsigned` and the long `subject_type` widths exist in production. `schema:baseline --check`
against live still reports 62 index *names* that differ from a fresh rebuild (same columns, FK
backing indexes) — see TD-37 — and TD-41 now gates the practice that caused it: editing a migration
that already ran. This repository is being developed concurrently, so the OpenAPI and schema gates
must be re-run after external changes.

## What Has Been Done

- **Suite Guide — a helper that answers only from this build** (2026-11-22): the
  question a workspace asks before it buys anything is "how do I do X here?", and
  every honest answer to it is already in the code — a route, a permission key, a
  service that counts. New `app/Modules/Assistant` answers from those and from
  nothing else: no model, no network call, no API key, no translation layer, so
  an answer cannot drift from the screen it describes and cannot leak further than
  the seat that asked.
  Catalogue: `Support/HelpCatalog` holds 46 entries (42 tasks, 4 definitions) in
  seven groups with Myanmar aliases, and `Support/GuideSearch` ranks a question
  against them through `SearchText`, so Unicode and Zawgyi reach the same entry.
  `MIN_SCORE` is deliberately above a single shared word — "help" or
  "i want to change my password" match nothing rather than something plausible.
  `Services/LiveAnswers` keeps 11 data intents ("how many are on leave today") and
  reads each figure from the same controller method the screen uses, so help and
  UI show one number; a *how do I* phrasing is vetoed out of the numeric intents
  and left to the catalogue. Definitions quote the predicate the counting code
  publishes (`LeaveService::approvedOn()`, `AttendanceService::day()`,
  `LeaveService::countingRule()/balanceRule()`, `DocumentService::totalsRule()`)
  instead of restating it.
  Doors: `Support/GuideLink` resolves every destination through the platform's own
  authorities — `SuiteAvailability::state()`, `SuiteAccess::allows()`,
  `PermissionResolver::permits()` and `SuitePages` — and returns a link only when
  the asking seat would really get through. Otherwise it returns one of
  `permission_needed` / `role_needed` / `plan_needed` / `subscription_needed` /
  `app_closed` with the platform's own sentence and, where the seat can fix it, a
  way out (`suite.members`, `suite.organization`, `suite.plans`); a viewer who
  cannot fix it is told nothing more, and no route or button is ever invented.
  Pages the suite promises but has not built are marked `screen_ready: false` and
  the desk prints "Browser desk pending". Threads re-decide their doors when they
  are read, not when they were written, so a permission lost yesterday does not
  leave a live link in yesterday's transcript.
  Surfaces: the desk at `GET /suite/helper` (`suite.web`, plus
  `POST /suite/helper/ask` and `DELETE /suite/helper/thread`), a rail entry in
  `resources/views/suite/layouts/app.blade.php`, Blade partials under
  `resources/views/suite/helper/` and `.guide-*` styles in `public/suite.css`. It
  is on `suite.web` with no `{app}` segment **on purpose** — that middleware only
  runs the entitlement gate when it sees one, so a workspace that cannot afford
  the apps can still read how to buy them. Persistence is per seat and per
  workspace: `assistant_threads` + `assistant_turns` on the business schema
  (`2027_04_12_000001_create_assistant_tables`, Ran on local MariaDB in batch 38;
  run it on its own — `php artisan migrate` also holds
  `2027_04_11_000001_add_price_list_to_accounting_documents` from other work).
  The suite shell's icon rail gained the Guide entry, so `SuiteWebTest` counts
  four chrome items (Dashboard, Guide, All apps, account) beside the apps.
  Parity: `GET /api/v1/suite/assistant/topics` and
  `POST /api/v1/suite/assistant/ask` call the same `AssistantService` and return
  the same payload, documented in `docs/openapi.yaml`.
  Tests: `HelpCatalogIntegrityTest` (10) fails the build when a destination names
  an app, page, permission or route that no longer exists, when an answer is too
  long for a phone, when a definition quotes a figure it does not own or when a
  suggested prompt is one this build cannot answer; `GuideDeskTest` (13) and
  `GuideApiTest` (9) cover the desk and the phone together — 32 passed / 1,346
  assertions — including live-figure parity against `LeaveService`, cross-seat
  thread invisibility, paywall reachability and `Http::assertNothingSent()`.
  `CorePlatformIsolationTest` now scopes both new tables, and
  `BusinessSchemaBoundaryTest` + `ApiDocsTest` stay green.

- **AI — every provider's key in the backend config** (2026-11-21): the
  Settings → Integrations console previously exposed one provider (Gemini) and
  `AiManager` hard-coded it, so any other vendor meant editing `.env` and
  restarting. New `app/Modules/Integrations/Ai/AiProviders` registry is the
  single list of providers — `config/services.php` builds its `services.ai.*`
  blocks from it, the settings schema builds one section per provider from it,
  and `AiManager` picks the request dialect from it, so a provider cannot
  appear in the console without a config block behind it. Eight providers are
  live: Gemini, OpenAI, Anthropic, Groq, Mistral, DeepSeek, xAI and keyless
  local Ollama. Groq/Mistral/DeepSeek/xAI/Ollama answer the OpenAI
  chat-completions format and share `OpenAiChatClient`; `AnthropicClient` uses
  the Messages API (`x-api-key`, `anthropic-version`, mandatory `max_tokens`);
  `JsonExtractor` recovers a JSON payload from prose or fences once for all
  three dialects. Keys stay in the encrypted `settings` store
  (`enc:v1:` via `Crypt`), each provider under its own
  `integrations.{provider}_api_key`, with the `{PREFIX}_API_KEY` environment
  value as the fallback and blank meaning keep-current — so switching provider
  never loses the other keys and nothing secret is written into a config file.
  Gemini's live key remained `GEMINI_API_KEY` in `.env` (53 chars, unchanged);
  nothing was copied into the database. Gateways follow: `HarvestAi` now asks
  `AiProviders::isReady()` for the active driver instead of comparing to
  `'gemini'`, `AiLayoutService` records the active provider's model, and the
  Dhamma failure copy no longer names one vendor. Tests: `AiIntegrationTest`
  13 passed / 71 assertions (all eight sections render, keys save separately
  and encrypted, DeepSeek posts to `/chat/completions` with a bearer header,
  Anthropic posts to `/messages`, Ollama is asked with no `Authorization`
  header); `AiLayoutTest` + `DhammaAiTest` 20 passed / 107 assertions;
  `AdminSettingsTest` 14 passed / 131 assertions. README and `.env.example`
  updated.

- **Resell — a share link that pays the member who brought the sale**
  (2026-11-21): slice 2a of the "business on the go" program, so a member with
  no shop, no stock and no delivery van can still earn from what they already
  recommend. A shop opens one of its own products at a cut of its **own** share
  (`200`–`4000` bps, default `1000`); a member takes a link, shares it, and the
  buyer's total never moves — only who receives part of it.
  Money path: `CheckoutService` resolves the token at order time and stores
  `reseller_link_id`/`reseller_amount` on the order item out of `vendor_amount`,
  after the platform fee is taken off the top. Settlement rides the one hook
  every paid path already uses — `VendorEarningsService::creditForOrder()` /
  `reverseForOrder()` — so wallet payment, gateway capture and the retry command
  all pay resellers and none of them pay twice: earnings are unique on
  `(order_item_id, user_id)`, credited to the wallet, then back-filled with the
  `wallet_transaction_id`. Cancelling an order reverses the commission with a
  `reseller_reversal` debit and restores every balance.
  Guardrails, because this is a payout rail: a member cannot earn on their own
  shop (`ValidationException`), a self-purchase resolves to no link, and
  `ATUTU_RESELLER_MONTHLY_CAP` (250,000) turns an over-cap commission into a
  `pending` row with a note and a notification instead of paying it — the cap is
  a queue, not a ceiling, so an admin release pays it anyway and `released_by`
  records whose call it was.
  Server: migration `2027_03_26_000001_create_reseller_tables` (Ran on local
  MariaDB, batch 29), `ResellerProgram`/`ResellerLink`/`ResellerEarning`,
  `ResellerService` (open/update/close/reopen/review/join/pause/resume/
  findByToken/recordClick/resolve/commissionFor/creditForOrder/reverseForOrder/
  release/void/overview/catalogue/forVendor), `ResellerController` +
  `VendorResellerController`, the `atutu.shop.reseller` config block and the ten
  `/api/v1/reseller*` + `/api/v1/vendor/reseller*` routes already in
  `docs/openapi.yaml`. `ResellManifest` (slug `resell`, icon `sell`, plum
  `#4A044E`, position 46, financial) adds the launcher tile, `NotificationCategory`
  routes `reseller.*` to the money inbox and `IncomeService` publishes `resell`
  as an income stream with its own count of live links.
  **Share URL fix:** the template defaulted to `{app_url}/r/{token}`, which
  collides with the public restaurant page `GET /r/{slug}` — a UUID satisfies
  `[a-z0-9-]+`, so a reseller link would have been read as a restaurant slug.
  The default is now `{app_url}/web/?resell={token}`, the same query hand-off the
  crew and job shares use, so no new web route was needed. `ATUTU_RESELLER_*`
  keys are documented in `.env.example`.
  Admin: `/admin/approvals` grows two tabs — **Reseller programmes** (a shop's
  product waits for review, approve or send back with a reason) and **Held
  commissions** (release or decline an over-cap cut, oldest first, with the
  member, the sale and why it is held) — driven by four `dedupe`-protected POST
  routes on the existing `AdminApprovalController`, which delegates the decision
  to `ResellerService` and leaves the notification to it, then audits
  `admin.reseller_*`. The overview panel and stat grid count both queues, so
  money waiting on a person is visible without opening a tab.
  PWA (`public/web/app.js`): `buildResell` (metrics, my shelf, latest
  commissions, the link I opened), `buildResellCatalogue` (search, per-sale
  figure, one tap to join and share), `buildResellEarnings` (paid/waiting/
  reversed tabs and the cash-out door), `buildResellPrograms` (a shop opens a
  product, pauses and reopens it) and `buildResellShare` (what a buyer lands
  on). The token is stored from `?resell=` as soon as the bundle runs — before a
  guest has a session to attach it to — and checkout sends it as
  `reseller_token`; detaching is a button, not a cleared cache. Router,
  `openMiniApp`, `GO_TARGETS`, `runIncomeAction`, `INCOME_STREAM_ICONS`,
  `MODULE_PALETTE`, `MINI_SERVICE_MYANMAR`, `MINI_HOME_INTENTS` and
  `notificationTargetView` all know `resell`. No cache bump was needed: the
  shell tag moved to `atutu-shell-v155` / `?v=20261121-group-bubble` after this
  code landed, so the served bundle already carries it.
  `GoService` gains a **Sell for a cut** quick tile (screen `resell`) for every
  member, deliberately not an action row: an over-cap commission waits on
  Atutu, not on the member, so counting it as "things you must do" would be a
  badge nobody can clear.
  Tests: `ResellerCommissionTest` (16, incl. the admin console driving the whole
  queue over HTTP) is green, `GoCockpitTest` (6) still passes, and
  `--filter=Shop` (83 tests, 998 assertions) shows the carve-out did not disturb
  vendor settlement.
  **Left red on purpose:** `MiniAppManifestTest`, `MiniAppPlatformTest`,
  `MiniAppWiringTest` and `MiniAppAccentTest` now report 54 registry apps where
  this slice's assertions say 53, and `MODULE_PALETTE` has no `games` key. The
  extra tile is the parallel `app/Modules/Games` mini app — its files, routes and
  admin views were being written in this same tree while this slice ran — so its
  author should move the launcher counts and client palette rather than have
  this commit guess their label, colour and position.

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
  While syncing the new Shop reseller surface three integration bugs surfaced and
  were fixed: `CheckoutService` and `VendorEarningsService` used a `$resellers`
  property that was never injected (every order placement failed), the earnings
  pass never called `ResellerService::creditForOrder()`, so commissions were
  carved out of the shop payout but never paid, and `SuiteContext::putSettings()`
  recursively merged settings, so zeroing the last restated gold-weight rung left
  the old figure in place. `ResellerCommissionTest` (15) and
  `SuiteAppSettingsTest` (9) now pass.

- **Games, Desk answers and launcher wiring** (2026-11-21): the `games` manifest
  (position 47, accent `#12B886`, `GET /api/v1/games*` documented) had shipped on
  the server and in the client screen, but the launcher knew nothing about it:
  `MODULE_PALETTE`, `MINI_APP_ICONS`, `MINI_SERVICE_MYANMAR` and
  `MINI_HOME_INTENTS` had no `games` entry, so `MiniAppAccentTest`/`MiniAppWiringTest`
  failed and the frozen 53-app contract still counted it out. All four maps now
  carry `games`, the manifest/platform contract is 54 tiles, and the income
  opportunity list is 7 with `resell` asserted. The Desk answer tests also exposed
  two real bugs, both fixed: a whitespace-only body was trimmed to null and
  answered "must be a string" instead of the service's "Write the answer…", and
  `PATCH code: null` could not clear a shortcut because `??` read the stated null
  as absent. `SuiteDeskAnswersTest` (7), `SuiteWebTest` (9, including the 500 on
  the pending-app screen), the mini-app contract files and `IncomeUniverseTest`
  were green (58 tests) when verified; the later `atutu_business` schema split
  (below) re-runs the suite against a second connection. The client shell
  cache was bumped for these edits to `atutu-shell-v160` /
  `app.js?v=20261121-games`; later client work has since moved it on.

- **Business schema split in flight** (2026-11-21, concurrent): `BusinessSchema`
  routes 39 migrations and their models to a `business` connection
  (`atutu_business`), provisioned by `BusinessSchemaConnector`. The code gate
  `BusinessSchemaBoundaryTest` and the suite screens (`SuiteWebTest`,
  `SuiteDeskAnswersTest`, `AdminSuiteConsoleTest`) currently fail while the split
  is mid-landing: business tables are not present on the test connection yet and
  several models still read their table off the default connection. New Awards
  application routes (`/awards/applications/{application}/documents|support`,
  `/awards/applications/evidence/{document}`, `/awards/my/recognitions`) are not
  in `docs/openapi.yaml` yet. Re-run `ApiDocsTest`, `BusinessSchemaBoundaryTest`,
  the suite web/desk tests and the full suite once the concurrent work settles.
  Settled for the database and the suite screens: `php artisan business:split`
  (new command) moves the 93 inventory tables, and their rows, off `atutu` onto
  `atutu_business` — `CREATE TABLE ... LIKE` for the structure (no foreign keys),
  `INSERT ... SELECT` for the rows, row counts checked before any platform copy is
  dropped, and the 144 keys that crossed the boundary left behind while the 100
  inside the business schema are re-declared; `--dry-run` prints the plan and
  `--keep-source` stops before the drop. Two screens were 500ing for a second,
  unrelated reason: `resources/views/suite/partials/icon.blade.php` typed its
  closure `: array` while its catalogue returns strings, so every include threw a
  TypeError. `BusinessSchemaBoundaryTest`, `SuiteWebTest`, `SuiteAppControlTest`,
  `SuiteWorkspaceProfileTest` and `CorePlatformIsolationTest` are green together
  (36 tests, 265 assertions), and `/suite` renders 200 from the new schema.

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
php artisan test --filter "SuitePlanWebTest|SuiteBillingTest|SuiteWebTest|ApiDocsTest"
./vendor/bin/phpunit --filter "Suite|Subscription|Wallet|Payment"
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

## Business Suite is a paid product (2026-11-21)

**Why:** the suite was free to whoever opened a workspace — every app switched on
with no licence behind it, and there was no way to buy one. A business tool that
costs the platform money to run has to be the thing a plan pays for.

**What gates now.** `SuiteAvailability` collapses two authorities into one answer
per app: the tenant's own switch (`ApplicationRegistry`) and the platform's licence
(`SuiteSubscription::covers()`, read from `suite_plan_features` and `addon_app`
invoice items). A workspace with no paying subscription gets `open: false` with
`locked_reason: unsubscribed`; an app its plan does not sell gets `plan`; an app the
owner switched off gets `disabled`. Only a row in `suite_subscriptions` that is
active and inside its period is a licence — a client flag never is. Trials stay
closed behind `atutu.suite.trials_open_apps` because no trial has been offered yet.
`atutu.suite.require_paid_plan` (env `ATUTU_SUITE_REQUIRE_PAID_PLAN`, default true)
is the escape hatch for an Atutu that should not paywall; phpunit sets it false so
the existing suite fixtures keep their meaning.

**Buying.** `GET /api/v1/suite/plans` is public; subscribe/renew/cancel run through
`SuiteSubscriptionService` and debit the signed-in person's wallet, raising a paid
`SuiteBillingInvoice` as the commercial record. The debit reason
`WalletTransaction::REASON_SUITE_PLAN` is wired into `REASON_ACCOUNTS` and
`MoneyBridge::ROUTES`, so the ledger balances. Idempotent replay charges once.
Billing routes sit on the seat check, not the app check: the bill must stay
reachable while every app is locked, or the paywall sells nothing.

**Both surfaces.** The browser launcher (`/suite/plans`, `resources/views/suite/
plans.blade.php`) and the mini-app (`#/suite-plans` in `public/web/app.js`) render
the same `status()` payload; a locked tile says what is missing and links to plans
instead of answering 403. `AdminSuiteController::grantPlan/cancelPlan` puts a plan
on a workspace without moving a wallet — the invoice is raised unpaid, which is what
a pilot or an offline sale is worth — and audits `admin.suite_plan_granted` /
`admin.suite_plan_cancelled`.

**Tests.** `tests/Feature/SuiteBillingTest.php` (API checkout, 13 green),
`tests/Feature/SuitePlanWebTest.php` (browser + console, 6 green). Gate:
`php artisan test --filter "SuitePlanWebTest|SuiteBillingTest|SuiteWebTest|
ApiDocsTest"`.

**Consequences to expect.** Existing live workspaces lock until they subscribe or
are granted a plan; re-run `php artisan db:seed --class=SuitePlanSeeder` on the
local MariaDB so the catalogue has something to sell.

## Web shell UI/UX pass (2026-11-21, client-only)

Four slices in `public/web/` only — no route, controller, resource, migration or
seed was touched. Pre-edit copies are in `.backup/uiux-20261121_071719/`.

**Messenger sidebar** (`index.html`, `styles.css`, `app.js`)

- Chat rows now carry a presence dot (`peer.last_seen_at` via the existing
  `presence()`, 120s window) and a group glyph, so a group and a person read
  differently without opening them; unread rows bold, `aria-label`/`aria-current`
  describe name, unread count and group state. Zero dots is correct data, not a
  bug — the seeded peers were last seen on 2026-11-19.
- Filter chips (`All / Unread / Groups / Direct`) above the list, roving
  `tabindex` + ArrowLeft/Right, persisted in `atutu.chatFilter`. Counts must add
  up: Groups 3 + Direct 5 = All 8.
- `Appearance` panel: light/dark/system preference (`atutu.themePref`, falls back
  to the legacy `atutu.theme`) plus a "Compact sidebar" switch that collapses the
  rail to 78px (`atutu.sidebarRail`, `#sidebar-rail-btn` ⇧ `Ctrl/Cmd+K` still
  focuses search). The rail is a wide-screen affordance: `applySidebarRail()`
  self-disables under `IS_MOBILE()` because collapsing the only pane on a phone
  would hide every chat behind an icon.
- Sidebar rail shortcuts (`#rail-dynamic`) list the apps the member pinned,
  skipping the five fixed entries. Recents moved out of that row into their own
  rail below it, so the same icon no longer sits twice in the sidebar.
- `#recent-apps-rail` (under the quick-access row) is the member's own launch
  history, read from `GET /mini-apps/recent` and written by `POST
  /mini-apps/{slug}/launch` on every `openMiniApp()`, so the row survives a
  second device, a private window or a cleared cache. The pill repaints before
  the POST settles; `atutu.mini.recent` still feeds the home "Jump back in" row
  until that slice is pointed at the same endpoints.

**Unified search from the sidebar** (`app.js`)

- One box answers chats (local filter), Mini Apps (cached `/mini-apps` registry +
  `MINI_HOME_INTENTS` + Myanmar service names) and everything else through the
  existing `GET /api/v1/discover` — the same endpoint and the same permission
  checks the in-app Search screen uses, so no new API surface.
- 320ms debounce with a sequence guard, loading/empty/error copy, recent-search
  chips in a focus-only popover (`atutu.search.history`), `Enter` opens the first
  result, `Escape` clears then blurs, and "Search everything for …" hands the term
  to the full Discover screen.

**URL-aware navigation** (`app.js`, `shellNav`)

- The shell mirrors its own state into browser history. `syncShellHistory()` is
  called from `renderMini()`, `selectConversation()`, `closeChat()` and
  `closeMiniApps()`; forward/sibling moves `pushState`, back/truncate moves
  `replaceState`, so the header chevron never adds a history step.
- `popstate` replays the snapshot, so hardware Back steps out of a mini-app screen
  exactly like the chevron, and a reload lands where the person left off
  (verified: Restaurants screen and `?chat=229` both restored after a hard reload).
- Query keys written: `chat=<id>`, `mini=<slug>`, `q=<term>` for Discover. All
  other params are copied through untouched, so the existing share links
  (`?restaurant=`, `?live=`, `?short=`, `?awards=`, `?category=`, `?nominee=`,
  `?edition=`, `?game=`, `?resell=`, `?notif_target=`) keep working, and
  `restoreShellFromHistory()` yields to any deep link that already opened a screen.
- A bare `?mini=<name>` link restores screens that need no params and pulls the
  header title/subtitle from the app registry; deeper screens need the history
  entry a reload keeps.

**Home and directory** (`app.js`, `styles.css`)

- Every tile gained a pin (star) button — separate control, `aria-pressed`, not
  nested in the tile button. Pinned apps drive a "Pinned by you" row on the home
  dashboard, sort to the front of the directory's All tab, feed the rail
  shortcuts, and persist in `atutu.favApps`. `paintTileStars()` repaints every
  instance of the same slug, because one app can sit in two rows at once.
- Today's Prices cards now show per-card freshness (`relativeTime(updated_on)`,
  e.g. "2 days ago") next to the existing trend badge.
- Verified by extraction: all 48 registry slugs have a real `openMiniApp()` case,
  so nothing falls through to the placeholder view.

**Cache discipline.** `index.html` and `sw.js` must carry the same `?v=` tag and
`SHELL_CACHE` has to move with it (`atutu-shell-v176` / `?v=20261121-crm-desk`
now); Apache marks `?v=` assets immutable, so a stale tag silently serves a stale
bundle.

**Verification limit.** The in-app browser surface reports a 0×0 hidden viewport,
so pixel layout and the collapsed rail could only be proven structurally (class
toggles, computed styles, forced `.is-rail`, storage keys) — no screenshot
evidence. Console stayed clean throughout.

## CRM adopted the suite desk (2026-11-21, client-only)

`buildSuiteCrm` in [public/web/app.js](public/web/app.js) is now the same desk shape
Books got: module menu, topbar with the workspace name and the health flags, an
underline tab row, one filter card, and two-tier grouped tables with `tfoot` totals —
the hero card / stat strip / `svcCard` grid is gone. Routes, APIs and the database are
untouched, and the accent stays Atutu blue rather than the reference's red.

- Eight parts live in the desk: Overview, Leads, Deals, Activities, Forecast,
  Routing, Duplicates and a new Reports tab. Reports is the previously unused
  `crm/reports/funnel` + `crm/reports/summary` pair, now wired to the funnel table
  and the owner/lost-reason breakdowns.
- Every number in a caption is a server aggregate (`*_count`, the money keys, the
  forecast block) — nothing is counted off the current page, because CRM list
  endpoints do not return the `meta.trail_balance` / `meta.totals` companions that
  `BooksLedgerQuery` emits. Adding them is a backend task for the book-keeping apps,
  not something the client can invent.
- Assignment-rule conditions render `is` / `is not` / `is blank` and the "Anything at
  all" catch-all — `any` was missing before, so those rules showed an empty `""`.
  Duplicate folding now batches ten at a time, matching
  `LeadDuplicateService::MAX_MERGE`.
- **The web shell is not the mobile client.** `bootstrap/app.php` registers
  `routes/api.php` twice: bare under `/api` (no envelope) and under `api/v1` with
  `ApiEnvelope`, which only matches `api/v1*`. `API_BASE` is `${BASE_PATH}/api`, so
  desk code reads payload keys at the top level and lists as `{data, meta}`. Probing
  `/api/v1` and asserting `json('data.summary')` is what made a working endpoint look
  broken — probe the surface the browser actually uses.
- Checked structurally: the whole-file parse is clean; each desk primitive and
  `desk-*` / `svc-*` class the CRM desk emits exists in the bundle and in
  `styles.css` (`desk-work` is the one deliberate exception — it is unstyled in both
  desks, and the container has no flex parent); all twenty `suiteApi()` paths and
  methods resolve in `routes/api.php`; rendered keys are proven present by an
  in-process Laravel check against `/api/...` (removed after use). The CRM suites
  stay green at 33 tests / 895 assertions.
- **Not visually confirmed.** The in-app browser still reports a 0×0 viewport, so the
  desk was never seen rendered. The cache contract moved with it —
  `?v=20261121-crm-desk` in `index.html` and `sw.js`, `SHELL_CACHE` at
  `atutu-shell-v176` — because Apache marks `?v=` assets immutable and a stale tag
  would have kept serving the pre-desk bundle. `curl -I` on the new tag answers
  `max-age=31536000, immutable` over the current 3,604,725-byte `app.js`, so the
  desk is what a returning member now downloads instead of the old shell.

## Business schema split — integration hardening (2026-11-21)

The suite now has two schemas: `atutu` (accounts, registry, plans) and `atutu_business`
(workspace rows). `App\Modules\Suite\Support\BusinessSchema` owns the inventory and
`BusinessSchemaBoundaryTest` is the gate; the following fixes came out of making every
existing flow survive the split.

- **Platform models say where they live.** `KeepsPlatformConnection` is applied to `User`,
  `SuiteWorkspace`, `SuiteMember`, `SuitePlan`, `Permission`, `Payment` and
  `MarketPriceItem`. Without it, a business model's `belongsTo(User::class)` inherited the
  business connection and looked for `atutu_business.users`; the boundary test's relation
  scan (1,400+ relations) now proves both sides.
- **Tests transact both connections.** `tests/TestCase.php` sets
  `protected $connectionsToTransact = [null, BusinessSchema::CONNECTION]`, because
  `RefreshDatabase` only keeps an in-memory PDO alive for transacted connections — the
  business schema was empty from the second test onward. A property, not a method: the
  trait method takes precedence over a base-class override.
- **Raw queries name the connection.** Services that use the query builder directly
  (`DB::table`) route tenant tables through `DB::connection('business')`
  (CRM duplicate/score, Help Center, Reports, Sequences). Validation rules use the
  `business.table` notation (`Rule::unique/exists`), because `DatabaseRule` only prefixes
  the connection for model class-strings. `SuiteSubjects::columns()` and
  `WebhookDispatcher` ask `BusinessSchema::connectionFor()` / `CONNECTION` by name.
- **Purchases transact across the line.** `BusinessSchema::transaction()` wraps a business
  transaction around a platform one. The purchase paths in `SuiteSubscriptionService` use it;
  so do 52 other writes across the suite apps — Accounting (21), CRM (8), People (6),
  Suite (5), Gold POS (5), Desk (2) and Help Center / Organization / Workflow / Subscriptions
  (1 each). Previously a short wallet rolled back the wallet movement on the platform
  connection while the ACTIVE subscription row on the business connection stayed behind — so
  a refused payment still opened the apps. Verified by `SuitePlanWebTest` ("a short wallet is
  answered before anything is charged") and `SuiteBillingTest` ("a wallet that cannot pay
  buys nothing"), and by the 286-test suite-app batch. The only remaining plain
  `DB::transaction` calls in those modules are the two platform-only seat operations in
  `WorkspaceService`, which touch only `suite_members` / `suite_workspaces`.
- **OpenAPI** documents the awards application pipeline (apply, mine, meta, timeline,
  withdraw, documents, support, evidence, recognitions, public certificate verify) and the
  Books additions (item catalogue, master preview, price lists, document note/send/remind/
  pdf/events, templates and their preview, budgets, the six trade and reconciliation
  reports) plus `POST /suite/web-entry`. `ApiDocsTest` is green (5/5).
- **Books inventory.** The five tables the concurrent Books work added
  (`accounting_items`, `accounting_document_templates`, `accounting_document_events`,
  `accounting_budgets`, `accounting_budget_lines`) are in `BusinessSchema::TABLES`, so the
  boundary gate covers their migrations and models.
- **Test assertions** that read tenant tables pass the connection argument
  (`assertDatabaseHas(..., 'business')`), and `BusinessSchemaBoundaryTest` covers models,
  inventory, migrations, relations and string SQL. All six checks pass.

- **The move itself is a command.** `php artisan business:split` takes a checkout
  that migrated before `DB_BUSINESS_DATABASE` was set: it clones each inventory
  table onto the business schema, carries its rows, proves the counts, re-declares
  the keys that stay inside the schema, drops the ones that pointed at platform
  rows, and only then drops the platform copies. `--dry-run` and `--keep-source`
  are there because the last step is the only irreversible one.

Suite status after the 2026-11-22 fixes (full serial `php artisan test`: 2,589 passed,
7 failed, 2 skipped, 28,136 assertions): the only remaining failures belong to concurrent,
in-flight work outside the split —
`AdminHarvestTest` (untracked Harvest module: missing `HarvestTargets` import, a test URL
rejected by the new https rule, one pause case) and the Gig integration expectations in
`GoCockpitTest` / `IncomeUniverseTest` (the services now return a `gig_poster` role and a
`gig` opportunity; those two tests have not been updated to the new indices). The other two
failures in that run were `ApiDocsTest` reporting `api/v1/prices/scan` missing; the block
exists in `docs/openapi.yaml`, and the file passed 5/5 on an immediate re-run, so it was a
transient read while another process was writing. ParseErrors seen in earlier runs were a
transient half-saved `routes/web.php`; the MiniApp suites pass 31/31 once the file settles.
On this checkout, treat those files as someone else's active work and re-run the suite
after they finish.

## Camera price scanner (2026-11-22)

A member points the Atutu camera at a thing — a bunch of bananas, a bag of rice, a
fuel pump — and gets that item's price with the information around it, not a chat
answer. `POST /api/prices/scan` (signed in, `throttle:price-scan`) takes a photo or
a typed name; `PriceScannerService` asks the configured AI provider only *what is in
the picture*, matches those names against the `MarketPriceItem` master in both
Unicode and Zawgyi spellings, and every number it returns comes from the quote feed
through `MarketPriceService::cardsFor()`. A model that invents a kyat figure has no
path to the member: it is never asked for one, none of its words are read as money,
and the prompt says so out loud (`PriceScanTest` asserts that instruction travels
with the photo). Each card carries unit, Myanmar name, today's min–max, shop count,
change, source label, updated date, catalogue description and — for the top hit —
the existing `RelatedContentService` "where to buy" block, so a scan reads as rich
as the price detail screen. Vision capability is an opt-in interface
(`AiVisionClient`), implemented by Gemini/Anthropic/OpenAI-dialect clients and
`RetryingAiClient`/`AiManager`; when the provider cannot see, `engine: "unavailable"`
comes back with a reason and the typed-name path keeps working.
`ATUTU_MARKET_PRICES_SCAN_IMAGE_MAX_KB` defaults to 2048 because a 2.2 MB camera file
timed the provider out at 30 s while a 199 KB rescan of the same picture answered in
7 s; the web client therefore downscales to a 1280 px edge at JPEG 0.82 before upload.

Client: `price-scan` mini view in `public/web/app.js` (rear-camera preview, capture,
gallery pick, typed fallback, priced result card, tap-through to history/report),
reaching it from the Market Prices hero and the `market-prices` manifest `scan`
link; styles in `public/web/styles.css`; shell cache tag bumped to
`?v=20261122-price-scan` in `index.html` and `sw.js` (verified served, not just on
disk). Verified: `tests/Feature/PriceScanTest.php` 8 passed / 58 assertions, and
`MarketPricesTest` + `AiIntegrationTest` + `ItemMasterLinkingTest` 43 passed. Not
verified: no screenshot or camera run — this checkout has no camera device and the
in-app browser viewport is unavailable, so the screen is proven structurally and by
its data contract.

## Platform consistency, fares and guard audit (2026-11-22)

- **Launcher registry re-synced.** `mini-apps:discover` reported two drifts: `market-prices`
  had gained the `scan` link (the price scanner) without its row being updated, and the
  `legal` tile had a manifest but no row. `mini-apps:discover --sync` created the Legal tile
  and refreshed 48 rows / 126 capability edges; the command now prints "The launcher registry
  matches the manifests" (55 manifests, 49 tiles, 22 capabilities). The `mini_apps` rows are
  a projection, so a deployment must run the same `--sync` after a manifest change.
  `php artisan test --filter MiniApp` → 100 passed / 1,869 assertions.
- **Bus Guide now carries a real fare.** All 141 active YBS routes had `fare = NULL`, so the
  network summary and every journey leg showed no price (the view fell back to static copy).
  `BusRoutesSeeder` now writes the standard YBS cash fare of 400 Ks per ride (350 Ks on a YPS
  card, as the guide copy already states), the seeder was run, and `BusRouteTest` gained
  `test_seeded_routes_carry_the_standard_ybs_fare`. Verified through the service:
  `network()` returns `fare_min: 400, fare_max: 400` and a Sule–Dagon plan returns
  `fare: 400`. Bus suites: 45 + 16 tests green; `MarketPricesTest` 24/24 green.
- **Security guard audit.** Of 3,355 API routes (1,804 writes), every write route carries
  `Authenticate`/`Signed`/`Throttle`; the 46 public writes (23 endpoints in both the legacy
  and v1 groups) are OTP request/verify, public price quotes, view/play analytics, suite
  portal token routes, and provider callbacks. The callbacks do not trust the path:
  `HostedPaymentService::handleCallback()` verifies the gateway signature and the amount
  before settling, `TradeESignatureService` checks an HMAC over the raw body with
  `hash_equals`, and only `/admin/forgot-password` + `/admin/reset-password` are public
  admin writes (by design).
- **Automation registry.** `schedule:list` shows 68 commands; every command named in
  `routes/console.php` exists in `artisan list` (no dangling schedules). 68 command classes
  live under `app/Modules/*/Console/Commands`.
- **Open data state.** Approved price quotes are current through 2026-11-19 (1,917 in the
  last seven days) but none carry today's subject date; the feed is supplied by members,
  admins and harvest, so no code invents a figure. Keep the quote feed running to keep the
  Market Prices cards fresh. Locations data is healthy: 359 areas, 52,381 businesses, 141
  bus lines with 1,075 stops across 43 townships.

## Door scanner and the shared camera helper (2026-11-23)

`public/web/app.js` had two camera screens and two copies of the same plumbing, and only
one of them decoded anything: the wallet scanner hard-coded `formats: ['qr_code']` inside
its own `startCamera`, while the price scanner captured stills. `startCodeScanner({ video,
status, formats, hint, onCode })` is now the one implementation — secure-origin guard,
rear-facing `getUserMedia`, `BarcodeDetector`, 500 ms poll, stream released *before*
`onCode` runs — and the wallet screen calls it with `['qr_code']` unchanged: a pay code is
a signed link or a wallet number, and no product barcode names a person.

New: the **door** (`ticket-checkin`, reached from the Events hero). `GET
/tickets/organizer/events` → pick the event → `GET /tickets/organizer/events/{id}` for
`checked_in` / `tickets_sold` → scan or type a code into `POST
/tickets/organizer/events/{id}/check-in`. The event comes first because a ticket code is
only unique *inside* one event: `TicketSalesService::checkIn` looks it up beside the event
it was handed. `doorTicketCode()` takes the `atutu://…/ticket/` wrapper a cinema pass
prints off and upper-cases the rest, which is how the service matches it. Codes are `TK`
plus 18 uppercase characters, so they also sit inside the endpoint's 40-character ceiling.

`ticket-writes` throttles check-in to 10 a minute (`ATUTU_TICKET_WRITES_PER_MINUTE`), so a
429 is deliberately not filed as "not admitted" — the pass may be perfectly valid and the
usher has to scan it again — while a 422 from the service is recorded as refused. Nothing
is stored on the device beyond the scan queue, which lives in `view.state` and resets when
the screen is left; the authoritative count of who got in is the event stats.

Buyer side: Events tickets were text codes only, so there was nothing to point a camera at.
`buildTicketsMine` now draws a QR for each *valid* ticket with the existing `qrCodeNode()`
(Cinema already did this), so the pass a member shows and the code an usher reads are the
same string. No route, controller, migration or response shape changed.

Verified: `tests/Feature/EventTicketingTest` 12 passed / 103 assertions, including a new
`test_organizer_door_exposes_events_counts_and_scannable_codes` that pins the three shapes
the door reads (event list, stats counters, `ticket_type.name` on check-in) and asserts the
code pattern a camera must be able to hand over; `BookingsTest` 10 passed. `node --check`
clean on `app.js` and `sw.js`; shell tag `?v=20261123-door-scan` in `index.html` and
`SHELL_ASSETS`, `SHELL_CACHE` raised to `atutu-shell-v188`, and the served bundle compared
byte-for-byte against disk with `cmp` rather than trusted. Not verified: no real camera run
and no screenshot — this checkout has no camera device and the in-app browser viewport is
unavailable, so the decode loop, the rear-facing constraint and whether a phone can focus
on a 148 px on-screen QR are proven structurally and by their data contract only.

## Launcher status performance (2026-11-23)

- **The directory counters dominated `/mini-apps/status`.** `MiniAppStatusService::forUser()`
  runs 49 tiles / 20 statuses = 78 queries; the whole call measured 760 ms cold and ~425 ms
  warm. Two tiles were the cost: `RestaurantsManifest` (171 ms) and `BusinessesManifest`
  (110 ms). Both count `businesses` with `deleted_at IS NULL`, which the original
  `(is_active, category)` index does not carry, so MariaDB did a clustered-index lookup per
  matched row. The clustered index is 17 MB and the local MariaDB buffer pool is 16 MB, so
  those lookups fell out of memory.
- **Fix: covering indexes, not caching.** `2027_05_06_000001_add_directory_count_indexes_to_businesses_table`
  adds `(is_active, deleted_at)` and `(is_active, category, deleted_at)`; the same queries now
  report `Using index` with no row lookups. Only this migration file was run
  (`php artisan migrate --path=…`), not the pending shared set. After: restaurants 171 → 26 ms,
  businesses 110 → 29 ms, full status 760 → 464 ms cold / 425 → 215 ms warm, query count
  unchanged at 78. `php artisan test --filter MiniApp` → 100 passed / 1,869 assertions.
- **`/prices/meta` was reading the whole quote history.** The home screen calls it next
  to the launcher status. `MarketPriceService::latestMap()` fetched every approved quote
  for the region (2,199 rows) and hydrated them, only to average the newest date and the
  date before it; the stats block also ran `max(recorded_on)` without a leading `status`
  index (~64 ms). Fixes: `latestMap()` now ranks dates per item
  (`dense_rank() … partition by item_id`) and fetches only the top two; migration
  `2027_05_06_000002_add_status_recorded_on_index_to_market_price_quotes_table` leads the
  quote index with `status`. Equivalence checked against the old path with reflection:
  identical keys and values for all 56 items. In-process `meta()` 566 → ~80–150 ms; the
  route's remaining time is XAMPP/PHP bootstrap, which fluctuates with the other test
  processes running on this machine. `php artisan test --filter MarketPrice` → 29 passed /
  307 assertions.
- **Shell ships uncompressed.** `public/.htaccess` has a `mod_deflate` block, but
  `C:\xampp\apache\conf\httpd.conf` leaves `LoadModule deflate_module` and
  `LoadModule filter_module` commented (lines 111/118), so the 3.7 MB `app.js` and 522 KB
  `styles.css` go out raw. That is a shared XAMPP config change and was reported, not made.
- Remaining duplication (1 query each): `Locations` and `Nearby` both resolve the device ping
  through `LocationResolver::forUser()`; harmless but a candidate for a request-scoped
  memo if the launcher is profiled again.

## Award evidence uploads enforce the mime allowlist (2026-11-23)

- **The gap.** Of the 22 upload sites, award evidence was the one without a type check.
  `AwardApplicationController::addDocument()` validated only `file|max`, and the filing path
  (`submit()` → `storeAll()` → `AwardApplicationService::store()`) skipped the size cap too.
  Every file went to the private disk and `evidence()` served it back `inline` with the
  browser-declared mime and `nosniff` — so an uploaded `.php`/`.html` was readable by whoever
  the route authorised, under a declared type of its own choosing.
- **The fix.** `UploadRules::evidence()` (images + documents, 8 MB) joins the TD-31 catalogue
  and `UploadValidator` gains the `evidence` kind; `AwardApplicationMedia::store()` asserts it
  before anything touches the disk, which covers both the filing and add-later routes in one
  place. The stored `mime` is now the sniffed `getMimeType()` rather than
  `getClientMimeType()`, so the value later used as `Content-Type` describes the bytes.
  `addDocument()` also stopped reading a non-existent `…applications.max_kb` config key and
  now uses the `evidence_max_kb` that config actually defines (it was silently falling back
  to 10 MB against a published 8 MB).
- **Serving.** Both readers — the member's `evidence()` and the admin console's
  `AdminAwardApplicationsController::document()` — keep `nosniff` and render inline only for
  images and PDFs; office files and zips download as attachments. Filenames go through
  `HeaderUtils::makeDisposition`, so a crafted original name cannot break the header.
  `php artisan test tests/Feature/AdminAwardsConsoleTest.php` → 18 passed / 103 assertions.
- **Tests.** `AwardApplicationApiTest` gains two cases: a `.png`-named PHP upload is refused
  before a row or file exists, and a zip evidence downloads as `attachment` with its sniffed
  type. `php artisan test --filter Award` → 107 passed / 977 assertions.
- **Same rule everywhere else.** `Suite\AttachmentService` already validated through
  `UploadValidator`, but recorded the browser's declared mime, which drove the UI badge; it
  now records the sniffed type with the declared one only as fallback. No other upload site
  serves unvalidated bytes: the remaining `inline` responses (invoice PDFs, taxi invoice
  PDFs) are generated documents, not uploads.

## Scheduled automation audit (2026-11-23)

- **`bookings:settle` could never run.** It is scheduled every ten minutes in
  `routes/console.php`, but `bootstrap/app.php` never registered
  `app/Modules/Bookings/Console/Commands`, so the command was absent from artisan and every
  scheduler tick would fail with "command not found". It was the only module on disk whose
  command directory was missing from `withCommands` (checked all 36 dirs against the list).
  Registered; `php artisan bookings:settle --limit=1` now completes and settles stays.
- **The suite's scheduled tasks had no runner.** `workflow:dispatch-scheduled-tasks` exists
  and `scheduled_tasks.next_run_at` is written by nothing else, but the command was in no
  schedule — so a due workspace task would wait forever. Now `everyMinute()->withoutOverlapping()`;
  due rows are caught up from their own `next_run_at`, so a poll never shifts a task's slot.
  Note for whoever adds the task-creation screen: the dispatcher runs the stored `command`
  through `Artisan::call`, so that screen must allowlist commands rather than accept free text.
- **`ledger:verify` was never run in production.** It asserts wallets net to zero, every
  transaction belongs to an entry group and every group balances — the invariants that make
  the ledger auditable — yet only `ledger:reconcile` was scheduled. Now daily at 03:10, after
  the 03:00 reconcile; a broken ledger exits non-zero, which is the alarm. Local run: `ok`.
- Not scheduled on purpose: `ledger:close` (operator picks the period), `business:split`
  (one-off database move), `dictionary:import` / `places:import-yangon` / `ybs:import-stops`
  (source imports), `mini-apps:discover` and `sim:*` (developer tools).
- Environment, unchanged: neither `php artisan schedule:work` nor a queue worker runs on this
  machine (`queue.default` is `sync`, so jobs execute inline). The schedule is correct on disk;
  nothing fires until a runner is started.

## Calls, realtime and video delivery (2026-11-24)

- **The call path is complete.** `CallController` covers start (direct + group, busy checks
  with row locks), accept, reject, signal, end and history; `CallExpiry` ends ringing calls
  past `ringing_timeout` (scheduled `calls:expire-stale` every minute). Signaling rides
  `CallSignal` on `private-user.{id}`; `routes/channels.php` lets a member authorise only
  their own `user.{id}` channel. `php artisan test tests/Feature/CallTest.php` → 19 passed /
  175 assertions (includes SDP line endings, targeted group signaling, idempotent end).
- **Realtime was configured but not running.** `broadcasting.default` is `reverb`, the app
  key equals `atutu.realtime.key`, and clients get it from `/api/app/config`. No process was
  listening on :8080, so calls, live chat and message push could not work on this machine.
  Started `php artisan reverb:start --host=127.0.0.1 --port=8080` (background, log at
  `storage/logs/reverb-dev.log`). Verified: Pusher-protocol handshake returns
  `pusher:connection_established`; `POST /api/broadcasting/auth` returns `auth` for the
  caller's own channel and **403** for another member's; a server-side
  `trigger('private-user.1', …)` through the PHP client is accepted. Bound to loopback on
  purpose — phones on the LAN need `--host=0.0.0.0` plus a firewall rule, and HTTPS for
  `getUserMedia` on any non-localhost origin.
- **No TURN is configured** (`ATUTU_CALL_TURN_URL` empty, STUN defaults only). Same-network
  or open-NAT peers connect; symmetric-NAT/mobile peers will not until a TURN URL and
  credentials are set — `/api/app/config` already ships them to the client when present.
- **Video files are seekable and authorised.** Shorts (`ShortController::media`) and Moments
  (`streamMedia`) return `BinaryFileResponse` with `Accept-Ranges`, re-checking visibility on
  every request; chat media goes out through the signed `storage.local` route (Range-capable,
  `no-store`, CSP sandbox). Live feeds are gated per viewer: the schedule list never carries a
  feed address, admin/harvest writes require `https://`, and the player only iframes https
  URLs (YouTube is rewritten to `youtube-nocookie`).

## Automation visibility and cron support (2026-11-24)

- **`cron_expression` was stored but never read.** The workflow dispatcher treated
  `frequency = cron` as daily, so a task saved as `*/15 * * * *` ran once a day. It now
  computes the next slot with `Cron\CronExpression` (shipped with the framework) in the
  task's own timezone, and a malformed expression falls back to the interval instead of
  stranding the task. Next slots are computed from **now**, not from the missed slot — a
  host that was off for days used to leave `next_run_at` in the past so the task replayed
  on every minute tick. Covered by `tests/Feature/WorkflowScheduledTaskTest.php` (3
  passed) for cron slots, missed-slot recovery and bad expressions.
- **The admin health page now lists the automation.** `AdminSystemController::health()`
  reads `Schedule::events()` and shows every registered command with its cron expression
  and next run (computed with the same parser), sorted by next run. Labels are the artisan
  command, not the PHP binary path. The page already showed the scheduler heartbeat; this
  is the "what is the heartbeat running" half. `AdminSystemTest` now asserts the section
  and a known command (`calls:expire-stale`) render.
- **Nearby truncation kept the wrong rows.** `/api/nearby` caps the bounding-box query at
  500 rows and filters exact distance in PHP; the query had no ordering, so in a dense
  township the cap could drop the closest shop. It now orders by proximity
  (`ABS(lat-?) + ABS(lng-?)`, portable) for distance sort and by rating/price/name for the
  other sorts before the cap, and reports `truncated` when the cap was hit. The 8 nearby
  tests still pass.

## Private file URLs were dead on the wire (2026-11-24)

- **Two served disks cannot share `/storage/{path}`.** `local` (private root) and
  `miniapps` (bundles) both enable `serve`, so both register `/storage/{path}`; Laravel
  keys matched routes by URI, the second registration replaced the first, and
  `storage.local` disappeared from the name table. Every
  `Storage::disk('local')->temporaryUrl()` then threw "Route [storage.local] not
  defined" — and every caller swallows it: chat attachments came back `null`, ebook
  previews logged a warning, digital `stream_url`/`download_url` were `null`
  (`DigitalProductTest::buyer gets signed stream url…` was failing on `can_stream`).
- **Fix:** the `miniapps` disk gets its own URL prefix
  (`APP_URL/mini-app-bundles`), so both signed routes stay registered
  (`Route::has('storage.local')` and `'storage.miniapps'` both true). Bundles are served
  from the new prefix; nothing else referenced the old one.
- **Verified end to end over HTTP:** a signed `local` URL answers
  `Range: bytes=100-199` with `206`, `Content-Range: bytes 100-199/2048`,
  `Accept-Ranges: bytes`, `nosniff` — downloads resume. A signed `miniapps` bundle URL
  answers `200` under `/Atutu/public/mini-app-bundles/…`. Temp probe files were removed.
  `DigitalProductTest` 5 passed, `MusicArtistTest`+`ChatTest` 20 passed.

## Realtime liveness and background polling (2026-11-24)

- **Half-open sockets now heal themselves.** The web client's `Realtime` class only
  reconnected after a `close` event, and a socket that survives a Wi-Fi/cellular switch
  stays `OPEN` in the browser while carrying nothing — calls and live events went silent
  until a manual reload. The heartbeat now remembers the last server frame and forces a
  close if none arrives for 70 s (Reverb answers every `pusher:ping` with `pusher:pong`,
  verified against the running server: `connection_established` → `pong`), a handshake
  that never finishes is closed after 15 s, and the `online` event does a clean
  disconnect/connect so the socket matches the network it was opened on.
- **Hidden tabs stop polling.** The chat fallback poll (every 12 s while the socket is
  down), the taxi driver dashboard poll and the delivery tracking poll now skip while
  `document.hidden`; the visibility handler already refreshes on return. The same handler
  now calls `resumeIncomingCall()`, because the call that rang while the tab was hidden
  would otherwise never be shown now that the poll pauses (taxi location pings already
  skipped hidden tabs).
- **Verification.** `node --check public/web/app.js` passes; Reverb `pusher:pong`
  handshake probed from Node against `ws://127.0.0.1:8080`. Reverb is running locally as
  a background dev process (`storage/logs/reverb-dev.log`), loopback-bound as before.

## Directory caches invalidate themselves (2026-11-24)

- **The Locations screen could not see admin edits.** `GET /api/areas` caches the whole
  township directory (`atutu.miniapps.areas.v2`, 300 s) including per-area place and
  restaurant counts. Only `ImportYangonPlaces` ever forgot it, so an area created, renamed,
  hidden or deleted in the admin console — and any listing activated, hidden, moved or
  soft-deleted — stayed wrong in the member Locations and Nearby screens for five minutes.
  The key now lives on `Area::CACHE_KEY`; `Area` saves/deletes and `Business`
  saves/deletes forget it, which covers the admin screens, vendor flows and the harvest
  publisher alike. Covered by
  `MiniAppsTest::test_the_area_directory_is_not_served_stale_after_a_listing_or_area_changes`.
- **Typed Shop category lists had the same defect.** `GET /api/shop/categories?type=music`
  caches under `…v2.music`, but every invalidation only forgot the base key, so the Music,
  Ebook and Physical tabs kept stale counts after an admin category change.
  `CatalogController::forgetCategories()` now drops the base key and all `Product::TYPES`
  variants; the 14 admin/vendor call sites use it. Covered by
  `BackendHardeningTest::test_type_filtered_category_lists_are_invalidated_with_the_base_cache`.
- **Locations itself checks out end to end.** `buildLocations` reads `/areas`, groups by
  city, sorts by distance/client counts, opens the area guide (`/businesses?area=…`), and
  the manifest's status line names the nearest active area within 25 km via
  `LocationResolver` + `GeoService`. Legal prices resolve through
  `atutu.legal.currency` = `ATUTU_PRICE_CURRENCY` (MMK), matching every other MMK module.
  Remaining duplication, unchanged: `Locations` and `Nearby` each resolve the device ping
  once through `LocationResolver::forUser()`.



- **The column.** `2027_05_07_000001_add_barcode_to_market_price_items` adds `barcode`
  varchar(14) nullable + unique after `image_url`, guarded by `Schema::hasColumn`. Additive
  only, so `check-destructive-migrations.php` reports nothing for it, and only that file was
  run (`php artisan migrate --path=…`). The stored form is the GTIN-14 zero-padded digit
  string, which is what makes the UPC-A `614141000012` and the EAN-13 `0614141000012` printed
  on one pack resolve to one row. MariaDB answers `WHERE barcode = '…'` with `Impossible WHERE
  noticed after reading const tables` — the unique index resolves the lookup at compile time.
- **The rule.** `App\Modules\MarketPrices\Support\ItemBarcode` strips spaces and dashes,
  accepts only 8, 12, 13 or 14 digits and verifies the mod-10 check digit; anything else is
  `null`. A mis-read is refused rather than matched loosely, because the next code over is
  usually a different real product and the member would be shown its price.
- **The scan.** `PriceScannerService::scan()` takes `barcode`, checks it before the photo and
  before any model, and resolves it through the master and `MarketPriceService::cardsFor()` —
  `engine: 'barcode'`, `confidence` 1.0, and every number still from the quote feed. Three
  misses say three different things: not a printable code, no catalogue row carries it, the
  item is hidden; each returns `results: []` with a reason and the featured suggestions.
  `PriceScanController` loosened `image`/`q` to `required_without_all` and deliberately does
  not digit-pattern the field, so a QR payload read by mistake is answered with the reason
  rather than a 422 on a camera screen.
- **The panel.** The items form gained a Barcode box. `validateItem` stores the canonical form,
  names the clashing item in the error message, and reads the field as *absent = leave alone,
  blank = clear*. The CSV import and export were left alone: `image_url` is not part of that
  round-trip either, and `updateOrCreate` without the key cannot wipe a stored code.
- **The client.** `startCodeScanner` now filters its requested formats through
  `BarcodeDetector.getSupportedFormats()` — an unsupported value throws at construction, which
  would read as a dead camera. The price-scan screen gained **Scan barcode** with
  `ean_13`/`ean_8`/`upc_a` (no `upc_e`: a camera reads its eight compressed digits exactly like
  a real EAN-8 and the server cannot tell them apart), posts `{barcode}` and renders the same
  priced card. Wallet and door screens keep their formats. Tag `?v=20261123-price-barcode-2`,
  `SHELL_CACHE = atutu-shell-v190`; served `app.js` compared byte-for-byte with disk.
- **Verified.** `php artisan test --filter 'PriceScan|MarketPrices|ItemBarcode|AdminMarketPriceBarcode|AdminPanelSmoke'`
  → 52 passed / 832 assertions (6 new unit, 6 new admin, 5 new scanner cases). `ApiDocsTest`
  → 5 passed with `/prices/scan` describing the new parameter.
- **Not verified.** No live camera pass: the local shell is served over http://, where
  `getUserMedia` is hidden, so the decode path is proven by the payload contract and the
  rendered card, not by a scan. Nothing in the dev catalogue carries a code yet —
  `market_price_items.barcode` is all NULL — so a demo needs an admin to type one first.
- **Shared-lane note.** `phpunit.mysql.xml` errors on every `RefreshDatabase` test with
  `Table 'webhook_deliveries' already exists` on the `business` connection of
  `atutu_business_test`; untouched tests fail identically, so this work was verified on the
  SQLite lane only. Not repaired here: dropping that database would destroy another
  session's tables.

## Public mutation attack surface re-verified (2026-11-25)

- **Method.** `route:list --json` was filtered for POST/PUT/PATCH/DELETE routes with no
  `Authenticate`, `signed`, or `can:` middleware. The first pass produced nothing usable because
  Laravel reports middleware by FQCN (`Illuminate\Auth\Middleware\Authenticate:sanctum`), not the
  `auth:sanctum` alias; the corrected matcher found 46 API paths (the `/api` and `/api/v1` mounts
  count twice) and 33 web paths, each reviewed at its handler.
- **API: nothing is open by accident.** The 46 public mutations are five intended families:
  OTP/Firebase sign-in (`otp-request` = 5/min per IP plus 3/15 min per identity, `otp-verify` =
  10/10 min per IP+identity); price quotes for stays/events/dining/cinema/tours/wellness (group
  `throttle:booking-search`, handler validates and computes only — `StayCatalogController::quote` is
  representative); device install/uninstall (validated payload, `throttle:api`); engagement counters
  for shorts/live/games (per user-or-IP limiters, ledger dedupes); and provider callbacks. Callback
  authentication is the payload itself: Wave verifies `hash_equals` over eleven signed fields and
  refuses to verify at all when the gateway is disabled or its secret is blank; the generic
  `/webhooks/{provider}` delegates to the same `verifyCallback` and settles idempotently under a row
  lock; the trade e-sign callback HMACs the raw body with a configured secret and 403s while unset.
  Existing tests already assert 401 on tampered Wave and generic-webhook signatures.
- **Suite portal writes** carry no token by design: the workspace slug plus the workspace's own
  public-door switch is the credential (`EnsureSuitePortal` 404s both for a missing shop and a closed
  door), writes are budgeted 15/hour per IP+workspace with a 20/minute IP burst, and Desk and CRM
  forms reject any request that fills the `company_website` honeypot. Help-article feedback is the
  one write without the honeypot; it only increments a counter and shares the same write budget.
- **Web: every non-admin mutation is behind a portal guard.** Merchant routes sit in
  `middleware('merchant')` → `EnsureUserIsMingalarparMerchant`, partner routes in
  `middleware('partner')` → `EnsureUserOwnsRestaurant`, and the only routes outside those guards are
  the login/OTP/password-reset doors, each throttled (`admin-login` 5/min, `merchant-login`,
  `partner-login`, `password-reset`). `PUT /storage/{path}` and `PUT /mini-app-bundles/{path}` come
  from Laravel's own `ReceiveFile`: an unsigned request gets 404 in production, 403 locally, and a
  valid one must also carry `?upload=1` plus a relative signature.
- **No changes were needed.** This slice is evidence, not a patch: the sweep found no unthrottled or
  unsigned public mutation, and nothing was loosened. The conditional-GET middleware was re-checked
  for the same reason: `CachePublicResponse` sends `Vary: Authorization, Accept-Language,
  X-Atutu-Country, X-Atutu-City` and downgrades a token-bearing response to `private`, so a
  personalised catalogue entry cannot be replayed from a shared cache.

## Mini-app delivery and browser push are documented (2026-11-25)

- **The gap.** `ApiDocsTest` was red on seven operations that had shipped without spec entries:
  `POST`/`DELETE /web-push/subscriptions` and the five mini-app delivery routes (`GET
  /mini-apps/releases`, `GET /mini-apps/{app}/release`, `GET /mini-apps/{app}/ui`, `POST
  /mini-apps/{app}/release/download`, `POST /mini-apps/{app}/installs`). The earlier note in this
  file called the web-push pair GET/DELETE; the routes are actually POST and DELETE.
- **What was written.** Each entry is taken from the handler, not invented: `releases` carries the
  `channel`/`host`/`installed` query contract and the note that nothing there is publicly
  cacheable; `{app}/ui` documents the 409 for a non-SDUI bundle and the manifest-only `link` rule;
  `release/download` documents that bytes are never at a stable path and a 503 means the bundle
  store could not sign; `installs` documents the `version`/`status` enum and the per-member row it
  rewrites. The browser-subscription pair documents the move-on-re-register rule and that a
  delete only touches the caller's own rows. A `ServiceUnavailable` response component was added
  because the download door already returns 503 and the spec had no name for it.
- **Verified.** `php artisan test tests/Feature/ApiDocsTest.php` → 5 passed / 20 assertions
  (previously 2 failed). The same run proves every operation has a unique `operationId` and that
  every `/api/v1` route method is now covered, so a future route added without a spec entry fails
  the suite again.

## Full-suite triage: one fixture defect, eight in-flight failures (2026-11-25)

- **Run.** `php artisan test` on the SQLite lane (`:memory:`, `phpunit.xml`): 9 failed, 5 skipped,
  2764 passed (30838 assertions) in 1382.64s.
- **Ours, fixed.** `JobCandidateProfileTest::test_resume_link_serves_the_private_file_from_the_local_disk`
  expected a PDF `Content-Type` from a file it uploaded, but
  `UploadedFile::fake()->create('cv.pdf', 12, 'application/pdf')` writes zero bytes, and the serve
  path takes its type from content sniffing (`FilesystemAdapter::response` → `mimeType($path)`),
  so the response was `application/x-empty`. The production path is correct — the fixture was not —
  so the test now uploads `createWithContent('cv.pdf', self::MINIMAL_PDF)` with a real minimal PDF
  body. `php artisan test tests/Feature/JobCandidateProfileTest.php` → 6 passed / 94 assertions.
- **Not ours, left untouched.** The other eight failures come from modules another session is
  editing in this worktree (their files are untracked or freshly modified), and nothing here was
  changed to appease them:
  - `AdminHarvestTest` ×3 — `Tests\Feature\HarvestTargets` class missing, the Overpass source now
    demands an https URL, and a rejected source is not deleted; Harvest is a new untracked module.
  - `AdminNavigationSpeedTest` ×1 — the `Console` navigation section is left without an owner after
    a nav regrouping by that session.
  - `Assistant\GuideDeskTest` ×1 (a locked article link resolves to null) and
    `Assistant\HelpCatalogIntegrityTest` ×1 (the create-invoice article points at an
    accounting/parties page that has no screen); Assistant is untracked.
  - `GoCockpitTest` ×1 (role list now includes `gig_poster`) and `IncomeUniverseTest` ×1 (eight
    opportunities, test expects seven) — both follow the same session's new Gigs feature.
  - These are in-progress code, not regressions from this slice; re-running after that work lands
    is the right check, and the failures are recorded here so the next run's diff is readable.

## Universal search reaches prices, bus lines and words (2026-11-25)

- **The gap.** The mini-app kernel already exposed dictionary words, market price entries and YBS
  routes as searchable entities through their manifests, but the one search box members actually
  use (`/api/v1/discover`) knew nothing about them: typing `banana` found shops and listings but
  never the price index, and `insein` found jobs but never the bus line that ends there.
- **Backend.** `DiscoveryService` gained three types — `price`, `bus_route`, `word` — and one group,
  `reference` ("Prices, routes & words"), so `group=reference` filters to exactly that shelf and
  `meta.catalog` drives the chip row without a client list. Each type reuses the owning module's
  scope: `MarketPriceItem::search`, `BusRoute::search` (JSON stop columns cast to text so the same
  term matches on MariaDB and SQLite), and `DictionaryEntry::search`. Price rows are rendered
  through `MarketPriceService::cardsFor`, so the amount in a search result is the published quote
  for the default region rather than a second price lookup that could disagree. Bus fares are
  returned in MMK.
- **Web.** `DISCOVER_TYPE_META` gained `price`/`word`/`bus_route` cards, and `openDiscoverItem`
  routes each to its real screen: `priceDetailView` by slug, and `dictionary-entry` /
  `bus-route` by id with **no** partial `initial` payload, so those screens fetch the full record
  (definition, neighbours, stops) instead of rendering a search hit as if it were the whole thing.
  Placeholder, idle copy and the discover subtitle now mention prices and bus lines.
- **Bug found on the way.** Every bus fare in the web shell was printed through
  `money(value, 'A')` — six call sites, and `'A'` is not in `CURRENCY_SYMBOLS`, so fares rendered
  as `300 A` instead of `Ks 300`. All six now use the default MMK formatter.
- **Verified.** New `tests/Feature/DiscoveryReferenceTest.php` — catalog contract, a real seeded
  price (`banana`), a created word and bus line, and the `reference` / `types` filters — 4 passed /
  27 assertions. `IncomeUniverseTest` discovery assertions moved from five catalog groups to six
  (both still pass). `ApiDocsTest` + `MarketPricesTest` → 29 passed / 296 assertions. The spec's
  `/discover` entry carries the new summary, group enum and description. Shell cache moved to
  `?v=20261125-discover-ref` / `atutu-shell-v202`.

## Workspace automation is visible to operators (2026-11-25)

- **The gap.** The admin health page listed only what the platform scheduler registers —
  `calls:expire-stale` and friends — but the workspace tasks that ticker exists to run
  (`scheduled_tasks`: app, cron/interval, `next_run_at`, `last_status`) never appeared, so a
  dispatcher firing on time said nothing about whether a tenant's nightly task had last succeeded.
- **What was added.** `AdminSystemController::workspaceAutomation()` reads the model's own
  connection (the table lives on the business schema) behind a `hasTable` guard, orders by next
  run, and passes id/name/app, workspace name, human schedule, next and last run, last status and
  the paused flag to the view. The health page gained a "Workspace scheduled tasks" panel with a
  status badge (green success / red failed / amber skipped / grey never), and an empty state that
  names the dispatcher instead of pretending no automation exists.
- **Verified.** `tests/Feature/AdminSystemTest.php` gained a test that seeds a workspace task with
  `last_status=failed` and asserts the row, workspace, schedule and outcome render — 4 passed /
  18 assertions for the class. No production behaviour outside the health page changed.

## Price catalogue pages quote only the rows they return (2026-11-25)

- **The cost.** `MarketPriceService::paginateItems` loaded every active item, then ran the
  two-date quote window (`latestMap`) over that whole set, sorted cards in PHP and sliced the page
  — so a 20-row page cost a quote aggregate over the entire catalogue. That is invisible at the
  seeded size and wrong as the index grows.
- **What changed.** The default (`featured`) and `name` orders depend only on catalogue columns,
  so they now sort the items first, cut the page, and resolve quotes for just that page's ids
  before building cards. `price_low`, `price_high`, `change` and `updated` stay on the
  full-candidate path because their ordering is quote-derived and cannot be ranked from a slice.
  Pagination output (`data`, `meta.total/page/limit/returned/has_more`) is unchanged.
- **Verified.** `MarketPricesTest` + `PriceScanTest` → 40 passed / 402 assertions. A new test
  asserts both orders return disjoint full pages with a stable total (and that `name` really is
  natural case-insensitive order), so the optimisation cannot silently drop or repeat rows.

## Request-time fan-outs write once, not once per recipient (2026-12-05)

- **The cost.** Four features notified inside the request that caused the event by looping
  `NotificationService::notify()` over a subscriber list — one insert, one unread count, one
  broadcast and one integration event each: `MarketPriceService::notifyAlerts` (every subscriber
  of an item, on every approved quote), `JobBoardService::notifyAlertSubscribers` (up to
  `atutu.jobs.alert_limit`, default **200**, on every published job),
  `JobCompanyService::notifyFollowers` (every follower who opted in, on the same publish) and
  `CinemaTicketingService`, twice over — `cancelShowtime` closing the whole waitlist and
  `notifyWaitlist` inviting up to 50 waiters when seats free up, both while a member waits on an
  order cancellation. Price alerts were worse than
  linear: they re-read **every approved quote ever recorded** for the item and region just to
  compare the two newest dates, a second unbounded copy of work `latestMap` already does with a
  two-date window.
- **What changed.** `notifyAlerts` now takes its aggregate from `latestMap()` — the catalogue's own
  windowed read — moves the "already notified / wrong direction / below threshold" guards into the
  alert query, delivers with `notifyMany()` and stamps the matched alerts in one `update()`. The
  three others collect their recipients and make the same single bulk call plus a single stamping;
  the cinema branch now matches the reschedule path in the same file, which already used
  `notifyMany`. Message text, alert caps, dedupe and the returned counts are unchanged, and the
  quote/refund loops stayed per-row because each one is a different amount.
- **The trade-off.** `notifyMany` is the platform's fan-out contract — inbox row, realtime banner
  only under `REALTIME_FANOUT_LIMIT`, webhook outbox — and it has never sent mail. These four paths
  therefore no longer post one SMTP conversation per subscriber when `ATUTU_NOTIFY_MAIL` is on;
  every other broadcast in the app (business broadcasts, admin broadcasts, Trade, Tours, Shop) has
  always behaved that way, and a per-subscriber mail loop inside a publish request is the failure
  being removed, not a feature being dropped.
- **Answered on the way.** Market Prices has no `Console` directory and `schedule:list` holds no
  `prices:*` entry — that is correct, not a gap: alerting is event-driven at
  `MarketPriceService.php:407/438/456` (report auto-approve, admin record, admin review), so there
  is nothing for a ticker to poll. Video needed no change either; `ShortMedia::response()` already
  returns a seekable `BinaryFileResponse`, which is why clips scrub.
- **Verified.** `MarketPricesTest` → 26 passed / 304 assertions, including a new test that publishes
  1000→1200 and asserts four watchers are reached by **one** `insert or ignore` statement, the
  down-trending and 25%-threshold members stay un-stamped, and a repeat quote adds no rows.
  Jobs filter (`Jobs*|Job*`) → 97 passed / 1281 assertions, incl. a cap test at
  `alert_limit=3` against five subscribers. `CinemaModuleTest` → 11 passed / 235 assertions, with a
  new test that `waiting`+`notified` close, `converted` is left alone and two rows land in one write.
  Pint passes on all seven files touched; PHP lint clean.

## Atutu Camera as a rail destination (2026-11-23)

- **The entry.** `nav.miniapps-rail` in `public/web/index.html` now opens with `#camera-entry`
  (graphite tint, new `camera` glyph) **before** `#miniapps-entry`. It is a destination of its own, not
  an app inside Mini apps: `openAtutuCamera()` puts a single `{name:'atutu-camera', stage:'camera'}`
  entry on the stack so the header cross ends the job, and a second tap on the lit icon closes the pane
  instead of stacking another copy. `updatePaneEntries()` lights it on `mini.stage === 'camera'`, and
  `'atutu-camera'` joined `MINI_NAV_PARAMLESS`, so a pasted `?mini=atutu-camera` opens the shutter.
- **The screen.** One preview, four mode chips — Price photo / Product code / Pay QR / Ticket — each
  feeding only its own symbologies, because the danger of one shared scanner is a product code posted
  to the wallet resolver as if it named a person. Price photo deliberately takes no `qr_code`; Pay QR
  takes QR only; Ticket mirrors the door screen's `qr_code`/`data_matrix`/`code_128`. One
  `startCodeScanner` is kept per mode (they share the one `<video>`), and `mini.cleanup = stopPreview`
  releases the camera on leaving, so the light never outlives the screen.
- **It reads, it does not act.** No mode finishes its job here: a decoded value is handed to the
  surface that already owns the confirm button. Three small params carry it — `wallet-scan` seeded with
  `payload` (recipient resolved, amount still typed by the member), `ticket-checkin` with `code` typed
  in and **Check in** left to the organiser, `price-scan` auto-running `code` or `q` once behind a
  `st.handed` flag. A captured frame travels as the blob itself through a one-slot
  `cameraShot` / `takeCameraShot(token)` holder: a blob cannot ride in `history.state`, and retaking it
  would pay the price reader for the same photo twice. No route, endpoint or migration was added.
- **Client tags.** `?v=20261123-atutu-camera` on `app.js` and `styles.css`, `SHELL_CACHE =
  atutu-shell-v191`; both served assets fetched under the new tags and compared byte-for-byte with disk.
- **Verified.** `node --check` clean; a wiring audit confirmed every mode field and glyph, the
  `#camera-entry` → `els.cameraEntry` → handler → `updatePaneEntries` → dispatch-case chain and the
  three hand-off reads. The embedded browser (0×0 viewport, no `BarcodeDetector`) shows the new button
  hydrated with its SVG and the right `title`/`aria-label` in the served shell.
- **Not verified.** No interactive pass of the screen: this browser holds no signed-in member session
  and `openAtutuCamera()` stops at `state.me`, so chips, preview, capture and the hand-offs were
  reviewed in code, not clicked. Nothing in the dev catalogue carries a barcode yet, so a price-by-code
  demo still needs one typed in admin first.

## Wallet QR gets a size and stays alive (2026-11-23)

- **The defect.** `qrCodeNode()` painted an `<svg>` with only a `viewBox`, so its size came entirely
  from CSS scoped to each host. `.mp-qr-card`, `.mp-coupon-qr`, `.cinema-pass-code` and
  `.ticket-pass-qr` all carry such a rule; the wallet Receive card does not, and it was the only one
  of the five surfaces that fell to the browser default — measured 150×150 once rasterised, i.e. 3.33
  px per module, a code only a forgiving scanner reads off another phone. The helper now sizes itself
  (`Math.max(4, Math.min(8, Math.floor(260 / total)))`), so every caller gets whole pixels per module:
  the 78-character pay link renders 225×225 across 45 modules at 5 px each. CSS still wins where a
  rule exists, so the four other screens did not move.
- **The expiry is inside the signature.** `WalletPayCodeService::issue()` bakes `expires_at` into the
  HMAC body (`config('atutu.wallet.pay_code_ttl')`, default 3600 s) and stores nothing, so a screen
  left open at a counter kept showing a code that had already died, and all it said was "QR expires …".
  `buildWalletReceive` now re-issues it: one 15 s poll renews 60 s before the deadline (10 % of the
  lifetime when the TTL is short), a `visibilitychange` catch-up covers a throttled background tab,
  `document.hidden` keeps a hidden screen quiet, an in-flight call is deduped, and a failed renew
  states itself instead of leaving a dead code on screen. `mini.cleanup` clears both timer and
  listener. **New QR** runs the same path — it used to rebuild the whole screen through `renderMini()`.
- **No backend change.** Routes, payload format, TTL config and response shapes are untouched; the
  signed code stays stateless, so a printed or static wallet QR is still impossible by design. The
  browser-independent scan path and the https deep link were both offered and declined this round.
- **Client tags.** `app.js?v=20261123-wallet-qr` in `index.html` and `SHELL_ASSETS`,
  `SHELL_CACHE = atutu-shell-v192`. Served bytes checked against disk: `localhost/Atutu` is
  byte-identical, while the `APP_URL` host `atutu.myanmanetwork.com` serves an **older deployment** of
  the same file (2,209,123 against 3,841,822 bytes) — live client verification must use the localhost path.
- **Verified.** `node --check` clean. `AtutuPayTest` + `WalletMiniAppTest` → 22 passed / 310
  assertions. Decode proof: the shipped `qrCodeNode` source was lifted verbatim out of `app.js`, fed a
  real 76-character `atutu://pay/` link issued through `WalletPayCodeService` in tinker, rasterised in
  Chromium, and an independent decoder (jsQR, installed outside the checkout) returned the payload
  exactly; the same raster matched the encoder matrix with 0 module mismatches, 0 non-uniform cells and
  a clean 4-module quiet zone. Live proof: signed in as `+959100000002` (Su Su), Wallet → Receive
  painted 225×225 / 45 modules / 5 px, and sampling **that screen's own** pixels and decoding them
  gave `atutu://pay/djE6MTQ6…`, which `POST /wallet/qr/resolve` as `+959100000001` (Aung Aung)
  accepted → Su Su, wallet `7187687669924517`, `is_self=false`. Shifting the page clock 59 min produced
  exactly two more `GET /wallet/pay-code` calls (poll and visibility), the pattern repainted, and the
  count stayed flat after that — no refresh loop.
- **Not verified.** No camera run and no screenshot: this browser has no `BarcodeDetector` and its
  viewport is 0×0, so geometry came from rasterised pixels rather than an image. Worth recording that
  the A/B **decoded fine before the fix too** — the complaint was never a mis-encoded code, only that
  the wallet screen gave the code no size of its own.
- **QA surface learned.** The embedded browser can hold a member session: `POST
  /api/v1/auth/otp/request` returns `debug_code` in `local` under the log SMS driver, and the issued
  token goes into `localStorage['atutu.token']`. A served page's CSP blocks `fetch()` to a helper port
  on localhost, so pull data out through `evaluate_script` rather than POSTing it somewhere.

## Atutu Camera feels like a camera, and is the only camera (2026-11-23)

- **Why this pass.** The shutter screen existed since the rail work the same day, but it opened onto
  an empty black frame with one **Start camera** button, forgot which job the member was doing, had no
  torch and no second lens, and every feature still carried its own private scanner. The brief was the
  screen, not the data: routes, endpoints and response shapes were left alone.
- **One decoder, two ways to read a frame.** `startCodeScanner()` is now the only camera code in the
  shell — the wallet screen and the door desk call it instead of holding their own loops. When
  `BarcodeDetector` exists it native-reads every 500 ms; when it does not (Firefox ships none, and
  Chromium's Linux build ships no EAN reader) a frame is read by hand every 900 ms through **jsQR
  1.4.0**, vendored at `public/web/vendor/jsqr/jsQR.min.js` (Apache-2.0, `LICENSE` beside it) and
  injected only when a frame actually has to be read, because it is 131 KB. Frames cap at 720 px
  (`QR_STILL_MAX_EDGE`) with `inversionAttempts: 'dontInvert'` — past that the member had moved the
  phone before the read landed. The still path is handed in as `readStill: codeStillReader(formats)`,
  which returns null for anything but QR: **a printed EAN has no client reader and never pretends to.**
- **Bars, then the name.** A product code with no native decoder is worth one look at the frame, so
  `POST /market-prices/scan` accepts `prefer: barcode` (enum, `PriceScanController`, documented in
  `docs/openapi.yaml`). That one call asks the model for the digits under the bars *and* the item name;
  the digits are accepted only through `ItemBarcode::normalize()` — printed length plus a mod-10 check
  digit that agrees — and price the member's card when the catalogue carries that code. A mis-read is
  refused, not approximated, and the name prices instead. One AI call, not two, and no number in the
  reply is ever read as money: the invariant the module was built on is untouched.
- **Feel.** The preview auto-starts only when `permissions.query({name:'camera'})` already says
  `granted` — no surprise shutter-light on opening a screen. The last job survives a reopen
  (`localStorage['atutu.camera.mode']`, device-local like the rail order), a read buzzes
  (`padedVibrate([26])`, after the stream is released) and the reticle flashes green for 320 ms before
  the hand-off, so a member in a noisy market stall knows the app heard them. Torch and flip appear
  only when `getCapabilities().torch` / a second `enumerateDevices()` entry report them, the front
  camera mirrors itself (`is-front`), and each mode keeps its own reticle (`data-shape="bar"` for the
  printed code, square otherwise).
- **The unknown-code guard.** Pay mode used to hand whatever it read to `wallet-scan`. `payCodeShape()`
  now decides out loud, mirroring `walletIsSignedPayload()` so the two cannot drift: a signed
  `atutu://pay` code, a 16-digit wallet number, a phone, a username go to the wallet; anything else
  stays on the camera as a card that **shows the scanned text** — a seller's other payment app, a wifi
  poster, a promo — with Copy, and a link offered as a link (`rel="noopener noreferrer nofollow"`,
  never opened on its own). No money can move from this screen: the pay form is still the wallet's.
- **One camera, everywhere.** Wallet "Scan QR" and "Scan a code instead" open `mode: 'pay'`, the Events
  hero split into "Scan a pass" (`mode: 'ticket'`) and "Door desk" (the organiser desk kept its entry),
  Market Prices opens `mode: 'price'` **with the region it was showing**, so a scan from the Yangon
  list does not answer with Mandalay prices. `navUrlOf()` now writes `mode`/`region` (and `NAV_KEYS`
  owns them) because a "scan my pass" link that opens whatever was scanned last is not a link; a mode
  change keeps the same path, so it *replaces* history rather than adding a step Back has to undo. The
  camera joins unified search (`ensureSearchApps()`, with Myanmar terms in `MINI_SERVICE_MYANMAR`) and
  the "Jump back in" row. **Client-side on purpose:** `/mini-apps` returns every active registry row, so
  a backend manifest would have made the camera a launcher tile and contradicted the rail decision —
  `rememberMiniApp()` therefore skips the `POST /mini-apps/{slug}/launch` for `app.local` and the row
  comes from this device's own history.
- **Client tags.** `app.js` and `styles.css` at `?v=20261123-camera-pass`, `SHELL_CACHE =
  atutu-shell-v194`, jsQR added to `SHELL_ASSETS`. No new route, no migration, no response-shape change.
- **Verified.** `node --check` clean. A 170-check wiring audit (declarations once, every mode field and
  glyph, symbology policy per mode, entry → dispatch → hand-off chain, class/icon existence in the CSS
  and `ICONS`, tag equality with `index.html`) reports clean. Server lane: `PriceScan|ItemBarcode|
  MarketPrice|Wallet|Ticket|EventTicketing|MiniApp|ApiDocs` → **271 passed / 3,616 assertions**, up from
  the 22-passed subset after adding three `prefer` tests (a photo whose own code prices its item, digits
  that do not add up priced by the item instead, a code the catalogue does not carry said out loud).
  Served bytes `cmp`-identical to disk over the Apache path for `index.html`, `sw.js`, `app.js`
  (3,866,244), `styles.css`, `vendor/jsqr/jsQR.min.js` — all served `max-age=31536000, immutable`, which
  is why the tag has to move with the content. Live, signed in as Su Su in the embedded browser: rail →
  camera renders four chips with Price photo active; chip taps rewrote the URL to `?mini=atutu-camera&mode=code`
  then `&mode=ticket` with `history.length` unchanged (replace, as the contract wants) and
  `atutu.camera.mode = ticket`; a `?mini=atutu-camera&mode=ticket` pasted link opened Ticket; **Start
  camera** against a denied permission said "Camera access was refused. Enter the code by hand instead.",
  kept the stage hidden and showed no torch or flip; a scanned wifi string stayed put and printed itself
  in the rejected card; a web link got the link wording with `rel="noopener noreferrer nofollow"` and no
  navigation; a wallet number handed off to `wallet-scan` with the code prefilled, the pay form still
  hidden, and the honest answer "You cannot send money to yourself."; Ticket mode pushed
  `ticket-checkin` with `code:"PASS-DEMO-0001"` and did not check anyone in; Market Prices pushed the
  camera as `home→prices→atutu-camera` with `&mode=price&region=yangon` and `history.length` +1, and
  Back returned to Market Prices with its URL; sidebar search found "Atutu Camera" for `ကင်မရာ`,
  `scan a ticket` and `camera`; the launcher's "Jump back in" row leads with the camera. Vendored-decoder
  proof in that same browser (which has no `BarcodeDetector`): an `atutu://pay/…` payload drawn through
  the shipped `qrcode.js` at the 720 px cap decoded back **exactly** via `jsQR(..., {inversionAttempts:
  'dontInvert'})` in 74 ms.
- **Not verified.** No live viewfinder. `permissions.query({name:'camera'})` is `denied` in this
  embedded browser, so `getUserMedia` never produced a track: the 500 ms native loop, the 900 ms
  still-frame loop against real video, `applyConstraints({advanced:[{torch}]})`, the rear-facing
  `ideal` constraint, `scanFrameBlob()` off a live frame, and the 320 ms lock beating a navigation are
  proven structurally and by the decode round-trip above, not by a camera run. The viewport is 0×0, so
  no layout was eyeballed either — geometry claims come from the DOM and computed classes. Worth
  recording: `?mini=prices` does not restore cold (`prices` is not in `MINI_NAV_PARAMLESS`), which is
  pre-existing and unchanged — the camera is simply the first *destination* screen that also carries a
  job in its URL. And `walletIsSignedPayload()` counts any string containing `t=` as signed, so
  `payCodeShape` calls a URL like `…/item=1` a code; that follows the resolver on purpose, because a
  guard that is stricter than the server would block a real payment.
- **QA surface learned.** `php artisan serve` on :8000 was gone mid-pass (another session), so all
  client verification ran through `http://localhost/Atutu/public/web/index.html`. The embedded browser
  was pinned to an old shell (`atutu-shell-v114`, `app.js?v=20261119-ybs-fare`) until `caches.delete()`
  + `registration.unregister()`; a stale-cache shell is what makes finished work look unfinished.
  `curl` on this box does not know `--no-store` — a failed request leaves the previous `/tmp` copy in
  place and `cmp` then "passes" a stale file, so use `-H 'Cache-Control: no-cache'` and delete first.

## Mini apps now tell each other things (2026-11-24)

- **The event bus was dead code.** `PlatformEventBus` could deliver a fact, and
  `MiniAppEventLog` could record a delivery, but no manifest declared a fact and no class
  implemented `PlatformEventSubscriber` — so cross-app reactions all ran in-process inside
  each module's own service. The declarable half now exists: `MiniAppModule::publishes()`
  (default `[]` in `AbstractMiniAppModule`, shipped in the manifest payload) and
  `ManifestRegistry::eventProblems()`, which refuses a fact published twice, a fact not
  namespaced to its own slug, and a malformed fact name. `graph()` / `subscriptions()` /
  `publishedFacts()` answer "who says what, who listens, and what is listened for but never
  said" — currently 5 facts published, 4 answered, registry problems empty.
- **Three publishers, at the moment the fact becomes true.** `TicketSalesService` emits
  `events.ticket.purchased` / `events.ticket.cancelled`, `StayBookingService` emits
  `stays.booking.confirmed` / `stays.booking.cancelled`, and `FulfillmentService::markPaid()`
  emits `shop.order.paid` — chosen because it is the single choke point both paid paths run
  through (`CheckoutService` wallet and gateway), and it carries no address: the mirrored
  payload keeps ids, money, `fulfillment_type` and vendor ids only.
- **Trip Alerts answers the booking facts.** Cinema, dining, hire, market and delivery
  already opened a trip alert when you booked them; an event ticket or a hotel stay did not,
  so the member had the journey and no reminder. `TripAlerts\Platform\TrackBookedTrips`
  subscribes to all four booking facts — `trackSource()` on purchase/confirmation,
  `cancelForSource()` on cancellation — and `trackSource()` is now public for exactly that
  reason. `CONTEXT_EVENT`/`CONTEXT_STAY` and `SOURCE_EVENT_TICKET_ORDER`/`SOURCE_STAY` were
  added to `TripAlert` vocabulary only; the columns are plain strings, so no migration.
  Replay-safe: `openBookingAlert()` matches an active alert per (user, source, audience) and
  refreshes its expiry instead of opening a second one.
- **Every fact also reaches partners.** `PlatformEventBus::dispatch()` mirrors each fact into
  `IntegrationEventBridge::event()`, which rides the existing `WebhookDispatcher` → transactional
  `Outbox` path, so with `ATUTU_OUTBOX=true` the statement lands in `outbox_events` atomically
  with the business write and the scheduled `outbox:relay` (every minute) drains it; with the
  flag off, behaviour is unchanged best-effort. The five `ATUTU_OUTBOX*` keys are now in
  `.env.example`. A fact nobody subscribes to is still relayed — `shop.order.paid` proves it:
  an outbox row, zero `mini_app_event_logs`.
- **Member-visible on the web shell.** `TRIP_ALERT_CONTEXTS` learned Events (icon `ticket`)
  and Stays (icon `bed`), and `tripAlertSourceView()` learned where each side should jump:
  `tickets-mine` for the attendee, `ticket-checkin` for the organizer scanning the door,
  `stays-mine` for a stay. Shell cache bumped `atutu-shell-v194` → `v195` (`public/web/sw.js:2`).
- **Evidence.** New `tests/Feature/PlatformEventWiringTest.php` → 7 passed / 75 assertions
  (graph parity, both audiences alerted on purchase, close on cancel, replay keeps one alert,
  outbox envelope, and every `TripAlert::CONTEXTS` value labelled in `app.js`).
  `TripAlertTest`, `EventTicketingTest`, `BookingsTest`, `MiniAppWiringTest`,
  `MiniAppManifestTest`, `MiniAppPlatformTest`, `MiniAppAccentTest`, `IntegrationEventsTest`,
  `OutboxRelayTest`, `ApiDocsTest` → 87 passed / 1547 assertions, exit 0. No new routes, so the
  OpenAPI contract is untouched. Shop batch (`ShopTest`, `ShopFulfillmentTest`,
  `ShopPostPurchaseTest`, `DigitalProductTest`, `RestaurantTest`, `VendorShopTest`,
  `BooksLibraryTest`) → 73 passed / 972 assertions, exit 0 — the `shop.order.paid` publish sits
  inside `markPaid()`, which every one of those paid orders runs through.
- **The client half is proved by contract, not by pixels.** The `app.js` guard asserts a label
  and a jump target exist for every context the server can send; rendering the Trip Alerts
  screen over a live booking needs an authenticated browser session, which this checkout does
  not have. Nothing here was committed: the working tree also carries other in-flight work.
- **Deliberately not wired.** No Rewards subscriber on `shop.order.paid` — `LoyaltyService::awardForOrder()`
  already runs in checkout, so a listener would double-award. No auto-created Delivery row from a
  paid order — `DeliveryService::create()` moves money and needs consent. Taxi, hire and delivery
  keep tracking their own trips in process; publishing those facts would move a working path, not
  close a gap.

## Mini apps are delivered, not compiled (2026-11-24)

- **Why.** Atutu is a super app that keeps growing, and every mini app added to the binary
  makes the download bigger for everyone. The spine now lets a module ship from this server —
  one compiled kernel, then `php artisan mini-app:release` per module, with no app build and no
  store review in between.
- **Three tiers, one kernel.** `native` stays compiled for the handful of modules that need
  camera, bluetooth or a long session; `sdui` is a JSON page spec the app renders with its own
  widgets; `web` is plain HTML/JS/CSS drawn in a sandboxed WebView. The tier lives on the
  manifest (`protected string $delivery`), so a module can move between them without the
  launcher knowing anything changed: `DictionaryManifest` → `sdui`, `WeatherManifest` → `web`.
- **The pipeline.** `app/Modules/MiniApps/Support/Bundle/` holds `BundleManifest` (the
  `atutu.json` at a bundle's root), `BundleValidator` (extension allow/block lists, per-file and
  total size, entry-and-links must exist, remote-asset warnings), `BundleStore` (zip per
  slug/channel/version on a private disk), `BundleSigner` (Ed25519 over the artifact bytes) and
  `ReleasePublisher` (refuses a bundle the app manifest cannot vouch for). Commands:
  `mini-app:keys`, `mini-app:release <slug> <dir> [--publish] [--rollout=10]`, `mini-app:releases`.
- **Per-member rollout.** `GET /api/v1/mini-apps/releases` is one round trip for the whole shelf:
  it takes `installed=slug:version,…` and answers with `state` = missing/installed/update, so
  "check for updates" costs nothing per tile. A release is withheld from a host older than
  `min_host_version` (`X-Host-Version`), from members outside the rollout bucket (`crc32` of
  slug|user|release, so it is stable per member), and from everyone but staff when the channel is
  not `stable`.
- **Bytes are never on a stable path.** `POST /api/v1/mini-apps/{app}/release/download` hands back
  a short-lived signed link (`config('atutu.platform.bundle_url_ttl')`, default 600 s) and the
  artifact is verified twice on the phone: the sha256 stops a truncated transfer, the signature
  stops a host that answered the link with other bytes. The verifying key ships inside the app
  (`AppConfig.bundleVerifyKeys`, default id `44138dd34c30`) and appears in no API response — a
  client that learned its trust anchor from the same API it downloads code from is redirected by
  whoever answers that API.
- **SDUI is served per screen, not per archive.** `GET /api/v1/mini-apps/{app}/ui?link=entry`
  reads the page file out of the zip and answers inline; the link key is resolved only through the
  manifest's own `links` table, so a caller cannot name a member of the archive. A `web` release
  answers 409 there — its files reference each other and must arrive whole.
- **The web runtime.** `lib/core/kernel/web/` assembles the page in Dart (entry HTML plus the
  stylesheets and scripts it names, inlined) and installs `window.Atutu` before any bundle script
  runs, so the bundle never has to decide what to do instead. `AtutuBridge` carries `request` and
  `notify` on the phone's own authenticated client: a token never enters the page, a non-`GET`
  needs the `network.write` capability, `notifications.send` needs the member's permission, and
  only `about:` navigation is allowed in the frame.
- **The launcher asks the kernel first.** `mini_apps_page.dart` now resolves a tile through
  `ModuleKernel` — live spec, then the installed bundle, then the last cached spec, then the
  compiled screen it already had. A first download is confirmed with its size before any bytes
  move, tiles carry a download/update/failed dot, and a module the server never offered opens
  exactly the page this binary shipped, which is how all 50 existing modules keep working.
- **A shipped spec bug, found by the runtime test.** `dictionary/pages/entry.json` bound its
  fields to `data…`, but `DictionaryController::show()` answers `{entry, related, neighbors}` with
  no envelope, so the entry page rendered empty bindings. Fixed in the source and republished
  (`sha256 2b1586f5…`); the Flutter fixture is byte-identical to the artifact now on disk, as are
  `pages/home.json`, `pages/entry.json` and `weather-bundle.zip`.
- **Evidence.** Backend: new `tests/Feature/MiniAppReleaseTest.php` → 13 passed / 73 assertions
  (real weather artifact offered with the fields the kernel reads, `installed=` → state,
  tampered artifact caught by `audit()`, undeclared capability never packed, draft/retired not
  offered, rollout 0 reaches staff only, host floor, channel guessing, signed expiring download
  link, 409 for a web bundle at `/ui`, `/ui` only answers published links, install report is one
  row per member+app, catalog requires a session). Its disk is the real `miniapps` driver rooted
  in a per-run folder, because `Storage::fake()` drops the `serve` flag that makes a local bundle
  link signed. Flutter: `test/kernel/` → 65 passed (bundle pipeline 19, installer 8, kernel 14,
  wiring 2, SDUI runtime 7, web bridge 15), and the whole suite is 264 passed with the existing
  module tests untouched.
- **Proved by contract, not by pixels.** No device was driven: what a real WebView does with the
  assembled page — channel availability, `about:srcdoc` navigation, the notification permission
  sheet — is asserted in Dart against the shipped bundle's bytes, not observed on glass. The
  second proof module is **weather**, not grabit: `grabit` has no manifest of its own (it is the
  client's compiled shell), so there was nothing for a bundle tier to describe.
- **Nothing here is committed.** `resources/mini-apps/{dictionary,weather,market-prices}` are the
  module sources, `storage/app/miniapps/releases/…` holds the artifacts, and `mini_app_releases`
  carries the rows; both working trees also hold other in-flight work.

### The release desk (2026-11-24)

- **Why.** Shipping a bundle above meant SSH plus `php artisan mini-app:release`, and the console
  had no view of the shelf at all — `AdminMiniAppsController` had no release action, and nothing in
  `resources/views` or `public/web` referenced `mini_app_releases`. An operator could not tell a
  draft from a live rollout, or a release whose key the app never pinned from one it trusts.
- **Where.** `AdminMiniAppReleaseController` (new file, the registry controller was already 1.5k
  lines) with `resources/views/admin/miniapps/releases.blade.php`, reached from a new **Releases**
  tab in Mini apps. Routes sit in the existing admin group: `admin.miniapps.releases`
  plus `publish` / `retire` / `rollout` / `channel` / `verify`, each mutating one wrapped in
  `dedupe`. No app rebuild — the kernel already reads these columns.
- **What a row answers.** Version, tier, entry page and link count, bytes, channel, rollout
  percent, host floor, signing key id, sha256 prefix, whether the artifact is still on disk,
  whether the pinned keys can verify it, installs per version with failures, and whether **this**
  operator's app would be offered it right now. Two states that only ever showed up as a member's
  complaint are now badges: `No manifest` (a published row nothing can open) and a
  `Downloadable, never packed` panel (a manifest declaring a remote tier with no bundle behind it).
- **The levers are the gates.** `Ship` runs `ReleasePublisher::audit()` first and refuses when the
  bytes, hash or signature no longer match, so a broken bundle cannot be greenlit from a checkbox;
  `Pull` retires without deleting the artifact, because a member who installed it keeps working.
  Changing `channel` moves only the audience — the link is signed from the stored `artifact_path`,
  which the tests assert stays put. Rollout is validated 0–100. Everything is written to
  `audit_logs` as `admin.mini_app_release_*`.
- **Host floor preview reads telemetry.** The "offered to you" column needs a build number, so the
  desk uses the newest `mini_app_installs.host_version` (`?host=` overrides) instead of assuming the
  newest release is reachable — a floor is exactly the case where that assumption is wrong.
- **Small addition to the pipeline.** `BundleSigner::trustedKeyIds()` exposes the key ids derived
  from `atutu.platform.release_verify_keys`, which is the server-side mirror of the ids compiled
  into the app; the desk compares a release's `signing_key_id` against that list.
- **Evidence.** `tests/Feature/AdminMiniAppReleaseDeskTest.php` → 13 passed / 63 assertions (desk
  lists kernel fields and install counts, unpinned key and missing artifact flagged, a compiled
  row listed without pretending it has bytes, ship gated on audit then blocked by tampering, pull
  closes the shelf for members while the file survives,
  rollout moves and rejects 150, channel switch keeps the signed download alive, verify both ways,
  members get 403 and guests the admin login, unshipped app listed as awaiting). Re-ran
  `MiniAppReleaseTest` (13), `AdminConsoleModulesTest` — extended with the desk rendering with zero
  releases — and `AdminPanelSmokeTest`: green. Pint PASS on every touched file.
- **Still on the CLI.** Packing is not a web upload: `mini-app:release <slug> <dir>` remains the
  way a bundle appears here, deliberately — the desk moves releases it can verify rather than
  accepting an upload it would have to re-validate from scratch. There is no bulk rollout, and a
  double-clicked `Ship` collapses to one request via `dedupe`, which is why the tests issue one
  action per request.

## GrabIT moves bytes on the server (2026-11-24)

- **What was missing.** `app/Modules/GrabIT` had resolvers, models and a config file, but nothing
  that could hold a file: no engine, no member endpoints, no tile, no settings group, no console
  entry. A paste could be read and nothing could be saved, which meant the module existed only as a
  schema. It is now 36 files: `GrabEngine` (claim, stream to a part file, heartbeat, resume, finish,
  park, sweep), seven controllers behind one gate, `GrabItManifest`, the admin group, two commands.
- **The engine is time- and byte-bounded, not infinite.** `grabit:pump` runs every minute
  (`--limit=2`, `withoutOverlapping(5)`) and each download is capped by `grabit.limits.pump_seconds`
  and `pump_bytes`, so a tick cannot overrun itself and a 400 MB file arrives over several passes
  from the offset the last one heartbeated. `grabit:sweep` runs hourly at :35 and is the only thing
  that deletes: expired copies, part files no row points at, rows whose heartbeat went quiet, and
  pastes that never finished resolving. Claiming is one guarded `UPDATE`, so two workers cannot write
  one file.
- **The member API is 18 authenticated ops plus one public door.** `/api/v1/grabit/{meta,search,prefs,links,grabs}`
  and their actions, all inside the existing `auth:sanctum` + `token.ability:mobile` group and behind
  a new `EnsureGrabitEnabled` gate that answers 404 rather than 403 when the platform is switched off,
  so a disabled module is indistinguishable from an absent one. `GET /api/v1/grabit/thumb/{token}` is
  the only route outside auth, deliberately: an `<img>` tag cannot carry a bearer token, and the
  32-hex token is scoped to one link's frame. Named limiters `grabit-reads`, `grabit-search`,
  `grabit-thumbs` keep a queue-poller from costing searches.
- **A non-ranging host used to loop forever.** `plan()` always writes a bounded `end` when the size is
  known, so `pull()` always asked for a Range; a CDN that answers 200-with-the-whole-file triggered
  `giveUpRanges`, `restart` reset the row to zero bytes, and the next pass repeated it without ever
  finishing or failing. Now a Range is only requested from a host known or assumed to honour one, an
  offset is only carried across on such a host, and `Probe::rangeAnswer()` is tri-state (yes / no /
  nobody has asked yet) because a cache cannot tell a stored `false` from a miss.
- **`meta` was double-encoded, so the resolve facts were unreadable.** `ResolvedLink::linkColumns()`
  and `grabColumns()` returned `json_encode([...])` for a column both models cast to `array`; Eloquent
  then encoded the string again, `is_array($model->meta)` was never true, and a member lost the quality
  ladder on the card and the re-resolve address on the job. Both now return arrays and let the cast own
  the encoding. Caught by writing the test, not by running it.
- **Preferences are wishes.** `GrabitPref` clamps twice: the request validator refuses a `slices` value
  above `grabit.parallel.max_slices`, and the payload reports `concurrentAllowed()` / `slicesAllowed()`
  against `grabit.quota.active_jobs`, so the screen is shown the number that will actually be used. The
  platform caps in `config/grabit.php` are never a column a member can widen.
- **Evidence.** New `tests/Feature/GrabitTest.php` → 27 passed / 264 assertions, with
  `tests/Support/FakeGrabSource.php` and `FakeGrabByteStream.php` answering out of memory: SSRF wall
  (loopback, metadata address, operator-blocked host), tenancy (every door 404s for another member),
  quota, cancel/retry semantics, a byte-budget pass that resumes at exactly `bytes=262144-`, a host
  that ignores Range and is remembered, park-then-fail on 429, retention clock, per-member fairness in
  one pass, and the sweep tally. `2027_05_11_000001_create_grabit_tables` was applied to the dev
  `atutu` database (it was the only pending migration) and both commands smoke-ran green with
  `--json`; `route:list --path=grabit` shows all 18 ops on `/api` and `/api/v1` plus the admin desk.
  `docs/openapi.yaml` gained 13 GrabIT path items and `ApiDocsTest` reports no GrabIT gap.
- **Not verified.** No real host was contacted: every byte in the suite comes from a double, so the
  curl layer, the YouTube/TikTok/Facebook/X ladders and the proxy path are proven by shape, not by a
  download. GrabIT is a NATIVE (Flutter) tier module, so there is no web shell screen for it. The
  MySQL lane remains unusable for `RefreshDatabase` here for the shared reason recorded above, so this
  work is SQLite-lane verified against a MySQL-applied schema.
- **Open, and deliberately untouched.** `config/grabit.php` still ships `youtube_api_key` defaulting to
  the Android client key literal that the open-source extractors carry; it is env-overridable
  (`ATUTU_GRABIT_YOUTUBE_KEY`) but should not be committed as a working default. The six-route
  `ApiDocsTest` gap this note used to record is closed (see the 2026-11-25 docs section): the
  undelivered paths were `web-push/subscriptions` POST and DELETE plus the five mini-app delivery
  routes.

## Trade expo: visitor floor page and organiser desk (2026-12-18)

- **Why it exists.** The China-Myanmar Trade Expo 2026 runs at Naypyidaw People's Square with
  real crowds, and the question was whether to build it as an Event mini app or another way. The
  answer is both surfaces over one data set, because the two audiences are not the same device:
  a walk-in has two bars of signal, no intent to install anything, and a printed QR — so they get
  the hosted page `GET /expo/{slug}` (`resources/views/expo/public.blade.php`, `?b=CODE` sends a
  stand's signage straight to that booth). The dozen people who have a reason to be on the floor
  after closing get the downloadable `expo` bundle (web tier, screens `home`, `pulse`, `floor`,
  `notice`, `gate`).
- **The clock is the venue's, and that is the whole design.** The application runs on UTC while
  `expo_events` stores naive wall-clock datetimes plus a `timezone` column, re-read through
  `ExpoEvent::wall()` / `localNow()`. A notice published at 09:30 Yangon is stamped 09:30 because
  the visibility check compares venue time — storing server UTC would hide a morning notice for
  hours — and `expo_visits.visit_date` / `visit_hour` bucket traffic by the hall's own hour, so a
  14:00 peak on the board means half past two at the gate. `ExpoVisit::record()` takes the zone
  per event rather than reading `config('app.timezone')`.
- **A date cast is not a date comparison.** `visit_date` carries a `date` cast, so the stored text
  can hold a zero time; `where('visit_date', 'Y-m-d')` matches on MySQL's DATE affinity and
  returns a silent zero on SQLite. Every read now goes through `ExpoVisit::scopeOnDate()`
  (`whereDate`), except `ExpoDesk::grouped()`, which is a raw `DB::table('expo_visits')` builder
  where the scope does not exist. This was found by a green-looking zero on the live board, not by
  a failing assertion.
- **Two write doors are checked apart.** `ExpoDesk::manageable()` is the organiser, a platform
  admin, or an active `expo_staff` row in `owner`/`manager`; `mayScan()` accepts any active staff
  row. So a scanner can count a stand at the gate and cannot move its status or publish a notice,
  and an inactive staff row closes the desk entirely. `authorised()` returns 404 for an unknown
  fair and 403 for someone who does not run it; a booth outside the fair's own URL space is 404,
  not 403, so the route cannot probe other fairs.
- **Internal fields never ride the public payload.** `staff_note` and `rent_amount` are served
  only by the uncached, staff-only `GET /expo/desk/{slug}/floor`. The visitor plan is
  `cache.public:120` and omits them, and the test asserts the leak guard on the note *text*, not
  just the key.
- **The board has to look alive before the doors.** `ExpoDesk::hourly()` fills every hour between
  `daily_open_time` and now with a zero bar (a chart that skips quiet hours reads busier than the
  day was), shows the whole window when nobody has arrived yet, and merges any hour that actually
  has rows — so a 06:10 load-in scan is visible instead of vanishing.
- **Registration, not just code.** A new mini app is a manifest, a palette accent, a launcher tile
  and four web-shell tables. `MiniAppPalette::COLORS['expo'] = '#C8102E'`, and `public/web/app.js`
  gained `expo` in `MODULE_PALETTE`, `MINI_SERVICE_MYANMAR` and the `business` group of
  `MINI_HOME_INTENTS`; `MiniAppManifestTest` carries the tile row (position 50) and the registry
  counts moved 56 → 57 in it and in `MiniAppPlatformTest`. `mini-apps:discover --sync` reports
  "The launcher registry matches the manifests."
- **Evidence.** New `tests/Feature/Expo/ExpoDeskTest.php` → 16 passed / 63 assertions, all of it
  about who may write and about the venue clock: outsider blocked, scanner may gate but not patch
  or publish, organiser reads as owner, admin sees an unassigned fair, inactive staff locked out,
  staff note absent from the public payload, 422 on a status that does not exist, 404 on a foreign
  booth, a notice landing at `2026-12-18 09:30:00` from a 03:00 UTC request, a draft staying off
  the visitor page, a gate scan counted in venue hour 10, pre-doors board spanning 09–18, a
  load-in hour 6 still reaching the board, `filled_pct` at 50 with one closed booth excluded, and
  an exhibitor name surfacing as the booth label. `2027_05_16_000001_create_expo_module_tables` is
  **Ran** on the local MariaDB `atutu` database, and `ExpoSeeder` has been run against it. Live
  probes over Apache: `/Atutu/api/v1/expo/myanmar-china-trade-expo-2026` → 200, `/expo/desk` and
  `/expo/desk/{slug}/pulse` → 401 unauthenticated. Bundle `expo 1.0.1` (web, internal, published,
  audit ok, sha256 `3a474b4e6e…5957a97`, key `44138dd34c30`) was re-compared file-by-file against
  `resources/mini-apps/expo/` and matches; 1.0.0 is retired. Regression lane: ExpoDesk + MiniApp
  Manifest/Wiring/Accent/Apps/Platform/Releases/Status/Recent/UsefulStatus + ApiSurfaceContract +
  ApiDocs → 119 passed / 3279 assertions.
- **Not verified.** The bundle's visual result was checked structurally only — DOM shape and the
  applied stylesheet — because the in-app browser refused a screenshot surface
  (`NATIVE_BROWSER_VIEWPORT_UNAVAILABLE`, `visible=false`); nobody has seen these screens rendered.
  The desk was exercised against the live local API through a throwaway `window.Atutu` stub, which
  proves the HTTP contract and the page logic but not the real Flutter bridge: STATE.md's prose
  says a non-GET needs the `network.write` capability client-side, and no such capability exists
  anywhere in this repository to provide it, so every desk write still has to be confirmed on a
  device. The MySQL lane remains unusable for `RefreshDatabase` here for the shared reason recorded
  above, so the suite is SQLite-lane verified against a MySQL-applied schema.
- **Open, and it needs the organiser's own inputs.** The seeder encodes only what the fair itself
  published, so what is missing is real data, not code: the exhibitor list with stand allocation,
  floor-plan images and the hall layout, confirmed doors hours and entry policy (09:00–18:00 is an
  assumption), organiser contacts, and whether entries should hang off a `ticket_event_id`. There
  is no CSV import for that list yet (precedent to follow:
  `app/Modules/Crm/Services/LeadImportExportService.php`), no organiser admin/analytics surface,
  and no per-booth QR/print sheet — `composer.json` carries no QR encoder, so signage needs either
  a vendored local encoder or externally generated codes pointing at `/Atutu/expo/{slug}?b=CODE`.
  None of this work is committed; the Expo files are still untracked.

## Calls know when the media never left the building (2026-12-18)

- **What was asked and what was built.** "Same network means a Wi-Fi call" was
  scoped to *detect and label*, not to fix: `calls` gained `media_path`,
  `path_source` and `path_probe` (`2027_05_17_000001_add_call_media_path`,
  **Ran** on the local MariaDB), `app/Modules/Calls/Support/CallPath.php`
  derives the label, `CallResource` and every `call.*` broadcast now carry
  `media_path` / `path_source` / `over_wifi` / `is_wifi_call`, the PWA shows a
  pill in the call overlay, and `docs/calls-media-path.md` is the contract a
  Flutter client follows. Nothing changed about how a call connects and nothing
  is billed — calls were and remain unbilled, so a local path saves the platform
  no money; the label only describes a call that already happened.
- **Four sources of evidence, ranked, because each one lies differently.** Host
  candidates parsed out of the SDP and each ICE candidate (`candidates`) prove a
  real interface address; the egress address of a participant's own requests
  (`egress`) proves one router; the callee's last known address from
  `personal_access_tokens.ip_address`, else `devices.ip_address` within 15
  minutes (`device`), places a callee *before they touch the call*; and only the
  client itself, via `network_type` and the `getStats()` selected pair (`stats`),
  can see the radio or a TURN relay. Precedence in `CallPath::derive()`: a relay
  pair beats every earlier local read (TURN is only used when the direct route
  failed), then one shared /24 or /64, then one shared egress, then two *distinct
  live* egresses.
- **A stale address may match but never separates.** Step 4 requires both
  addresses to have arrived on this call, because "where that phone was last
  seen" is too weak an authority to declare a finished call remote. This is why
  the token-derived case can yield `same_nat`/`device` and only a real live
  request can flip it — `test_the_callee_is_placed_from_the_last_address_the_platform_saw`
  pins exactly that transition.
- **The privacy shape is a digest of a segment, not an address.**
  `path_probe` stores `hash_hmac('sha256', $value, config('app.key'))` of a /24
  (`v4:192.168.4`) or the first 8 bytes of a /64, plus a digest of a public
  egress — enough to test equality between two peers, nothing else. No host
  part, no port, no client-sent IP is persisted, and a peer never receives
  another phone's report: the new `type: "path"` signal is read by the server and
  deliberately not relayed (asserted with `Event::assertNotDispatched`). That
  dedicated signal type also avoided the alternative, which was to loosen
  `SignalCallRequest`'s "candidate is required when type is ice" rule.
- **What a browser is allowed to hide, and what the label says then.** Chrome
  answers with mDNS `*.local` stubs, so a candidate line simply fails to parse
  and contributes nothing rather than a guess; `169.254/16`, loopback and
  `fe80::/10` are ignored outright, so two link-local candidates still yield
  `same_nat` from the shared egress and never a fabricated `lan`. `100.64.0.0/10`
  counts as local because a CGNAT or VPN overlay behaves like a LAN for media.
  `over_wifi` is separate from the path and tri-state: `null` when nobody
  claimed anything — the normal Chrome case, where `navigator.connection.type`
  is `unknown` — `false` if *any* peer said cellular, and `unknown` and an
  absent field both mean "no claim" and are never stored. `is_wifi_call` is
  `(lan | same_nat) && over_wifi !== false`.
- **Web-shell wiring, and the cache it had to clear.** `public/web/app.js` sends
  `network_type` on start and accept, calls `reportCallPath()` once per peer when
  `onconnectionstatechange` reaches `connected` (with `CALL_PAIRS` normalising
  Firefox's `server-reflexive`/`peer-reflexive` spellings), and re-reads the
  badge from `session.call` on each merge so a `path` signal updates the overlay
  without another round trip. Because the shell is precached, `sw.js` moved to
  `atutu-shell-v203` and `styles.css`/`app.js` to `?v=20261218-callpath` — the
  `app.js` entry had been pinned to `20261125-osm`/`discover-ref`, so it disagreed
  with `index.html` and a fix would not have shipped.
- **No write amplification.** `CallPath::observe()` returns before saving when
  neither the derived path nor the probe changed, so the ICE flood a call
  generates costs one write per actual change rather than one per signal.
- **Group calls have no callee, and the admin table assumed one.** Live
  `GET /admin/calls` threw `UrlGenerationException: Missing required parameter for
  [Route: admin.users.show]` from `admin/calls/partials/table.blade.php:47` — call 40
  on this box is a 2026-11-21 group call, and `2026_11_04_000009_add_group_calls` made
  `callee_id` nullable, so `route('admin.users.show', null)` rendered the cell. The
  detail page already guarded this; the table did not, because `AdminPanelSmokeTest`
  hit `admin.calls.index` against an empty `calls` table and an empty `@forelse` never
  reaches the cell. Now a null callee renders a `group` badge, `show.blade.php` says
  "Group call" instead of "Deleted member" for a group row (a missing callee is the
  normal case here, not a deleted account — the FK is `cascadeOnDelete`, so a callee
  row cannot outlive its user), and the reports label reads `Group calls` rather than
  `Deleted member #` for the null group of `topCallees`. `AdminPanelSmokeTest` seeds a
  direct call **and** a group call with a `call_participants` roster, so every admin
  calls page now renders a null-callee row: reverting the view makes that test fail at
  the per-page 200 assertion, and with the fix it is 3 passed / 400 assertions.
  Verified against the live row too — the partial renders 2,967 bytes for call 40.
- **Evidence.** `tests/Feature/CallPathTest.php` (new) → **11 passed / 111
  assertions**; `CallPathTest + CallTest` → **30 passed / 287 assertions**;
  `ApiDocsTest` → 8 passed / 24 assertions; the three files as one lane → **38
  passed / 311 assertions** in 194s, so the pre-existing call tests and the
  contract gate still pass with the label wired in. `vendor/bin/pint --test
  app/Modules/Calls tests/Feature/CallPathTest.php` → PASS, 16 files, although
  those paths are still outside the list `.github/workflows/ci.yml` enforces, so
  only this local run holds them there. Live MariaDB proof through `tinker`:
  `lan`/`candidates` with `is_wifi_call: true` and two probe peers, then a relay
  report flipping it to `remote`/`stats`, then the row restored to
  `NULL, NULL, NULL`. Live Apache probe over the real socket:
  `GET /Atutu/api/v1/calls` → 200 across 18 calls, each rendering
  `media_path: "unknown"`, `path_source: null`, `over_wifi: null`,
  `is_wifi_call: false` — the honest answer for calls that ended before this
  existed. `docs/openapi.yaml` gained the `network_type` fields, `path` in the
  signal type enum, and a named `Call` schema (now the response type for
  `/calls`, `/calls/history`, `/calls/{call}`, accept, reject and end).
- **Not verified.** The badge in a real browser: this workspace cannot grant
  `getUserMedia`, so the overlay was checked by `node --check`, by the served
  HTML carrying `#call-path`, and by the API contract — never by sight. Any
  Flutter-side reporting, which lives outside this repository (`lib/` is not
  here) and is specified rather than implemented. And `ATUTU_CALL_TURN_URL` is
  still empty, so a mobile-data ↔ office-Wi-Fi call still never reaches media at
  all; it ends as `unknown`, not `remote`, because nothing was ever observed —
  the label must not be read as the fix for that. The MySQL lane remains
  unusable for `RefreshDatabase` here for the reason recorded above.
- **Commit state, because it is split.** `28c7b0d` and `23d2356` — snapshots taken
  by another session while this work was still in progress — already carry the
  migration, `CallPath.php`, the `Call` model helpers and `CallResource`. The
  `path` signal type (`SignalCallRequest`, the non-relayed branch in
  `CallController::signal`), the OpenAPI `Call` schema, the whole web-shell badge
  and both documents are still uncommitted, and `docs/calls-media-path.md` and
  `tests/Feature/CallPathTest.php` are still untracked. Committed ≠ complete here.

## Icon-only controls still say what they do (2026-12-18)

- **What was asked**: every `+`-style control to show an icon and no words, across
  the web shell, the Flutter app and the admin console, for four classes —
  add/create buttons, toolbar and desk-header actions, bottom nav / sidebar items,
  suggestion and search rows.
- **The web-shell convention** is `.is-icon-only` in `public/web/styles.css`. The
  caption leaves the layout but not the element: the button keeps `title` and
  `aria-label`, and every glyph sized in `em` is restated in pixels, because
  `.svg-icon svg { width: 1em }` would otherwise shrink to nothing under a zero
  font size. The per-variant rules repeat `font-size: 0` on purpose — `.btn`,
  `.chip-btn`, `.link-btn`, `.desk-nav-item` and `.recent-app` each name a font
  size further down the file, and a one-class-versus-one-class tie is broken by
  source order, not by intent.
- **What converted**: 41 add/create controls (`New deposit`, `Add a line`,
  `Post a job`, `Create crew`, `Save place`, `New`, …), the three `Filters`
  desk buttons, the recent-apps rail chip and the search-history `Clear`
  control. The 41 were rewritten by a bracket-balanced walk over the hyperscript
  calls rather than a regex, so the attribute block, the trailing comma and the
  nested `miniGo({...})` objects all survive intact.
- **What refused to convert, and why**: the same walk reported 729 other
  icon+text pairs and left every one of them alone — `Confirm booking`,
  `Copy link`, `Submit rating` are buttons whose words are their meaning. It also
  skipped the fee-bearing labels (`Post request — ${hireMoney(fee)}`,
  `Top up wallet`), because an icon cannot state a price.
- **Flutter**: 26 `FloatingActionButton.extended` became plain icon FABs carrying
  `tooltip: <the old label>`, and all 10 `NavigationBar`s gained
  `labelBehavior: NavigationDestinationLabelBehavior.alwaysHide`. The hiding is
  checked against the SDK rather than assumed:
  `_NavigationBarDestinationSemantics` builds its `message` from
  `widget.tooltip ?? widget.label` independently of `labelBehavior`, so a
  screen reader still names a destination whose caption is gone.
- **Admin console deliberately untouched.** Its 221 `New`/`Create`/`Add` buttons
  carry no icon at all (`grep` over `resources/views/admin` finds no icon+text
  button), so "icon instead of icon and text" there would mean inventing glyphs
  and deleting the only label an operations console has. The one real icon+text
  pair is the sidebar `.nav-link`; turning that into a rail also drags the brand
  block, the ⌘K search affordance and the footer identity with it, which is a
  layout change rather than a caption change. Offered, not applied.
- **Suggestion and search rows** kept their terms. A recent-search chip rendered
  as a clock with no word is not a suggestion, so only the controls *around*
  those rows went icon-only.
- **Evidence.** `node --check` clean on `app.js` and `sw.js`. In the in-app
  browser, logged in as the demo admin with a minted token, the wallet's deposit
  desk renders `New deposit` as a 42×42 button with computed `font-size: 0`, an
  18×18 glyph and both `title` and `aria-label` present, and the served script is
  `app.js?v=20261218-icononly`. Synthetic measurement of each variant:
  `.btn` 46×46, `.chip-btn` 44×36, `.link-btn` 32×32, `.desk-btn` 38×38,
  `.desk-debt-new` 38×32, `.recent-app` 46×34 — against 87×60 for the same button
  with its words. `flutter analyze` reports zero findings in any file this pass
  touched; `flutter test test/kernel` → **95 passed**.
- **Cache**: `SHELL_CACHE` → `atutu-shell-v204` and the asset query is
  `?v=20261218-icononly` in both `index.html` and `sw.js`, so a device picks this
  up on the next load instead of serving the labelled shell from cache.
- **Not verified.** No screenshot of a converted desk (a background tab cannot be
  captured), so the check is measured geometry plus a live DOM read. One
  `FloatingActionButton.extended` in `restaurant_manage_page.dart` was skipped
  because its label is a multi-line `l10n.t(` call. Nothing was rendered on a
  phone, so the hidden nav labels are unproven on a device — same caveat as the
  LAN build.
- **A mistake worth recording.** To undo one bad `sed` I ran
  `git checkout public/web/app.js`, which discarded 82 lines of uncommitted work
  in that file — the call-path badge and another session's edits. Recovery came
  from a scratch copy taken minutes earlier. A scripted edit is undone from its
  own backup, never from the index. Separately, `public/web/app.js.candidate`, a
  scratch output of mine, reached HEAD through another session's snapshot commit;
  it is deleted in the working tree.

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
