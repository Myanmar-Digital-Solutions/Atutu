# Zoho Product Catalogue — Cleaned Reference

**Captured:** 2026-11-19 · **Source:** the Zoho.com "Products" directory listing, supplied as a text dump
**Publisher:** Zoho Corporation (names and taglines are Zoho's own marketing copy)
**Use:** third-party reference data for Atutu Business Suite capability analysis. See
[ATUTU_SUITE_CAPABILITY_MAP.md](ATUTU_SUITE_CAPABILITY_MAP.md) for the analysis built on it.

---

## What was cleaned

The dump is a flattened menu. Structure survives only as line order, so the parser
([`database/data/zoho/parse-catalog.php`](../../database/data/zoho/parse-catalog.php)) rebuilds it
with these rules:

| Dump shape | Read as |
| --- | --- |
| `name` / `tagline` / `Try now` | a product |
| `name` / `blurb` / spacer line | a category |
| `name` / spacer line | a sub-section (`ManageEngine` inside *Security and IT Management*) |
| a bare `NEW` / `FREE` line | a badge on the product **below** it |

Two normalisations matter for anyone reusing the file:

- **De-duplication.** Zoho advertises the same app in every category that buys it. 165 listed
  entries collapse to **125 distinct apps**; 29 of them are cross-listed, and each keeps one row
  with `primary_category` plus `also_listed_in`. `Sign` alone appears in six categories.
- **Tagline variants.** Where Zoho rewords the same app per category (`TrainerCentral`, `IoT`,
  `Start`), the longest phrasing becomes `tagline` and the alternatives stay in `taglines`.

**Result:** 16 categories, 125 apps, 12 `new`, 7 `free`.

## Legend

| Mark | Meaning |
| --- | --- |
| `(new)` | Zoho badges the app as newly launched in this dump |
| `(free)` | Zoho lists the app as free |
| `⟲` | also listed under at least one other category — the app itself appears once |

## Catalogue

<!-- BEGIN GENERATED:CATALOGUE -->
| Category | Apps | Products |
| --- | --- | --- |
| Sales | 14 | CRM · Bigin · Sign ⟲ · Voice ⟲ · Forms ⟲ · Bookings ⟲ · RouteIQ · SalesIQ ⟲ · POS ⟲ · TrainerCentral ⟲ · Thrive ⟲ · DAP ⟲ · CommandCenter (new) ⟲ · TouchPoint (new) ⟲ |
| Marketing | 21 | Sign ⟲ · Voice ⟲ · Forms ⟲ · SalesIQ ⟲ · TrainerCentral ⟲ · Thrive ⟲ · CommandCenter (new) ⟲ · TouchPoint (new) ⟲ · Campaigns · Social · Backstage · Sites · Survey · Domains · Marketing Automation · PageSense · Webinar · CommunitySpaces · LandingPage · Publish · Linkthread (new) |
| Commerce and POS | 2 | POS ⟲ · Commerce ⟲ |
| Service | 10 | Voice ⟲ · Bookings ⟲ · SalesIQ ⟲ · TrainerCentral ⟲ · CommandCenter (new) ⟲ · Desk · Assist ⟲ · FSM · Lens ⟲ · Solo ⟲ |
| Finance | 14 | Sign ⟲ · Commerce ⟲ · Solo ⟲ · Books · Expense ⟲ · Payroll (new) ⟲ · Inventory · Billing · Spend · Procurement · Practice · Checkout · Invoice (free) · Payments |
| Education | 1 | Classes (new) |
| Email, Storage, and Collaboration | 23 | Sign ⟲ · Voice ⟲ · Bookings ⟲ · Mail · WorkDrive · CPaaS (new) ⟲ · Learn ⟲ · Cliq · Meeting · Notebook · TeamInbox · Connect ⟲ · Tables ⟲ · Writer · Vani · Office Integrator ⟲ · Sheet · Show · Office Suite · Calendar · ToDo · PDF Editor (free) · ChemStudio (free) |
| Human Resources | 9 | Sign ⟲ · Expense ⟲ · Payroll (new) ⟲ · Learn ⟲ · Connect ⟲ · People · Recruit · Shifts · Workerly |
| Legal | 3 | Sign ⟲ · Contracts · Start |
| Security and IT Management | 13 | Assist ⟲ · Lens ⟲ · Vault · Directory · Creator ⟲ · Catalyst ⟲ · RPA ⟲ · eProtect · QEngine ⟲ · Ulaa Enterprise · OneAuth (free) · Toolkit · Fortify (new) |
| Enterprise-grade solutions for IT and security operations from ManageEngine *(sub-section)* | 20 | Endpoint Central · ServiceDesk Plus · OpManager Nexus (new) · Site24x7 · Log360 Cloud · Patch Manager Plus · Mobile Device Manager Plus · Analytics Plus · Remote Access Plus · AlarmsOne · StatusIQ · CloudSpend · CloudDNS · Digital Risk Analyzer · Identity360 · Saas Manager Plus · DEX Manager Plus · Key Manager Plus (new) · Vulnerability Manager Plus (new) · Identity Access (new) |
| BI and Analytics | 6 | Analytics · DataPrep ⟲ · Embedded BI ⟲ · AI Dashboard Generator (free) · Data Quality Analyzer (free) · Sample Data Generator (free) |
| Project Management | 5 | DAP ⟲ · Solo ⟲ · Projects · Sprints · BugTracker |
| Developer Platforms | 15 | CPaaS (new) ⟲ · Tables ⟲ · Office Integrator ⟲ · Creator ⟲ · Catalyst ⟲ · RPA ⟲ · QEngine ⟲ · DataPrep ⟲ · Embedded BI ⟲ · Flow · IoT ⟲ · Apptics · Qntrl · MCP · Vertical Studio (new) |
| IoT | 1 | IoT ⟲ |
| Suites | 8 | CRM Plus · Service Plus · Finance Plus · People Plus · Workplace · Marketing Plus · Projects Plus · Creator Plus |
<!-- END GENERATED:CATALOGUE -->

## Cross-listed apps

These 29 apps are Zoho's own shared surface, and the list is the useful part: it shows which
capabilities Zoho considers platform-wide rather than per-line.

<!-- BEGIN GENERATED:CROSSLIST -->
Sign (×6) · Voice (×4) · Bookings, CommandCenter, SalesIQ, Solo, TrainerCentral (×3) · Assist, CPaaS, Catalyst, Commerce, Connect, Creator, DAP, DataPrep, Embedded BI, Expense, Forms, IoT, Learn, Lens, Office Integrator, POS, Payroll, QEngine, RPA, Tables, Thrive, TouchPoint (×2)
<!-- END GENERATED:CROSSLIST -->

Two of them are the same apps Atutu is building: **`Sign`** is the e-signature the HireMe inventory
line records as missing, and **`Solo`** — "the all-in-one toolkit for solopreneurs" — is a description
of Atutu's own verified-professional stack (`HireMe` sessions, per-session invoices, settlement,
disputes, reviews).

## Regenerate

```bash
php database/data/zoho/parse-catalog.php <dump.txt>     # rewrites catalog.json
php database/data/zoho/render-matrix.php --docs         # re-validates and refills this file
```

`render-matrix.php` fails the build if a parsed app loses its mapping entry, if a referenced Atutu
module stops existing under `app/Modules`, or if a target stops being declared in
`SuiteApps::APPS`. See [the capability map](ATUTU_SUITE_CAPABILITY_MAP.md#method) for the full check list.

## Licence note

Retained: app name, one tagline each, category placement, NEW/FREE badge. Not retained: URLs,
pricing, screenshots, marketing prose. This file is reference data for internal analysis; it is not
displayed to Atutu users and is not loaded into any customer-facing surface.
