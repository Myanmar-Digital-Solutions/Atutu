# Domain 1 — Sales & CRM

> Design doc. Conforms to `PLATFORM_MAP.md` §10. Existing runtime is REUSE; gaps are
> design-only until the shared foundation is proven.

## 1. Scope

Pipelines, leads, deals, and customer interaction history for organizations selling
goods or services. Party identity comes from the shared master — CRM never creates a
second customer table.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `crm_pipelines` | Workspace-scoped pipeline definitions |
| `crm_stages` | Ordered stages per pipeline |
| `crm_leads` | Prospects; `party_id` → `accounting_parties` on conversion; `owner_member_id` |
| `crm_deals` | Opportunities with stage, value, expected close; `party_id` |
| `crm_activities` | Interaction log (call/email/meeting/task/note), subject-keyed |

Automation: leads/deals are registered `SuiteSubjects` (`lead`, `deal`) — filter grammar,
flat rules, workflows and approvals all operate on them.

## 3. Design additions (proposed, build after foundation)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `crm_competitors` | Competitive intel per workspace | `workspace_id`, `name`, `notes` |
| `crm_sales_orders` | Bridge deal → Books document | `workspace_id`, `deal_id`, `document_id` (accounting_documents), totals in minor units |
| `crm_forecasts` | Snapshotted pipeline value per period | `workspace_id`, `user_id`, `period_start`, `amount_weighted` |
| `crm_quotes` | Quotation documents pre-order | `workspace_id`, `party_id`, `deal_id`, `status`, `valid_until` |
| `crm_quote_items` | Quote lines | `quote_id`, `item_id` (market_price_items), `qty`, `unit_price` |

## 4. Permissions (catalogue keys already published)

`crm.leads.convert`, `crm.deals.discount` (approval-gated via workflows),
`crm.parties.export`.

## 5. Events

`lead.created`, `lead.converted`, `deal.created`, `deal.stage_changed`, `deal.won`,
`deal.lost` → outbox; consumers: Marketing (lead scoring), Finance (won-deal invoices),
Desk (welcome tickets).

## 6. Flows

- Lead → convert → `accounting_parties` row (kind `customer`) + contact channels.
- Deal win → Books sales document through `crm_sales_orders` bridge, approval-gated
  discounts via `approvals`.
- All quoting prices resolve through `price_lists` (Group E), never per-module prices.
