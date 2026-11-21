# DATABASE_ERD.md — ERD index

> Mermaid `erDiagram` sources live in `erd/*.mmd`. Each diagram mirrors
> `PLATFORM_MAP.md` and, for implemented tables, the migrations; domain diagrams
> additionally mirror their `domains/*.md` design additions.
> For exact column DDL see `DATABASE_SCHEMA.sql` (generated from the migrations).

| Prompt ERD | File | Covers |
| --- | --- | --- |
| 1. Overall system | `erd/01-overall-system.mmd` | Whole platform, groups A–H plus domain anchors |
| 2. Core platform | `erd/02-core-platform.mmd` | Workspaces, seats, branches/departments/teams, employee profiles, invitations, settings |
| 3. Authentication & permissions | `erd/03-auth-permissions.mmd` | Seat tiers, granular permission tables, access policies, tokens |
| 4. Application management + subscriptions | `erd/04-apps-subscriptions.mmd` | Categories, modules, enablement, favorites; plans, subscriptions, billing invoices, usage meters |
| 5. Shared data + communication + administration | `erd/05-shared-data-admin.mmd` | Party addresses/channels, price lists, notification prefs, templates, announcements, integrations, api/import/export jobs, retention |
| 6. Workflow & automation | `erd/06-workflow-automation.mmd` | Workflows, steps, runs, logs, approvals, scheduled tasks, webhook endpoints/deliveries, outbox |
| 7. CRM & Sales | `erd/07-sales-crm.mmd` | Pipelines, stages, leads, deals, activities + quotes/sales-order bridge (design) |
| 8. Marketing | `erd/08-marketing.mmd` | Campaigns, daily metrics, viewers, promotions/coupons/discounts + segments/campaigns (design) |
| 9. Commerce & Inventory | `erd/09-commerce-inventory.mmd` | Products, orders, carts, returns + POS registers/shifts/sales (design) |
| 10. Finance | `erd/10-finance.mmd` | Chart of accounts, documents, journals, banks, payments, tax; Wallet ledger (authority) + budgets/expense claims (design) |
| 11. HRMS | `erd/11-hrms.mmd` | Employee profiles (core) + attendance/leave/shifts/payroll (design), hiring marketplace |
| 12. ERP | `erd/12-erp.mmd` | Inventory transactions, warehouse slots, trade flows + supplier profiles/POs/receipts/stock counts (design) |
| 13. Customer Service | `erd/13-customer-service.mmd` | Desk threads/tickets, help center + SLA/tags/canned replies/CSAT (design) |
| 14. Project Management | `erd/14-projects.mmd` | Projects, tasks, milestones, timesheets, billing bridges (design) |
| 15. Education | `erd/15-education.mmd` | Courses, lessons, enrollments + cohorts/sessions/assignments/certificates (design) |
| 16. Legal | `erd/16-legal.mmd` | Contracts, renewals, templates, e-signature, compliance calendar (design) |
| 17. IT Management | `erd/17-it-management.mmd` | Device family, media scans + assets/access reviews/incidents/policies (design) |
| 18. Analytics | `erd/18-analytics.mmd` | Reports, snapshots, dashboards, KPI definitions (design; read-only over subjects) |
| 19. Collaboration | `erd/19-collaboration.mmd` | Conversations, messages, attachments + folders/shares/docs (design) |
| 20. Developer Platform | `erd/20-developer-platform.mmd` | mini_apps family, outbox, webhook deliveries, idempotency + developer apps/scopes (design) |
| 21. IoT | `erd/21-iot.mmd` | Device family, hazard bulletins + telemetry readings/aggregates/alerts (design) |

Reading rules:

1. `||--o{` one-to-many, `|o--o{` optional one-to-many, `|o--o|` optional one-to-one,
   `}o--o{` many-to-many (through a join table where one exists).
2. Every `workspace_id` FK means the entity is tenant-owned (`BelongsToWorkspace`).
3. Design-only entities (per `PLATFORM_MAP.md` §10) appear with their intended columns;
   they do not exist in `DATABASE_SCHEMA.sql` until their domain lands.
