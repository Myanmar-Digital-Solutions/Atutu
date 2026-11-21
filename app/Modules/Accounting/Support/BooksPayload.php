<?php

namespace App\Modules\Accounting\Support;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\BankAccount;
use App\Modules\Accounting\Models\BankRule;
use App\Modules\Accounting\Models\BankTransaction;
use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\JournalLine;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Models\PortalLink;
use App\Modules\Accounting\Models\RecurringRule;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Suite\Models\SuiteWorkspace;

/**
 * The JSON shape Books hands out.
 *
 * Money leaves as whole units of the workspace currency, dates as Y-m-d, and a
 * bank account number only ever as its last four digits — enough to recognise an
 * account, not enough to abuse it.
 */
final class BooksPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function account(Account $account): array
    {
        return [
            'id' => (int) $account->id,
            'code' => $account->code,
            'name' => $account->name,
            'type' => $account->type,
            'subtype' => $account->subtype,
            'normal_balance' => $account->normal_balance,
            'currency' => $account->currency,
            'is_system' => (bool) $account->is_system,
            'is_archived' => (bool) $account->is_archived,
            'description' => $account->description,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function party(Party $party): array
    {
        return [
            'id' => (int) $party->id,
            'kind' => $party->kind,
            'identifier' => $party->identifier,
            'name' => $party->name,
            'company' => $party->company,
            'phone' => $party->phone,
            'email' => $party->email,
            'city' => $party->city,
            'tax_registration_number' => $party->tax_registration_number,
            'tax_rate_id' => $party->tax_rate_id === null ? null : (int) $party->tax_rate_id,
            'terms_days' => (int) $party->terms_days,
            'currency' => $party->currency,
            'status' => $party->status,
            'notes' => $party->notes,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function taxRate(TaxRate $rate): array
    {
        return [
            'id' => (int) $rate->id,
            'name' => $rate->name,
            'rate_percent' => (float) $rate->rate_percent,
            'applies_to' => $rate->applies_to,
            'account_id' => $rate->account_id === null ? null : (int) $rate->account_id,
            'is_default' => (bool) $rate->is_default,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function document(Document $document): array
    {
        return [
            'id' => (int) $document->id,
            'kind' => $document->kind,
            'direction' => $document->direction,
            'number' => $document->number,
            'status' => $document->status,
            'party' => $document->relationLoaded('party') || $document->party !== null
                ? self::partyBrief($document->party)
                : null,
            'issue_date' => $document->issue_date?->toDateString(),
            'due_date' => $document->due_date?->toDateString(),
            'expected_on' => $document->expected_on?->toDateString(),
            'reference' => $document->reference,
            'currency' => $document->currency,
            'subtotal' => (int) $document->subtotal,
            'discount' => (int) $document->discount,
            'tax_total' => (int) $document->tax_total,
            'grand_total' => (int) $document->grand_total,
            'amount_paid' => (int) $document->amount_paid,
            'balance' => (int) $document->balance,
            'notes' => $document->notes,
            'journal_id' => $document->journal_id === null ? null : (int) $document->journal_id,
            'reverses_document_id' => $document->reverses_document_id === null ? null : (int) $document->reverses_document_id,
            'converted_from_document_id' => $document->converted_from_document_id === null ? null : (int) $document->converted_from_document_id,
            'converted_document_id' => $document->converted_document_id === null ? null : (int) $document->converted_document_id,
            'is_overdue' => $document->isOverdue(),
            'items' => $document->relationLoaded('items')
                ? $document->items->map(static fn (DocumentItem $item): array => self::item($item))->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(DocumentItem $item): array
    {
        return [
            'id' => (int) $item->id,
            'item_id' => $item->item_id === null ? null : (int) $item->item_id,
            'line_no' => (int) $item->line_no,
            'description' => $item->description,
            'unit' => $item->unit,
            'quantity' => (float) $item->quantity,
            'received_quantity' => (float) $item->received_quantity,
            'received_on' => $item->received_on?->toDateString(),
            'unit_price' => (int) $item->unit_price,
            'tax_rate_id' => $item->tax_rate_id === null ? null : (int) $item->tax_rate_id,
            'expense_account_id' => $item->expense_account_id === null ? null : (int) $item->expense_account_id,
            'tax_amount' => (int) $item->tax_amount,
            'line_total' => (int) $item->line_total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function payment(Payment $payment, SuiteWorkspace $workspace): array
    {
        return [
            'id' => (int) $payment->id,
            'kind' => $payment->kind,
            'status' => $payment->status,
            'number' => $payment->number,
            'amount' => (int) $payment->amount,
            // Payments carry no currency column: the whole workspace books in one currency.
            'currency' => $workspace->currencyCode(),
            'paid_on' => $payment->paid_on?->toDateString(),
            'method' => $payment->method,
            'reference' => $payment->reference,
            'notes' => $payment->notes,
            'party' => self::partyBrief($payment->party),
            'account' => $payment->account === null ? null : [
                'id' => (int) $payment->account->id,
                'code' => $payment->account->code,
                'name' => $payment->account->name,
            ],
            'journal_id' => $payment->journal_id === null ? null : (int) $payment->journal_id,
            'allocated' => (int) $payment->allocations->sum('amount'),
            'documents' => $payment->allocations
                ->map(static fn ($allocation): array => [
                    'document_id' => (int) $allocation->document_id,
                    'number' => $allocation->document?->number,
                    'amount' => (int) $allocation->amount,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function journal(Journal $journal): array
    {
        $totals = $journal->totals();

        return [
            'id' => (int) $journal->id,
            'posted_on' => $journal->posted_on?->toDateString(),
            'reference' => $journal->reference,
            'memo' => $journal->memo,
            'status' => $journal->status,
            'source' => $journal->source,
            'reverses_journal_id' => $journal->reverses_journal_id === null ? null : (int) $journal->reverses_journal_id,
            'debit_total' => $totals['debit'],
            'credit_total' => $totals['credit'],
            'is_balanced' => $journal->isBalanced(),
            'lines' => $journal->relationLoaded('lines')
                ? $journal->lines->map(static fn (JournalLine $line): array => [
                    'account_id' => (int) $line->account_id,
                    'account_code' => $line->account?->code,
                    'account_name' => $line->account?->name,
                    'debit' => (int) $line->debit,
                    'credit' => (int) $line->credit,
                    'memo' => $line->memo,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function bankAccount(BankAccount $account): array
    {
        return [
            'id' => (int) $account->id,
            'name' => $account->name,
            'bank_name' => $account->bank_name,
            'account_number_tail' => $account->account_number === null
                ? null
                : substr((string) $account->account_number, -4),
            'kind' => $account->kind,
            'account_id' => $account->account_id === null ? null : (int) $account->account_id,
            'wallet_user_id' => $account->wallet_user_id === null ? null : (int) $account->wallet_user_id,
            'opening_balance' => (int) $account->opening_balance,
            'currency' => $account->currency,
            'is_default' => (bool) $account->is_default,
            'status' => $account->status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function bankTransaction(BankTransaction $row): array
    {
        return [
            'id' => (int) $row->id,
            'bank_account_id' => (int) $row->bank_account_id,
            'occurred_on' => $row->occurred_on?->toDateString(),
            'description' => $row->description,
            'reference' => $row->reference,
            'amount' => (int) $row->amount,
            'source' => $row->source,
            'external_id' => $row->external_id,
            'status' => $row->status,
            'matched_document_id' => $row->matched_document_id === null ? null : (int) $row->matched_document_id,
            'matched_party_id' => $row->matched_party_id === null ? null : (int) $row->matched_party_id,
            'rule_id' => $row->rule_id === null ? null : (int) $row->rule_id,
        ];
    }

    /**
     * A banking rule as the screen reads it. The conditions come back exactly as
     * they were written, because a rule a merchant cannot re-read is a rule they
     * cannot trust.
     *
     * @return array<string, mixed>
     */
    public static function bankRule(BankRule $rule): array
    {
        return [
            'id' => (int) $rule->id,
            'name' => $rule->name,
            'bank_account_id' => $rule->bank_account_id === null ? null : (int) $rule->bank_account_id,
            'bank_account' => $rule->bankAccount?->name,
            'match_all' => (bool) $rule->match_all,
            'conditions' => array_map(
                static fn (array $condition): array => [
                    'field' => (string) ($condition['field'] ?? ''),
                    'operator' => (string) ($condition['operator'] ?? ''),
                    'value' => $condition['value'] ?? null,
                    'value2' => $condition['value2'] ?? null,
                ],
                (array) ($rule->conditions ?? []),
            ),
            'action' => $rule->action,
            'account_id' => $rule->account_id === null ? null : (int) $rule->account_id,
            'account' => $rule->account?->name,
            'party_id' => $rule->party_id === null ? null : (int) $rule->party_id,
            'party' => $rule->party?->name,
            'priority' => (int) $rule->priority,
            'is_active' => (bool) $rule->is_active,
            'applied_count' => (int) $rule->applied_count,
            'last_applied_at' => $rule->last_applied_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function recurringRule(RecurringRule $rule): array
    {
        return [
            'id' => (int) $rule->id,
            'name' => $rule->name,
            'document_id' => $rule->document_id === null ? null : (int) $rule->document_id,
            'template_number' => $rule->template?->number,
            'template_total' => (int) ($rule->template?->grand_total ?? 0),
            'party' => $rule->template?->party?->name,
            'frequency' => $rule->frequency,
            'interval' => (int) $rule->interval,
            'start_on' => $rule->start_on?->toDateString(),
            'next_run_on' => $rule->next_run_on?->toDateString(),
            'end_on' => $rule->end_on?->toDateString(),
            'occurrences_limit' => $rule->occurrences_limit === null ? null : (int) $rule->occurrences_limit,
            'occurrences_run' => (int) $rule->occurrences_run,
            'auto_issue' => (bool) $rule->auto_issue,
            'status' => $rule->status,
            'last_run_on' => $rule->last_run_on?->toDateString(),
            'last_document' => $rule->lastDocument?->number,
        ];
    }

    /**
     * A portal link without any credential in it: the token is shown once when it
     * is minted and is never read back out of the database.
     *
     * @return array<string, mixed>
     */
    public static function portalLink(PortalLink $link): array
    {
        return [
            'id' => (int) $link->id,
            'party_id' => (int) $link->party_id,
            'party' => $link->party?->name,
            'label' => $link->label,
            'scopes' => array_values((array) ($link->scopes ?? [])),
            'expires_at' => $link->expires_at?->toIso8601String(),
            'revoked_at' => $link->revoked_at?->toIso8601String(),
            'last_seen_at' => $link->last_seen_at?->toIso8601String(),
            'seen_count' => (int) $link->seen_count,
            'is_live' => $link->isLive(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function partyBrief(?Party $party): ?array
    {
        return $party === null ? null : [
            'id' => (int) $party->id,
            'name' => $party->name,
            'kind' => $party->kind,
        ];
    }
}
