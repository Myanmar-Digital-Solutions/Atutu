<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\Payment;
use App\Modules\Accounting\Models\PaymentAllocation;
use App\Modules\Accounting\Models\PortalLink;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * The customer's own window: their invoices, their payments, their balance.
 *
 * A portal link is scoped to one contact in one workspace and carries only read
 * rights. The token exists in the clear for one response and never again — the
 * row holds a digest, so a leaked table is not a leaked portal, and revoking is
 * a single column because there is nothing else to invalidate.
 */
class PortalService
{
    private const DEFAULT_VALID_DAYS = 90;

    /**
     * Mint a link. The clear token is returned once and is not recoverable.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{link: PortalLink, url: string, token: string}
     */
    public function issue(SuiteWorkspace $workspace, ?SuiteMember $actor, array $attributes): array
    {
        $party = Party::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) ($attributes['party_id'] ?? 0))
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        if (! $party->trades(Party::KIND_CUSTOMER)) {
            throw ValidationException::withMessages(['party_id' => [$party->name.' is only a '.$party->kind.'. A portal is a customer\'s window, not a vendor\'s.']]);
        }

        $scopes = $this->scopes($attributes['scopes'] ?? null);
        $days = (int) ($attributes['valid_days'] ?? self::DEFAULT_VALID_DAYS);

        if ($days < 1 || $days > 3650) {
            throw ValidationException::withMessages(['valid_days' => ['A link lasts between one day and ten years.']]);
        }

        $minted = PortalLink::mint();

        $link = PortalLink::query()->create([
            'workspace_id' => $workspace->id,
            'party_id' => $party->id,
            'label' => $this->text($attributes['label'] ?? null, 120),
            'token_hash' => $minted['hash'],
            'scopes' => $scopes,
            'expires_at' => now()->addDays($days)->endOfDay(),
            'created_by' => $actor?->user_id,
        ]);

        return [
            'link' => $link,
            'token' => $minted['link'],
            'url' => $this->url($minted['link']),
        ];
    }

    public function revoke(SuiteWorkspace $workspace, PortalLink $link, ?SuiteMember $actor): PortalLink
    {
        if ($link->revoked_at !== null) {
            return $link;
        }

        $link->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $actor?->user_id,
        ])->save();

        return $link->fresh();
    }

    /**
     * Trade a clear token for its link, and note that somebody looked.
     */
    public function resolve(string $token): ?PortalLink
    {
        $token = trim($token);

        if ($token === '' || mb_strlen($token) > 80) {
            return null;
        }

        $link = PortalLink::query()
            ->where('token_hash', PortalLink::hashOf($token))
            ->first();

        if ($link === null || ! $link->isLive()) {
            return null;
        }

        $link->forceFill([
            'last_seen_at' => now(),
            'seen_count' => (int) $link->seen_count + 1,
        ])->save();

        return $link;
    }

    /**
     * What the customer is allowed to see, and nothing about anyone else.
     *
     * @return array<string, mixed>
     */
    public function home(SuiteWorkspace $workspace, PortalLink $link): array
    {
        $party = Party::query()->where('workspace_id', $workspace->id)->find($link->party_id);

        if ($party === null) {
            throw ValidationException::withMessages(['link' => ['This contact no longer exists.']]);
        }

        $documents = $this->documents($workspace, $party);
        $balance = $this->balance($workspace, $party);

        return [
            'workspace' => [
                'name' => $workspace->name,
                'category' => $workspace->category,
            ],
            'contact' => [
                'name' => $party->name,
                'company' => $party->company,
            ],
            'link' => [
                'label' => $link->label,
                'scopes' => (array) $link->scopes,
                'expires_at' => $link->expires_at?->toIso8601String(),
            ],
            'balance' => $balance,
            'currency' => $workspace->currencyCode(),
            'documents' => $documents,
            'statement' => $link->sees(PortalLink::SCOPE_STATEMENT)
                ? $this->statement($workspace, $party, $documents)
                : null,
        ];
    }

    /**
     * The customer's own invoices and credit notes. Purchases the merchant made
     * from a vendor are a different story and never appear here.
     *
     * @return list<array<string, mixed>>
     */
    public function documents(SuiteWorkspace $workspace, Party $party): array
    {
        return Document::query()
            ->where('workspace_id', $workspace->id)
            ->where('party_id', $party->id)
            ->where('direction', Document::DIRECTION_IN)
            ->whereIn('kind', [Document::KIND_INVOICE, Document::KIND_RETAINER, Document::KIND_CREDIT_NOTE, Document::KIND_ESTIMATE])
            ->whereIn('status', [...Document::OPEN_STATUSES, Document::STATUS_PAID, Document::STATUS_VOID, Document::STATUS_ACCEPTED])
            ->whereNotNull('issue_date')
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->limit(120)
            ->get()
            ->map(static fn (Document $document): array => [
                'id' => (int) $document->id,
                'kind' => $document->kind,
                'number' => $document->number,
                'status' => $document->status,
                'issue_date' => $document->issue_date?->toDateString(),
                'due_date' => $document->due_date?->toDateString(),
                'grand_total' => (int) $document->grand_total,
                'amount_paid' => (int) $document->amount_paid,
                'balance' => (int) $document->balance,
                'is_overdue' => $document->isOverdue(),
            ])
            ->all();
    }

    /**
     * A running statement: what was charged, what was paid, what is owed.
     *
     * @param  list<array<string, mixed>>  $documents
     * @return array{from: string, to: string, opening: int, closing: int, rows: list<array<string, mixed>>}
     */
    public function statement(SuiteWorkspace $workspace, Party $party, array $documents): array
    {
        $payments = PaymentAllocation::query()
            ->with('payment')
            ->whereHas('payment', static fn ($query) => $query
                ->where('workspace_id', $workspace->id)
                ->where('party_id', $party->id)
                ->where('status', Payment::STATUS_RECORDED)
                ->where('kind', Payment::KIND_RECEIPT))
            ->get();

        $rows = [];

        foreach ($documents as $document) {
            // A running statement has to add up to the balance the ledger actually
            // holds: a void document was cancelled before it ever charged anybody,
            // and an accepted estimate is still only an offer until it becomes an
            // invoice. Both belong in the list of documents, neither is a line of
            // account.
            if (in_array($document['kind'], [Document::KIND_ESTIMATE], true) || $document['status'] === Document::STATUS_VOID) {
                continue;
            }

            $rows[] = [
                'on' => $document['issue_date'],
                'kind' => $document['kind'],
                'number' => $document['number'],
                'charge' => $document['kind'] === Document::KIND_CREDIT_NOTE ? 0 : max(0, (int) $document['grand_total']),
                'paid' => $document['kind'] === Document::KIND_CREDIT_NOTE ? (int) $document['grand_total'] : 0,
            ];
        }

        foreach ($payments as $allocation) {
            $payment = $allocation->payment;

            if ($payment === null || $payment->paid_on === null) {
                continue;
            }

            $rows[] = [
                'on' => $payment->paid_on->toDateString(),
                'kind' => 'payment',
                'number' => $payment->number,
                'charge' => 0,
                'paid' => (int) $allocation->amount,
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$a['on'], $a['number']] <=> [$b['on'], $b['number']]);

        $running = 0;

        foreach ($rows as $index => $row) {
            $running += (int) $row['charge'] - (int) $row['paid'];
            $rows[$index]['balance'] = $running;
        }

        $closing = $this->balance($workspace, $party);

        return [
            'from' => $rows === [] ? now()->toDateString() : $rows[0]['on'],
            'to' => now()->toDateString(),
            'opening' => max(0, $closing - $running),
            'closing' => $closing,
            'rows' => $rows,
        ];
    }

    /**
     * What the customer owes right now, credit notes already taken off.
     */
    public function balance(SuiteWorkspace $workspace, Party $party): int
    {
        return (int) Document::query()
            ->where('workspace_id', $workspace->id)
            ->where('party_id', $party->id)
            ->where('direction', Document::DIRECTION_IN)
            ->whereIn('kind', Document::RECEIVABLE_KINDS)
            ->whereIn('status', Document::OPEN_STATUSES)
            ->sum('balance');
    }

    /**
     * @return list<string>
     */
    private function scopes(mixed $scopes): array
    {
        $wanted = array_values(array_unique(array_map(
            static fn ($scope): string => (string) $scope,
            (array) ($scopes ?: [PortalLink::SCOPE_DOCUMENTS]),
        )));

        foreach ($wanted as $scope) {
            if (! in_array($scope, PortalLink::SCOPES, true)) {
                throw ValidationException::withMessages(['scopes' => ['A link may show documents or a statement.']]);
            }
        }

        return $wanted;
    }

    private function url(string $token): string
    {
        // The key rides in the query string rather than the path on purpose: the
        // API request logger records `$request->path()`, and a portal link is a
        // bearer credential that must not end up in a log file. The page it opens
        // holds no data either, so the link can be pasted into a chat without the
        // account travelling with it.
        return route('suite.portal.books', ['key' => $token]);
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
