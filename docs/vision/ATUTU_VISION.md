# Atutu — Vision & Product Strategy

Last updated: 2026-12-19

## 0. The one line

> **လူသားတွေအားလုံးဟာ သူဟာသူအလုပ်လုပ် ပြီး ပိုက်ဆံရှာ...
> Atutu မှာတော့ ဘာ ချွင်းချက်မှမရှိဘဲ အတူတကွလုပ်ဆောင်မည်...
> ပိုက်ဆံရှာ၊ ပညာရှာ၊ အလုပ်ရှာ၊ etc...**
>
> *All people work on their own and earn on their own. In Atutu, with no
> exception, everyone does it together — earn, learn, find work, and more.*

This is the founding idea, stated by the founder on 2026-12-18. Everything below
expands it; nothing below may contradict it.

**The universe framing (founder, 2026-12-19):**

> **Atutu — the world's only Universe Digital Eco-System. Everybody can join,
> do anything — earn, do business, and more — together.**
>
> *Atutu — ကမ္ဘာပေါ်ရှိ တစ်ခုတည်းသော Universe Digital Eco-System။ လူတိုင်း
> ပါဝင်နိုင်ပြီး အရာရာကို လုပ်ဆောင်နိုင်သည် — ဝင်ငွေရှာခြင်း၊
> စီးပွားရေးလုပ်ခြင်းနှင့် အခြားအရာအားလုံး — အတူတကွ။*

Where the founding line says *why* Atutu exists (nobody works alone), the
universe framing says *what* it is: one open digital eco-system anybody can
join, where a member can do anything the platform covers — earn, learn, find
work, run a business — and do it together.

Two parts carry the meaning:

1. **The contrast is the product.** The default human arrangement — alone at
   work, alone in earning — is what Atutu replaces. A feature that leaves a
   member doing it alone is working against the vision, even if it ships.
2. **"No exception" + an open list.** Not only jobs: money, learning, and
   whatever else people must do with others. The trailing *etc.* is deliberate,
   so a new module is in scope by default rather than by exception.

**Design tie-breaker:** when two designs are otherwise equal, prefer the one
where members act together and the outcome is shared — teams, shared payouts,
shared learning, shared discovery.

## 1. The promise

> **Atutu is the first app where people turn what they already know into paid work —
> and do it together with people they trust.**

Today a worker has to choose: a chat app to talk, a job board to find work, a
service marketplace to get hired, and a separate wallet to get paid. Atutu is the
only place where the conversation, the work, the team and the money are one loop.

The long-horizon idea is simple: **a profession graph for the country.** Every
person has a trade, every trade has people nearby who share it, and every job —
small repair or year-long project — can be matched, negotiated, delivered, paid
and reviewed without leaving the app.

## 2. The problem

| Who | What hurts today |
| --- | --- |
| Skilled worker (electrician, tailor, driver, developer) | Work arrives by word of mouth. Income is irregular. Getting paid is a negotiation, not a guarantee. |
| Young worker / student | No portfolio, no certificates, no way to prove reliability to a stranger. |
| Small business owner | Hiring is slow and informal. No escrow, no records, no way to rehire a proven person quickly. |
| Team lead / crew | Jobs are too big for one person. Splitting the work and the money is done on paper or by trust — and it breaks. |

Existing chat apps stop at "let's talk". Existing job boards stop at "apply".
Neither settles money or keeps a reputation that follows the person.

## 3. Who Atutu serves

1. **Aung, 34, electrician (Yangon).** Wants 3–4 jobs a week near his ward. Needs
   the customer to pay through the app so he is not chasing cash.
2. **Su, 21, final-year student (Mandalay).** Wants part-time design work and a
   verified certificate she can attach to every application.
3. **Daw Mya, 45, bakery owner (Mawlamyine).** Needs a delivery rider this
   weekend and a reliable repair person next month. Wants to pay from her
   business wallet and see receipts.
4. **Ko Min, 29, renovation crew lead.** Has 6 workers with different skills. He
   wants to share a big contract with his crew, track who is on it, and split the
   payout without arguments.

These four are one loop, not four products: Aung and Su *work*, Daw Mya *hires*,
Ko Min *organises the team*.

## 4. The core loop

```
Discover  →  Talk  →  Agree  →  Work  →  Pay  →  Prove  →  Grow
   │           │         │         │        │        │        │
 Jobs /     Chat /    Offer /   Session  Escrow /  Review /  Certificate /
 HireMe     Calls     bid       tracking  Wallet    rating    Rewards
```

Every step already has a module in this repository. The strategic work is
connecting them so the loop feels like one gesture, not five apps.

**North-star moment:** *a worker receives money in their Atutu wallet for work
they found, discussed, delivered and were reviewed for — inside Atutu.*

## 5. What makes Atutu different

- **Communication is the product.** A job post is not a form submission; it opens
  a conversation with chat, voice and video. Trust is built in the thread.
- **Money is native.** Wallet, escrow, commission and payouts are ledger-backed
  (`ledger:verify`, zero-sum wallets), not a payment link bolted on.
- **Profession-first, not listing-first.** Skills, certificates and HireMe
  profiles describe the person; the same identity powers jobs, services and
  teams.
- **Teams earn together.** A crew can share work, attribute who brought the job,
  and split the reward automatically.
- **One country, one currency, many services.** Jobs, taxi, delivery, shop,
  donations and learning share the same wallet and the same login.

## 6. Product pillars → modules

| Pillar | Promise | Modules in this repo |
| --- | --- | --- |
| **Talk** | Find anyone, discuss anything | `Chat`, `Calls`, `Contacts`, `Notifications`, `Mate` |
| **Work** | Get hired for your trade | `Jobs`, `HireMe`, `Delivery`, `Taxi`, `Attendance`, `GuestRequests` |
| **Team up** | Work a job with your crew | `Jobs` teams + share/referral (this release), `Meetup`, `Expo` |
| **Get paid** | Money that settles and reconciles | `Wallet`, `Payments`, `Rewards`, `Savings`, `Trade`, `PointBid`, `Invoices`, `Bills`, `GoldPos` |
| **Prove it** | Certificates, reviews, history | `Learning`, `HireMe` reviews, job application timeline, `Legal`, `Awards` |
| **Serve customers** | Run a business on Atutu | `BusinessAccounts`, `Marketplace`, `Shop` (Books/Music/Resell/Coupons), `Mingalarpar`, `Suite` (Crm/Desk/Accounting/Workflow/Organization), `Dining`, `Cloud`, `EBooks` |
| **Live nearby** | Daily life in one app | `Taxi`, `Delivery`, `Bills`, `Moments`, `Donations`, `Weather`, `PublicServices`, `LostFound`, `Markets`, `MarketPrices`, `Dictionary`, `Calendar`, `Wellness`, `Mindfulness`, `Games`, `Vpn`, `TripAlerts`, `FlightRadar` |
| **Create & share** | Publish and be paid | `Moments`, `Shorts`, `Live`, `MusicPlayer`, `Voice`, `DocScan`, `EBooks`, `Ads`, `Donation` |
| **Practise the trade** | Each profession does its own work and keeps its own record | `Legal`, `Wellness`, `Learning`, `Dining`, `Tours`, `Bookings`, `Trade`, `Savings`, `MarketPrices`, `Donations`, `GoldPos`, `DocScan`, `Voice` |

> Module map refreshed 2026-12-19 against the 84 directories in `app/Modules`.
> The full per-module inventory (routes, launcher tile, test depth) is the
> appendix of `docs/vision/UNIVERSE_ENHANCEMENT_BACKLOG.md`.

### 6.1 The profession floor

A pillar is only real if the person in it can do the work. Each trade therefore has
a module that speaks its vocabulary and a record the profession itself would keep —
a matter file for a lawyer, an appointment for a nurse, a class booking for a
trainer, a price report for a farmer, an RFQ for a trader.

The town simulation is where that promise is checked. Every persona works through
the same service an ordinary member uses, so the module cannot drift into a demo:

| Profession | Activity → module | What the platform keeps |
| --- | --- | --- |
| Doctor, nurse | `SeePatient`, `CareVisit` → `Wellness` | published clinic, appointment, settled fee |
| Fitness trainer, yoga instructor | `TrainClient` → `Wellness` | gym or yoga studio, class booking |
| Lawyer | `RepresentClient` → `Legal` | matter, diary of filings and hearings, retainer in escrow released on the verdict |
| Painter | `SellArtwork`, `SellItem` → `Marketplace` | listing sold to a neighbour |
| Singer | `PerformMusic` → `Shop` | released track, tips as cash in hand |
| Cook, baker | `ServeKitchen` → `Shop` | kitchen menu, order and shipment |
| Tea shop owner, waiter | `RunTeahouse`, `SeatTable` → `Dining` | table, reservation, deposit and tip |
| Teacher, tutor, student | `TeachClass`, `AttendClass` → `Learning` | course, enrollment, progress |
| Book publisher, writer | `PublishBook` → `Shop` | e-book product |
| Trader, financier | `RunTradeDesk`, `ParkSavings` → `Trade`, `Savings` | RFQ, quote, award, savings plan |
| Farmer, fisherman | `TakeToMarket` → `MarketPrices` | basket sold plus a member price report on the board |
| Motorbike and car driver, courier, lorry driver, logistics operator | `DriveRide`, `DeliverParcel` → `Taxi`, `Delivery` | approved driver, ride and parcel records |
| Tour guide | `LeadTour` → `Tours` | itinerary and booking |
| Event organizer | `HostEvent` → `Bookings` | published event and tickets |
| Shop keeper, pharmacist | `SellCounter` → `Shop` | counter sale |
| Social worker | `RunDonationDrive` → `Donations` | campaign and donation |
| Job seeker, any unattached trade | `WorkApply`, `WorkBid`, `WorkGig`, `PostJob`, `HireRequest` → `Jobs`, `HireMe` | application, bid, gig, vacancy |

`PersonaCatalog` (54 trades, 46 of them working for someone or for themselves and 8
running a business) is the single source for who lives in town. The town test holds
two invariants: every trade in the catalogue is actually practised by somebody
seeded, and every profession named by an activity is a real occupation. A trade the
catalogue knows but no module serves is treated as a gap in the product, not a
limitation of the simulation.

## 7. The "work together" layer (v1)

The first version of the team concept is deliberately small and shippable:

- A user creates a **team** (name, profession, description) and gets an invite
  code. Members join by code.
- Any member can **share a job** to the team feed or to a personal contact.
- When someone applies through a share link and the employer marks them **hired**,
  the platform pays a **referral reward**:
  - personal share → the sharer receives the full reward;
  - team share, applicant is a team member → sharer 60%, hired member 40%
    (configurable in basis points).
- Rewards are capped per user per month and blocked for self-referrals,
  employer shares and duplicate hires.
- Everything lands in the wallet ledger under `job_referral_reward`, so finance
  can reconcile it like any other movement.

The v1 does **not** hold team funds, split job invoices, or manage employment
contracts. Teams are a discovery and attribution layer on top of the existing
job board.

## 8. The share economy — rules and guardrails

| Rule | Why |
| --- | --- |
| Reward only on `hired`, never on application | Applications are cheap to fake; hires are confirmed by the employer. |
| One reward per application | `unique(job_application_id, user_id)` makes replays impossible. |
| No self-referral | Sharer ≠ applicant, sharer ≠ employer. |
| Monthly cap | Limits farming and keeps the platform liability bounded. |
| Platform-funded, ledger-recorded | Paid from `platform_revenue`; wallet transaction + reward row are written in one DB transaction. |
| Reversal on un-hire | Follow the ledger: a hire that is undone inside the configured window
  must be reversible by an admin adjustment (see *Known gaps*). |

## 9. Metrics

**North star:** paid work matches per week (applications that reach `hired` and
result in at least one wallet movement).

| Funnel step | Metric |
| --- | --- |
| Supply | Active workers with a complete trade profile |
| Demand | Open jobs + open HireMe requests |
| Conversation | Jobs with ≥1 employer–applicant chat message |
| Agreement | Offers accepted / applications hired |
| Settlement | GMV paid through wallet; escrow release time |
| Trust | Median review score; repeat-hire rate |
| Team | % of hires attributed to a team share; team retention at 30 days |
| Economy | Referral rewards paid vs. hired matches (cost per hire) |

## 10. Roadmap

### Phase 0 — Foundations (done)
Auth/OTP, chat + calls, wallet ledger, jobs board, HireMe escrow/postpaid,
payments, admin console, schema baseline and migration gate.

### Phase 1 — One loop (current)
- Jobs: saved jobs, alerts, ATS-lite, renew/repost/feature, structured location.
- HireMe v2: offers, sessions, invoices, reviews, posting fee.
- **Share + referral rewards + teams (this release).**
- Certificates attached to applications.
- Success: a worker can go from discovery to paid, reviewed work without leaving
  the app.

### Phase 2 — Team economy
- Team profiles with skills and availability calendars.
- Team bids on HireMe requests and Jobs (crew applies as one unit).
- Team-level earnings ledger and payout splits (owner-defined bps).
- Team reviews and a public "crew" page.
- Employer search by team, not only by person.

### Phase 3 — Reputation & growth
- Portable work passport (jobs, services, certificates, ratings, earnings).
- Employer verification tiers and badge system.
- Learning paths that unlock job categories (course → certificate → job).
- Regional expansion: multi-currency wallet, language packs, local payment rails.

## 11. Non-goals (v1–v2)

- Employment contracts, payroll, tax withholding.
- Guaranteed income or job placement.
- Open team treasuries (teams cannot hold customer money).
- Cross-border payouts in unlicensed corridors.

## 12. Guardrails

- **Money:** every movement is double-entry; no floating balances; wallet-only
  settlement paths; refunds reverse the original reason.
- **Safety:** report/block flows cover people and postings; admin can void
  rewards; banned users are rejected at the middleware layer.
- **Privacy:** phone numbers are blind-indexed; share links expose only the job
  preview and a display name.
- **Fairness:** reward rules are published in-app; no ranking can be bought by
  the worker (featured listings are employer-paid and labelled).

## 13. Definition of success (12 months)

1. 10,000 active workers with at least one completed job.
2. 30% of hired matches happen inside a team.
3. Median time from "job posted" to "worker hired" under 48 hours.
4. 90% of settled jobs paid through the wallet, not cash.
5. Referral cost per hired match below the posting fee revenue per hire.

If those five are true, Atutu is not a super-app with many features — it is the
country's work network.
