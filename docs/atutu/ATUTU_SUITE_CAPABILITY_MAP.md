# ATUTU_SUITE_CAPABILITY_MAP

**Analysed:** 2026-11-19
**Reference:** the Zoho product catalogue ([cleaned data](../integration/zoho-product-catalog.md),
[readable listing](../integration/zoho-product-catalog.md#catalogue))
**Target:** `app/Modules/Suite` — the business workspace being built now
**Rule:** a capability is only "covered" when Atutu has code, persistence and a route for it.
A module directory is not coverage.

---

## 1. Why this catalogue is the right yardstick

`SuiteApps::APPS` declares four suite applications:

| Suite app | Owning module | API prefix | Zoho equivalent |
| --- | --- | --- | --- |
| Books | `Accounting` | `suite/accounting` | **Zoho Books** + Invoice + Inventory |
| CRM | `Crm` | `suite/crm` | **Zoho CRM** / **Bigin** |
| Desk | `Desk` | `suite/desk` | **Zoho Desk** |
| Support | `HelpCenter` | `suite/help-center` | **Zoho Learn** + Sites |

That is Zoho's core four, under Zoho's own names. The listing is therefore not a competitor survey
— it is the closest thing to a published specification for what Atutu is assembling, and it is used
here to set the capability bar and to say where Atutu should deliberately stop.

All four owning modules now exist — `App\Modules\Accounting`, `Crm`, `Desk` and `HelpCenter` beside
the `Suite` workspace layer — and each is reachable through `SuiteApps` and its own manifest. The
depth is deliberately uneven: Books keeps the journal, chart of accounts, documents, payments and
bank feeds; CRM keeps leads, conversion, deals and activities; Desk keeps tickets, notes and the
resolution gate; Support keeps categories, articles and their readings. The workspace layer
(tenants, seats, roles, per-app settings, launcher) and the merchant-facing admin console are shared
infrastructure under those four.

## 2. The tally

125 distinct Zoho apps, each with a verdict and a reason:

| Verdict | Count | Meaning |
| --- | --- | --- |
| **core** | 10 | Sets the bar for a suite app Atutu is building, or a primitive those apps need |
| **adjacent** | 29 | Already exists in a consumer module; reuse or expose it, do not rebuild |
| **later** | 23 | Real capability, no Atutu equivalent, off the current four-app path |
| **skip** | 55 | No place in a Myanmar consumer super-app or in this suite |
| **bundle** | 8 | Zoho packaging, not a capability — evidence for how to bundle the suite |

By target: `accounting` 8 · `crm` 8 · `desk` 4 · `help-center` 1 · `platform` 7 · untargeted 97.

**The headline is the 55.** Nearly half of Zoho's line is enterprise IT, developer tooling and
document editing that a super-app should not imitate. The useful output of this exercise is mostly
the list of what to leave alone, so it is recorded once in [§7](#7-do-not-build) instead of being
re-litigated per sprint.

## 3. The ten `core` items

Four define an app, six are primitives those apps cannot function without:

| Zoho app | Sets the bar for | What Atutu actually has |
| --- | --- | --- |
| Books | `accounting` | Ledger mechanics, no authoring |
| Invoice | `accounting` | Rendering only — **the sharpest gap** |
| Inventory | `accounting` | A real per-vendor ledger in Shop |
| CRM | `crm` | Broadcast segments, no pipeline |
| Bigin | `crm` | The correct v1 size |
| Desk | `desk` | Report queue + merchant bill-proof review |
| WorkDrive | platform | Per-module disks, nothing workspace-scoped |
| Calendar | platform | Reinvented per module, no shared primitive |
| ToDo | platform | Absent; belongs in the same record as Calendar |
| Analytics | platform | Admin aggregations only, `INCOMPLETE` |

The three platform primitives without a Zoho-quality equivalent (storage, calendar, reporting) are
the ones that decide whether the four apps feel like one product or four databases with a launcher.

## 4. Per-app capability bar

### 4.1 Books → `Accounting`

**Zoho's bar:** chart of accounts, authored invoices and bills, payments recorded against them,
bank reconciliation, tax, inventory, statements, period close.

**Atutu's starting position**

- `Wallet` runs a double-entry ledger, and `ledger_periods` / `ledger_reconciliations` already model
  period close and reconciliation for platform money. The suite needs that shape per workspace.
- **The `Invoices` module is a read-only projection, not an invoicing engine.**
  `Contracts/InvoiceAdapter` exposes only `listFor()` and `findFor()`; eighteen adapters
  (`ShopOrder`, `TaxiRide`, `StayInvoice`, `TicketOrderInvoice`, `TradeOrder`, `HireInvoice`, …)
  synthesize documents from other modules' records, and the routes are GET plus an email POST.
  A seller cannot raise an invoice for their own customer.
- `hire_invoices` **is** a real authored invoice: number, sequence, customer and counterparty, and
  `issued → payment_sent → paid / overdue / disputed / void`. Copy that shape.
- `inventory_transactions` is a genuine inventory ledger written on checkout reservation,
  cancel/expiry release, return restock and manual adjustment. That is the stock half of Books.
- Money moves through `Wallet`/`Payments` in ATT. **Nothing in the suite may create a second balance.**

**Do not copy:** multi-currency revaluation and jurisdiction-specific tax (Atutu is single-currency
ATT); bank feeds (Myanmar retail bank feeds are not available to Atutu — reconciliation stays
manual with a statement upload).

**Open**

1. Does a workspace post to its own chart of accounts or share the platform ledger? The migration
   comment insists a workspace must never leak into the public `businesses` directory, which points
   to its own.
2. `fiscal_month_start` defaults to 4 (April), which matches the Myanmar fiscal year — confirm
   reporting periods key off it rather than January.

### 4.2 CRM → `Crm`

**Zoho's bar:** contacts, companies, leads, deals, pipelines, activities, workflows, forecasting,
CPQ, an AI assistant. **Zoho's own answer to the right size is Bigin**, which is the same four
objects with a single pipeline and no automation layer.

**Atutu's starting position**

- Begin at **Bigin** scope. Zoho CRM's workflows, blueprints and forecasting are what a sales team
  of fifty asks for; Atutu's seat limits are 3 free and 15 paid, and a three-seat business does not
  need a pipeline rules engine.
- `BusinessAccounts` already has `BusinessBroadcast` with segments and scheduling. That becomes the
  campaign surface once it can address CRM segments instead of its own list.
- `Contacts` owns the address book and phone matching. A CRM contact should reference an Atutu user
  through the existing blind index rather than store a second copy of a phone number.
- `Trade` v2 already collects structured commercial enquiries — RFQs, quotes, negotiations, tenders.
  A lead is the same record arriving from a form instead of from a buyer; they should share one
  pipeline rather than sit in two tables.

**Do not copy:** territory management, revenue forecasting, sales analytics for a first pipeline.
Zoho's social integrations are not a CRM concern here — Myanmar social commerce is Facebook, which
belongs to `Moments`/Social.

**Open**

1. Does a workspace own its contacts, or are customer relationships platform-level and merely
   projected in? Atutu's persona model says a seller's customer is also a member.
2. Lead capture from a public business page needs an anonymous write path that cannot spam a
   workspace pipeline.

### 4.3 Desk → `Desk`

**Zoho's bar:** ticket intake from several channels, assignment, priorities, SLAs, macros, a
knowledge base, agent console.

**Atutu's starting position**

- `Reports` already runs submit → queue → moderate → resolve against polymorphic targets, and
  Mingalarpar runs a merchant-side approval queue with bill proof. Desk is that pattern generalised
  to a workspace with agents and due-by times.
- `Notifications` owns delivery and the deep-link `target`; a ticket raises events and never sends.
- `Chat` is the real-time channel; a ticket is the durable record around it.

**Do not copy:** `Assist` and `Lens` (unattended remote access, AR support) — not reachable from a
super-app client. Zoho's knowledge-base half belongs to `help-center`, not Desk.

Note the deliberate distinction recorded in the mapping: **`ServiceDesk Plus` is skipped even though
Desk is being built.** Servicedesk Plus is employee-facing ITSM; Atutu's Desk serves a merchant's
customers. Same word, different product, and worth keeping apart on purpose.

**Settled since the audit.** A customer with no seat raises a ticket through the workspace's own
public door (`suite/portal/{workspace}/desk/tickets`, honeypot and IP throttle included) and follows
it with the reference plus the address they wrote from — never a guessable id alone. The urgency,
queue and ownership of that ticket stay the team's, which is why `priority` is not a field on the
public form. SLAs are no longer a constant: a workspace writes its own policies
(`suite/desk/sla-policies`) with separate first-reply and resolution targets, an optional working
calendar measured in the workspace's own timezone, statuses that stop the clock while the customer
has it, and an escalation that hands a broken promise to a named seat. The hours that go with an
urgency remain only as the documented fallback when no policy covers a ticket.

**Open:** agent groups/teams, macros and canned replies, a ticket event trail beyond the audit
primitive, merging or parenting tickets, and satisfaction asked at close.

### 4.4 Support → `HelpCenter`

**Zoho's bar:** article authoring, categories, bilingual content, search, public portal.

**Atutu's starting position** — this app is the best-fit of the four, because three existing modules
already prove the shape:

- `PublicServices` stores services, offices, documents and numbered steps: curated structured
  answers already exist here.
- `Mindfulness` carries user-contributed articles with a review workflow (`2027_03_07` contribution
  review) — the article editorial flow.
- `Dictionary` does bilingual EN/MY content with search in both languages. A Myanmar help centre is
  bilingual by default, and that is a solved problem in this codebase.

**Do not copy:** Writer/Sheet/Show — Atutu is not a document editor. CommunitySpaces — Chat and
Moments already own community.

**Open:** public (SEO-visible business pages) or workspace-internal? Zoho makes it public, which
directly conflicts with the rule that a workspace must not leak into the directory. Decide before
building, because it changes the authorization model.

### 4.5 Gold POS → `GoldPos`

**Zoho's bar:** none. Zoho POS and Inventory sell a general till and a warehouse; neither knows what
a kyattha is. The yardstick for this app is the counter of a Myanmar gold shop, so the benchmark
here is the trade's own arithmetic rather than a competitor's feature list.

**What Atutu has** — `app/Modules/GoldPos`, one workspace app with its own prefix `suite/gold-pos`:

- Two integer authorities and nothing else: weight in whole micrograms, purity in whole grams per
  thousand. A kyattha is 16.3293 g and a petha 1.02058 g, which no milligram column can hold — hence
  micrograms. A workspace may restate any rung of the ladder in its own settings, because a shop that
  has weighed gold its own way for forty years is not going to be corrected by software.
- Six counter documents, not one till: buy, sell, exchange (`အထည်အလဲ`), melt (`အရည်ကျို`),
  branch transfer and stock adjustment. Every one posts a journal through Books, so a branch report
  and a trial balance are the same argument.
- `Lot` is the piece of gold itself: where it came from, every movement it has made, and the pawns it
  has stood against. A pawn is custody, not stock, and is counted apart everywhere it appears.
- Rates are a per-branch card by fineness, quoted in kyat per kyattha; a ticket with no card for that
  purity is refused rather than guessed at.
- Reports: turnover, per branch, wastage, pawn book, settlement methods and a day-by-day shift sheet.

**Do not copy:** a general barcode till, weighted line items in decimal floats, or a price entered per
gram. Money is whole kyat, weights are whole micrograms, and the one multiplication between them
rounds exactly once at the end.

**Open:** refining yield on a melt is recorded as wastage; a shop that wants to book the dross to a
scrap lot rather than a loss account will need a second destination on the melt ticket.

## 5. Platform primitives

Five things Zoho sells as apps that Atutu should build once under `Suite`, not per app:

| Primitive | Zoho reference | Needed by | Atutu state |
| --- | --- | --- | --- |
| **Calendar** | Calendar, Bookings | crm, desk, accounting | No primitive. HireMe runs scheduled jobs, Bookings runs event dates, Invoices runs due dates — three bespoke columns for one concept. |
| **Activities/ToDo** | ToDo, CRM | crm, desk | Absent. Fold into the calendar record. |
| **File storage** | WorkDrive | all four | Per-module disks and storage classes (offer images, bill proofs, avatars). No workspace-scoped path. Give the suite one, with per-app prefixes, before each app invents its own. |
| **Reporting** | Analytics, Analytics Plus | all four | `Analytics` is `INCOMPLETE` (admin aggregations); Shop vendors have their own analytics endpoint. One per-workspace report surface fed by each app. |
| **Automation** | Flow, Marketing Automation, CommandCenter, RPA | crm, desk | The substrate exists — `outbox_events`, signed webhook delivery with retries, `IntegrationEventBridge`, events from nearly every module. What is missing is user-authored trigger→action rules. Highest-leverage *later* addition, not the first. |

## 6. Candidate fifth and sixth apps

Ranked by fit to Atutu's actual sellers rather than by Zoho's ordering:

| Candidate | Zoho reference | Why Myanmar | Effort |
| --- | --- | --- | --- |
| **People (HR)** | People, Recruit, Shifts, Payroll, Workerly | Attendance, shift rostering and payslips are the daily operational tools of retail and food businesses — Atutu's active vendor base. Zoho splits this into four apps; one covering staff, roster and payslip is enough. `Jobs` already holds vacancies; `Dining`/`Mingalarpar` merchants already hold staff-shaped data. | large |
| **POS** | POS, Commerce, Checkout, Inventory | Counter sales in ATT from a phone, settling into the same stock ledger as online `Shop`, is closer to Atutu's existing strengths than a marketing suite is. | built — as **Gold POS** (§4.5), the counter for Myanmar gold shops rather than a general till |
| **Social** | Social, Campaigns, LandingPage, Linkthread | Myanmar commerce runs on Facebook. Post planning plus one bio link page is a small feature with outsized pull, and it is the lead source a CRM then captures. | medium |
| **Projects** | Projects, Sprints, FSM | Service sellers (contractors, tailoring, events) want a job checklist per customer. Below HR and POS because `HireMe` already carries the money path. | medium |

## 7. Do not build

Recorded so the decision is not re-argued:

- **Email hosting, domains, DNS** (`Mail`, `Domains`, `CloudDNS`) — Atutu is not a provider. Note that
  `NotificationMailer` already sends an opt-in, per-notification-type email side channel; that is the
  useful half, and it only goes out.
- **Document editors** (`Writer`, `Sheet`, `Show`, `Office Suite`, `Office Integrator`, `PDF Editor`) —
  consumers need a viewer. Invoice PDF *generation* is a real need and already exists as a route.
- **Enterprise IT operations** — the entire `ManageEngine` sub-section (endpoint, patching, MDM,
  certificates, vulnerability, SIEM, observability, cost). Atutu's internal equivalents (`Devices`,
  `Security` audit logs, `Integrations` heartbeat, `Analytics`) are platform internals, not merchant
  products. Four of them are marked `adjacent` precisely because the internal equivalent is real.
- **Identity and remote access** (`Directory`, `Identity360`, `Identity Access`, `Vault`, `Assist`,
  `Lens`, `Remote Access Plus`, `Ulaa Enterprise`) — Atutu authenticates by phone OTP with Sanctum
  abilities, and `SuiteAccess` plus per-app role floors is already the workspace answer to IAM.
  One exception is kept as `later`: **`OneAuth` (MFA)**, because the feature inventory records no MFA
  on an account that can hold wallet money.
- **Developer platform** (`Creator`, `Catalyst`, `Vertical Studio`, `Qntrl`, `RPA`, `QEngine`,
  `DataPrep`, `IoT`, `ChemStudio`) — these are build tools, not suite apps. `MCP` is kept as `later`:
  Atutu already publishes OpenAPI through Scramble, so exposing the suite as agent-callable tools is
  a short step.

## 8. Full mapping

Generated from [`suite-capability-map.json`](../database/data/zoho/suite-capability-map.json) — do
not hand-edit; edit the JSON and re-run `php database/data/zoho/render-matrix.php --docs`.

| Zoho app | Target | Verdict | Atutu module | Why |
| --- | --- | --- | --- | --- |
<!-- BEGIN GENERATED:MAPPING -->
| CRM | crm | core | BusinessAccounts | The bar for the Crm app; Atutu should not attempt its workflow engine, blueprints or forecasting in v1. |
| Bigin | crm | core | — | The right v1 size: contacts, companies, deals, pipeline, activities. |
| Desk | desk | core | Reports | The bar for the Desk app; Reports plus the Mingalarpar bill-proof queue are the closest existing flows. |
| Books | accounting | core | Invoices | The bar for the Accounting app: chart of accounts, authored invoices, bills, payments against them, reconciliation, statements. Atutu supplies the ledger mechanics and the document renderer, not the authoring. |
| Inventory | accounting | core | Shop | Shop's inventory ledger is the mechanism; Books needs it keyed to a workspace and its own valuation. |
| Invoice | accounting | core | Invoices | Free-standing invoicing is Zoho's customer acquisition hook and Atutu's sharpest gap: the Invoices module renders documents from other modules but a seller cannot raise one for their own customer. |
| WorkDrive | platform | core | — | See platform primitive file-storage; every suite app attaches files and each module today keeps its own disk path. |
| Calendar | platform | core | — | See platform primitive calendar; CRM activities, Desk SLAs and invoice due dates each reinvented it. |
| ToDo | platform | core | — | Fold into the same activity record as calendar. |
| Analytics | platform | core | Analytics | See platform primitive reporting; a suite app without numbers is not sellable. |
| Bookings | — | adjacent | Bookings | HireMe scheduled jobs plus BookingEvents already cover appointment scheduling. |
| RouteIQ | — | adjacent | Taxi | Taxi fixed routes and Delivery quoting exist; optimal multi-stop routing does not. |
| TrainerCentral | — | adjacent | Learning | Course/lesson/progress with certificates exists; external-partner training portals are not a suite concern. |
| Thrive | — | adjacent | Rewards | Loyalty accounts, tiers and Mingalarpar coupons already cover reward, retain and grow. |
| Campaigns | crm | adjacent | BusinessAccounts | BusinessBroadcast with segments and schedule is the seed; it should address CRM segments. |
| Backstage | — | adjacent | Bookings | BookingEvents, BookingTicketType and BookingTicketOrder give the ticketing spine already. |
| Sites | — | adjacent | BusinessAccounts | AI BusinessPageLayout plus businesses.page_layout is Atutu's website-builder equivalent. |
| Webinar | — | adjacent | Bookings | Live broadcast and second-screen cues just landed on booking_events (2027_03_08). |
| CommunitySpaces | — | adjacent | Chat | Chat has groups but no channels or communities; that gap is a Chat decision, not a suite app. |
| LandingPage | — | adjacent | BusinessAccounts | Same AI page layout as sites, one page per campaign. |
| Commerce | — | adjacent | Shop | Shop covers catalog, variants, inventory, cart, checkout, returns and vendor earnings. |
| Solo | — | adjacent | HireMe | The all-in-one solopreneur toolkit is close to what Atutu already gives a verified professional: profile, offers, sessions, invoices, settlement. |
| Billing | accounting | adjacent | Invoices | Recurring billing already runs through BusinessAccounts and Memberships subscriptions with proration. |
| Procurement | — | adjacent | Trade | Trade v2 runs organizations, suppliers, RFQs, quotes and negotiations; purchase orders and GRN remain the documented gap. |
| Checkout | accounting | adjacent | Payments | Payment pages sit on Payments, which still only has a mock driver. |
| Payments | accounting | adjacent | Payments | ATT wallet settlement plus a PSP gap; no Zoho-style unified payments today. |
| Classes | — | adjacent | Learning | Courses, sections, lessons, enrollment, progress and certificates exist; grading and live classes do not. |
| CPaaS | — | adjacent | Integrations | SMS plus push plus webhooks exist internally as drivers; exposing them as a merchant API is a separate product. |
| Learn | help-center | adjacent | Learning | The knowledge-management half is what help-center should look like, minus course mechanics. |
| Cliq | — | adjacent | Chat | Chat gives team messaging; per-workspace group binding is the missing piece. |
| Meeting | — | adjacent | Calls | 1:1 and group WebRTC via Reverb; no scheduling, no dial-in, no TURN. |
| Recruit | — | adjacent | Jobs | Jobs runs postings, applications and employer accounts; no ATS pipeline or interview scheduling. |
| Start | — | adjacent | PublicServices | Company formation maps to the public-services documents and steps catalogue. |
| Site24x7 | — | adjacent | Integrations | Heartbeat and health endpoint already exist (HealthHeartbeat, HealthController). |
| Log360 Cloud | — | adjacent | Security | audit_logs plus request IDs are Atutu's SIEM-lite. |
| Mobile Device Manager Plus | — | adjacent | Devices | Install ledger, device locations and push tokens exist; no configuration enforcement. |
| Analytics Plus | platform | adjacent | Analytics | Analytics is INCOMPLETE; the suite reporting primitive lands here. |
| AI Dashboard Generator | — | adjacent | Integrations | AiLayoutService already generates layouts from prompts via Gemini; the same idea applies to workspace reports. |
| Apptics | — | adjacent | Devices | App crash and session analytics; device events plus API request logging partially cover it. |
| Sign | — | later | HireMe | Named as a gap in the HireMe inventory line (no e-signature); useful for Trade contracts and workspace offers. |
| Voice | — | later | Calls | Contact centre with queues and IVR. Calls is peer WebRTC with no TURN yet, so a PSTN/IVR layer is a separate product decision. |
| Forms | crm | later | PublicServices | Lead capture is how a Myanmar CRM fills itself from a business page; needs abuse limits on anonymous writes. |
| SalesIQ | — | later | Chat | Live chat widget on a public business page; Chat is in-app only today. |
| POS | — | later | Mingalarpar | See candidate_suite_apps; counter sales is arguably the strongest fifth app. |
| CommandCenter | crm | later | Notifications | Journey orchestration; see platform primitive automation. |
| Social | — | later | Moments | Multi-channel scheduling for Facebook-first sellers; see candidate_suite_apps. |
| Survey | — | later | — | No survey engine; would feed Marketplace trust and PublicServices feedback. |
| Marketing Automation | crm | later | Notifications | Depends on the automation primitive; premature before a CRM pipeline exists. |
| Linkthread | — | later | Users | Link-in-bio is a small, high-recognisability feature for creator sellers. |
| FSM | — | later | HireMe | Field technicians, parts and job sheets; overlaps HireMe sessions and Delivery tracking. |
| Expense | accounting | later | Wallet | Employee claims and approvals; a real need once a workspace has more than the owner. |
| Payroll | — | later | — | Bundled under the candidate People app; payroll tax filing is Myanmar-specific and not a Zoho port. |
| TeamInbox | desk | later | — | A shared inbox is the lighter front door to Desk, but it needs an inbound address to read; today mail only goes out. |
| Connect | — | later | Notifications | Employee intranet; folds into the candidate People app as announcements. |
| Tables | platform | later | — | Spreadsheet-database hybrid; the practical need behind it is bulk import/export for workspace records, which admin CSV already proves. |
| People | — | later | BusinessAccounts | Candidate People app; BusinessMember already models staff rows and predates suite_members. |
| Shifts | — | later | Dining | Rostering and time tracking for retail and food sellers, which are Atutu's active vendors. |
| Contracts | — | later | Trade | Explicitly listed as missing in the Trade gap line; pairs with sign. |
| OneAuth | — | later | Auth | Genuine platform gap: the feature inventory records no MFA on an account that can hold wallet money. |
| Projects | — | later | HireMe | Candidate Projects app for service sellers. |
| Flow | platform | later | Integrations | See platform primitive automation; outbox, webhooks and per-module events are the substrate it needs. |
| MCP | — | later | Integrations | Atutu already publishes OpenAPI through Scramble, so exposing the suite as agent-callable tools is a short step and worth tracking. |
| DAP | — | skip | — | In-product adoption guidance; nothing in Atutu sells software adoption to a third party. |
| TouchPoint | — | skip | Contacts | Event networking and card capture; Atutu's Contacts plus business QR already do the useful half. |
| Domains | — | skip | — | Registrar and DNS business. |
| PageSense | — | skip | — | Web CRO personalisation; Atutu's public surface is app tiles, not landing traffic. |
| Publish | — | skip | MiniApps | Syndics listings to Google and directories; Atutu is itself the Myanmar directory. |
| Assist | — | skip | — | Unattended remote access is outside a super-app client. |
| Lens | — | skip | — | AR remote assistance. |
| Spend | — | skip | Wallet | Corporate cards and spend control assume a PSP rail Atutu does not have. |
| Practice | — | skip | — | Practice management for accounting firms; Atutu's sellers are not firms. |
| Mail | — | skip | — | Deliberate: Atutu is not an email provider. NotificationMailer already sends an opt-in side channel filtered by notification type, which is the useful half; hosting mailboxes is a different business. |
| Notebook | — | skip | Mindfulness | Personal notes; Mindfulness articles cover the publishing case. |
| Writer | — | skip | — | Document editor. |
| Vani | — | skip | — | Whiteboard collaboration. |
| Office Integrator | — | skip | — | Embedded editors SDK. |
| Sheet | — | skip | — | Spreadsheet editor. |
| Show | — | skip | — | Slides editor. |
| Office Suite | — | skip | — | Bundling of the above. |
| PDF Editor | — | skip | Invoices | Editing is out of scope; invoice PDF generation is a real and already-needed output. |
| ChemStudio | — | skip | — | Chemistry drawing tool. |
| Workerly | — | skip | — | Staffing-agency marketplace. |
| Vault | — | skip | Auth | Password manager; Atutu authenticates by phone OTP. |
| Directory | — | skip | Auth | Workforce IAM and SSO. |
| Creator | — | skip | — | Low-code app platform. |
| Catalyst | — | skip | — | Serverless cloud. |
| RPA | — | skip | — | Desktop automation; the suite equivalent is the automation primitive. |
| eProtect | — | skip | — | Email security and archiving. |
| QEngine | — | skip | — | Atutu tests with PHPUnit across a large feature suite already. |
| Ulaa Enterprise | — | skip | — | Managed browser. |
| Toolkit | — | skip | — | IT admin lookup utilities. |
| Fortify | — | skip | — | Secure-coding training. |
| Endpoint Central | — | skip | Devices | UEM for corporate endpoints. |
| ServiceDesk Plus | desk | skip | — | ITSM for internal IT. Atutu's Desk serves a merchant's customers, which is a different queue; keep that distinction deliberately. |
| OpManager Nexus | — | skip | Integrations | Full-stack observability; Atutu's equivalent is LogApiRequests plus storage logs. |
| Patch Manager Plus | — | skip | — | OS patching; Atutu runs on shared XAMPP/Apache hosting. |
| Remote Access Plus | — | skip | — | Unattended remote access. |
| AlarmsOne | — | skip | Notifications | Cross-tool IT alert routing. |
| StatusIQ | — | skip | Integrations | Public status page; low value against the app's own error surfacing. |
| CloudSpend | — | skip | — | Cloud cost management. |
| CloudDNS | — | skip | — | Managed DNS. |
| Digital Risk Analyzer | — | skip | — | External attack-surface scanning. |
| Identity360 | — | skip | Auth | Workforce identity platform. |
| Saas Manager Plus | — | skip | — | SaaS spend and provisioning. |
| DEX Manager Plus | — | skip | — | Device experience measurement. |
| Key Manager Plus | — | skip | — | Certificate lifecycle management. |
| Vulnerability Manager Plus | — | skip | — | Network vulnerability management. |
| Identity Access | — | skip | Auth | Access management; at workspace level SuiteAccess plus per-app role floors already is Atutu's answer. |
| DataPrep | — | skip | — | ETL; Atutu's equivalent is admin CSV import and seeders. |
| Embedded BI | — | skip | — | White-label analytics resale. |
| Data Quality Analyzer | — | skip | — | Dataset profiling tool. |
| Sample Data Generator | — | skip | — | Factories and seeders cover this internally. |
| Sprints | — | skip | — | Agile software delivery tooling. |
| BugTracker | — | skip | Reports | Software defect tracking; Reports is the user-facing analogue. |
| IoT | — | skip | — | Connected-device platform. |
| Qntrl | — | skip | — | Integration and orchestration middleware. |
| Vertical Studio | — | skip | — | Industry app builder. |
| CRM Plus | crm | bundle | — | CRM plus Desk, Campaigns, SalesIQ, Forms, Analytics. That is exactly the Atutu pairing of Crm with Desk and BusinessBroadcast. |
| Service Plus | desk | bundle | — | Desk, CRM, SalesIQ, Campaigns, Analytics - evidence that a help desk without a customer record is half a product. |
| Finance Plus | accounting | bundle | — | Books, Expense, Billing, Inventory, Commerce, Sign - Books sold with the commerce it reconciles, which is Atutu's Shop-plus-Invoices position. |
| People Plus | — | bundle | — | People, Recruit, Payroll, Shifts, Learn - the shape of the candidate People app. |
| Workplace | — | bundle | — | Mail, Cliq, Meeting, WorkDrive, Connect, Calendar - Atutu gives the consumer half of this already. |
| Marketing Plus | crm | bundle | — | Campaigns, Social, Pagesense, LandingPage, Automation - all downstream of a contact base existing first. |
| Projects Plus | — | bundle | — | Projects, Sprints, BugTracker, Desk, Books. |
| Creator Plus | — | bundle | — | Creator, Catalyst, Flow, QEngine - developer toolchain, not a suite. |
<!-- END GENERATED:MAPPING -->

## 9. Method {#method}

**Inputs.** The Zoho dump parsed by `parse-catalog.php` (165 entries → 125 apps), the current
`SuiteApps`/`SuiteAccess`/`WorkspaceService` design, the module directories under `app/Modules`, and
[ATUTU_FEATURE_INVENTORY.md](ATUTU_FEATURE_INVENTORY.md) for module status.

**Enforced, not asserted.** `render-matrix.php` fails when:

- a parsed app has no mapping entry, or an entry is orphaned (125/125 match);
- an entry lacks `app`, `verdict`, `module` or `note`;
- a verdict is outside the five defined ones;
- a cited Atutu module has no `app/Modules` directory (53 resolvable);
- a suite target is not declared in `SuiteApps::APPS`;
- an app's `zoho_bar` names a `skip` or `bundle` item.

**Caveats on the inputs**

- `ATUTU_FEATURE_INVENTORY.md` is dated 2026-11-06 and is stale where it mattered: it records "no
  email channel" for Notifications (`NotificationMailer` exists now, opt-in) and "no certificates"
  for Learning (`CourseCertificate` exists). Every `core`/`adjacent` judgement above was re-checked
  against code, not against that table.
- It lists 37 modules; 53 exist now.
- **Concurrency.** While this analysis was being written, a parallel session created
  `app/Modules/Suite` and the `2027_03_10_000001_create_suite_workspace_tables` migration. Both
  `BusinessMember` (keyed to the public `business_id`) and `SuiteMember` (keyed to `workspace_id`)
  currently exist in that module. That is a live duplication in somebody else's in-flight work, not a
  finding of this analysis, but it will decide whether CRM contacts are workspace-scoped or
  business-scoped — so it should be settled before the first suite app is built.
- No Zoho endpoint was called and no credential was used. See
  [the integration note](../integration/zoho-product-catalog.md#licence-note) on licence.

**Deliberately not produced.** No database table for this catalogue. `SuiteApps` registers suite
capabilities as a PHP constant, and Zoho's marketing listing is reference material, not Atutu
application data — a table would sit in the schema that a concurrent session is mid-migration on,
for a dataset nothing at runtime queries. The JSON snapshots plus this document are the deliverable.
If an admin-facing capability matrix screen is wanted later, the JSON is already the right source.

## 10. Suggested build order

1. **Primitives first, not apps.** Workspace-scoped file storage, one activity/calendar record, and
   a per-workspace report surface. Four apps written without them become four bespoke dashboards.
2. **Books, because the ledger already exists** and the gap is the one Zoho's free `Invoice` app
   proves is the entry drug: a seller raising their own invoice. `hire_invoices` for shape, `Wallet`
   for mechanics, `Invoices` for rendering.
3. **CRM at Bigin scope** — contacts, companies, deals, activities — with leads landing in the same
   record Trade already uses for RFQs.
4. **Desk** once CRM gives it a customer, since `Service Plus` existing at all is Zoho's admission
   that a help desk without a customer record is half a product.
5. **HelpCenter last of the four**, because `PublicServices`, `Mindfulness` and `Dictionary` already
   cover it and it competes least for the same engineers.
6. Then **POS or People**, not marketing automation.

**The transport already exists.** Step 2 onwards has no external-call problem to solve:
[docs/integration/zoho-api.md](../integration/zoho-api.md) documents the tested Zoho Books client
(`app/Modules/Integrations/Zoho`) — data-centre-aware hosts, self-refreshing tokens, a `log` driver
for developing without an account. It is wired to no route, table or screen, which is deliberate
while a concurrent session owns the Suite schema.
