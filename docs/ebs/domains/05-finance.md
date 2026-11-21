# Domain 5 — Finance (Books + Wallet)

> Design doc. Conforms to `PLATFORM_MAP.md` §10 and the settled money rule: the Wallet
> (ATT) double-entry ledger is the money authority; Books documents are commercial
> records; customer-facing prices are Ks (MMK 1:1).

## 1. Scope

General ledger, documents, banking, payments, taxes, expenses, plus consumer money
surfaces (savings, bills).

## 2. Existing runtime (REUSE)

| Table family | Role |
| --- | --- |
| `wallets`, `wallet_transactions` | Double-entry ledger — the money authority |
| `accounting_accounts` | Chart of accounts per workspace |
| `accounting_documents` + items | Sales/purchase/journal documents (immutable once posted) |
| `accounting_journals` | Posted journal entries |
| `accounting_banks`, `accounting_bank_transactions` | Bank registers + reconciliation |
| `accounting_payments` | Party payments against documents |
| `accounting_tax_rates` | Workspace tax catalogue (`applies_to`, default flag) |
| `savings_*`, `bill_*` | Consumer savings goals and bill tracking |

## 3. Design additions (proposed)

| Table | Purpose | Key columns |
| --- | --- | --- |
| `accounting_budgets` | Period budgets per account | `workspace_id`, `account_id`, `period_start`, `period_end`, `amount` |
| `accounting_budget_lines` | Monthly split | `budget_id`, `month`, `amount` |
| `accounting_recurring_documents` | Recurring invoice/bill templates | `workspace_id`, `template` (document fields JSON), `frequency`, `next_issue_at` |
| `accounting_expense_claims` | Employee expense submissions | `workspace_id`, `member_id`, `total`, `status`, approval subject registration |
| `accounting_expense_claim_items` | Lines with receipts | `claim_id`, `category`, `amount`, `spent_at`, `attachment_id` |

## 4. Permissions

`accounting.documents.create|approve|void`, `accounting.ledger.post`,
`accounting.bank.reconcile` (in the catalogue). Voiding a posted document is
approval-gated by default.

## 5. Events

`document.created`, `document.approved`, `document.voided`, `journal.posted`,
`payment.recorded`. Ledger posts are idempotent — a document can never post twice
(fingerprint check on journals).

## 6. Rules

- No FLOAT/DOUBLE; BIGINT minor units everywhere; `rate_percent` DECIMAL is the only
  non-integer numeric.
- Posted journals are immutable — corrections are reversing entries, not updates.
- Wallet ↔ Books reconciliation is a report, never a merged table.
