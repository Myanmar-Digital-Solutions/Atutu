# Domain 4 — Customer Service (Desk)

> Design doc. Conforms to `PLATFORM_MAP.md` §10.

## 1. Scope

Ticketed support conversations plus the self-service help center.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `desk_threads` | Conversation container per ticket |
| `desk_tickets` | Tickets; `party_id` → `accounting_parties`; `owner_member_id`; subject registered (`ticket`) |
| `help_categories` / `help_articles` | Public knowledge base |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `desk_sla_policies` | Response/resolution targets | `workspace_id`, `name`, `first_response_minutes`, `resolve_minutes`, `priority` |
| `desk_ticket_sla_events` | Breach tracking | `ticket_id`, `sla_policy_id`, `kind` (response|resolve), `due_at`, `met_at` |
| `desk_canned_replies` | Agent macros | `workspace_id`, `app`, `shortcut`, `body` |
| `desk_ticket_tags` | Normalized tags | `workspace_id`, `ticket_id`, `tag` |
| `desk_csat_responses` | Post-resolution survey | `ticket_id`, `rating`, `comment` |

## 4. Permissions

`desk.tickets.assign`, `desk.tickets.escalate`, `desk.tickets.close` (already in the
catalogue); SLA editing is a manager-tier action.

## 5. Events

`ticket.created`, `ticket.assigned`, `ticket.escalated`, `ticket.closed`. Escalation is
also a workflow action (`notify` + `assign`) so orgs can wire escalation chains without
code.

## 6. Rules

- Ticket→CRM linkage is by `party_id`; the Desk service reads customer context through
  the Accounting party service, never by joining CRM tables directly.
- CSAT and SLA meters may post to `usage_records`/reports; nothing writes Finance tables.
