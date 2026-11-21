# Domain 10 — Legal

> Design doc. Design-only in Phase 1.

## 1. Scope

Contract registry, templates, e-signature tracking, compliance calendar.

## 2. Existing runtime (REUSE)

| Table | Role |
| --- | --- |
| `trade_documents` | Trade-side document records — contracts registry anchors here |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `legal_contracts` | Contract registry | `workspace_id`, `party_id` (accounting_parties), `title`, `reference`, `value`, `currency`, `effective_from`, `expires_at`, `status`, `document_id` (trade_documents/attachment) |
| `legal_contract_renewals` | Renewal reminders/decisions | `contract_id`, `due_at`, `decision`, `note` |
| `legal_templates` | Reusable clause/template library | `workspace_id` (null = platform), `name`, `body`, `variables` JSON |
| `legal_signature_requests` | E-signature tracking | `contract_id`, `signer_name`, `signer_contact` (encrypted), `status`, `signed_at`, `signature_attachment_id` |
| `legal_compliance_items` | Obligation calendar | `workspace_id`, `title`, `due_at`, `recurrence`, `status`, `assignee_member_id` |

## 4. Rules

- Signed contracts are immutable once `signed_at` is set; amendments create new versions
  referencing the parent contract.
- Renewal and compliance reminders become `scheduled_tasks` rows when configured, so the
  platform scheduler dispatches them — Legal defines no scheduler of its own.
