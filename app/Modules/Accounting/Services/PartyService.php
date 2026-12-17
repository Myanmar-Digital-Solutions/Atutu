<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Journal;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Models\TaxRate;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Users\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Who the money comes from and goes to.
 *
 * A party is master data for the workspace: contacts are keyed by an optional
 * stable `identifier` so a repeated import updates instead of duplicating, and an
 * opening balance is a real posting rather than a number printed on a report.
 */
class PartyService
{
    public function __construct(
        private readonly JournalService $journals,
        private readonly ChartOfAccounts $chart,
        private readonly CustomFieldService $customFields,
    ) {}

    /**
     * Create or update a contact.
     *
     * `opening_balance` is read from the point of view of the workspace: positive
     * means the contact still owes, negative means they are owed. It posts once,
     * when the contact is created, and never moves again.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(SuiteWorkspace $workspace, array $attributes, ?Party $party = null, ?SuiteMember $actor = null): Party
    {
        $isNew = $party === null;
        $fields = $this->fields($workspace, $attributes, $party);
        $opening = $isNew ? (int) $fields['opening_balance'] : 0;

        return BusinessSchema::transaction(function () use ($workspace, $party, $isNew, $fields, $opening, $actor): Party {
            if ($isNew) {
                $created = Party::query()->create($fields);

                if ($opening !== 0) {
                    $this->postOpening($workspace, $created, $opening, $actor?->user_id);
                }

                return $created->fresh();
            }

            // An inherited balance is already in the ledger; editing the contact must not.
            unset($fields['opening_balance']);
            $this->customFields->assertAnswered($workspace, SuiteSubjects::PARTY, (int) $party->id);

            $party->fill($fields)->save();

            return $party->fresh();
        });
    }

    /**
     * Retire a contact. Money still owed keeps the record alive, because the
     * ledger it belongs to cannot be filed away.
     */
    public function archive(SuiteWorkspace $workspace, Party $party): Party
    {
        $open = Document::query()
            ->where('workspace_id', $workspace->id)
            ->where('party_id', $party->id)
            ->open()
            ->where('balance', '>', 0)
            ->exists();

        if ($open) {
            throw ValidationException::withMessages([
                'party' => [$party->name.' still has unpaid documents. Settle or credit them first.'],
            ]);
        }

        $party->forceFill(['status' => Party::STATUS_ARCHIVED])->save();

        return $party->fresh();
    }

    /**
     * What each contact still owes (`in`) and is owed (`out`).
     *
     * @return array<int, array{in: int, out: int}>
     */
    public function openBalances(SuiteWorkspace $workspace): array
    {
        $rows = Document::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('kind', [...Document::RECEIVABLE_KINDS, ...Document::PAYABLE_KINDS])
            ->open()
            ->where('balance', '>', 0)
            ->whereNotNull('party_id')
            ->groupBy('party_id', 'kind')
            ->selectRaw('party_id, kind, coalesce(sum(balance), 0) as total')
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $key = (int) $row->party_id;
            $balances[$key] ??= ['in' => 0, 'out' => 0];
            $balances[$key][in_array($row->kind, Document::RECEIVABLE_KINDS, true) ? 'in' : 'out'] += (int) $row->total;
        }

        return $balances;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function fields(SuiteWorkspace $workspace, array $attributes, ?Party $party): array
    {
        $kind = (string) ($attributes['kind'] ?? $party?->kind ?? Party::KIND_CUSTOMER);

        if (! in_array($kind, Party::KINDS, true)) {
            throw ValidationException::withMessages(['kind' => ['A contact is a customer, a vendor or both.']]);
        }

        $name = trim((string) ($attributes['name'] ?? $party?->name ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['A contact needs a name.']]);
        }

        $email = $this->text($attributes['email'] ?? $party?->email, 160);

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['email' => ['That email address is not valid.']]);
        }

        $identifier = $this->text($attributes['identifier'] ?? $party?->identifier, 60);

        if ($identifier !== null && Party::query()
            ->where('workspace_id', $workspace->id)
            ->where('identifier', $identifier)
            ->when($party !== null, fn ($query) => $query->whereKeyNot($party->id))
            ->exists()) {
            throw ValidationException::withMessages(['identifier' => ['Another contact already uses '.$identifier.'.']]);
        }

        $terms = (int) ($attributes['terms_days'] ?? $party?->terms_days ?? 0);

        if ($terms < 0 || $terms > 365) {
            throw ValidationException::withMessages(['terms_days' => ['Payment terms run from 0 to 365 days.']]);
        }

        $status = (string) ($attributes['status'] ?? $party?->status ?? Party::STATUS_ACTIVE);

        if (! in_array($status, [Party::STATUS_ACTIVE, Party::STATUS_ARCHIVED], true)) {
            throw ValidationException::withMessages(['status' => ['A contact is active or archived.']]);
        }

        return [
            'workspace_id' => $workspace->id,
            'kind' => $kind,
            'identifier' => $identifier,
            'name' => mb_substr($name, 0, 160),
            'company' => $this->text($attributes['company'] ?? $party?->company, 160),
            'tax_registration_number' => $this->text($attributes['tax_registration_number'] ?? $party?->tax_registration_number, 60),
            'phone' => $this->text($attributes['phone'] ?? $party?->phone, 40),
            'email' => $email,
            'address' => $this->text($attributes['address'] ?? $party?->address, 300),
            'city' => $this->text($attributes['city'] ?? $party?->city, 80),
            'user_id' => $this->userId($attributes, $party),
            'tax_rate_id' => $this->taxRateId($workspace, $attributes, $party),
            'terms_days' => $terms,
            'opening_balance' => (int) ($attributes['opening_balance'] ?? 0),
            'currency' => $workspace->currencyCode(),
            'status' => $status,
            'notes' => $this->text($attributes['notes'] ?? $party?->notes, 2000),
        ];
    }

    /**
     * The inherited debt, posted as the very first thing in the workspace's books.
     */
    private function postOpening(SuiteWorkspace $workspace, Party $party, int $opening, ?int $userId): void
    {
        $chart = $this->chart->ensure($workspace);
        $amount = abs($opening);
        $control = $opening > 0 ? $chart[ChartOfAccounts::RECEIVABLE] : $chart[ChartOfAccounts::PAYABLE];

        $lines = $opening > 0
            ? [
                ['account' => $control, 'debit' => $amount, 'memo' => 'Opening balance', 'party' => $party],
                ['account' => $chart[ChartOfAccounts::OPENING_EQUITY], 'credit' => $amount, 'memo' => 'Opening balance'],
            ]
            : [
                ['account' => $chart[ChartOfAccounts::OPENING_EQUITY], 'debit' => $amount, 'memo' => 'Opening balance'],
                ['account' => $control, 'credit' => $amount, 'memo' => 'Opening balance', 'party' => $party],
            ];

        $this->journals->post($workspace, [
            'posted_on' => now()->startOfDay(),
            'reference' => 'OPEN-'.$party->id,
            'memo' => 'Opening balance · '.$party->name,
            'source' => Journal::SOURCE_OPENING,
            'source_key' => 'party-'.$party->id,
            'created_by' => $userId,
        ], $lines);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function taxRateId(SuiteWorkspace $workspace, array $attributes, ?Party $party): ?int
    {
        if ($party !== null && ! array_key_exists('tax_rate_id', $attributes)) {
            return $party->tax_rate_id === null ? null : (int) $party->tax_rate_id;
        }

        $id = (int) ($attributes['tax_rate_id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        if (TaxRate::query()->where('workspace_id', $workspace->id)->whereKey($id)->doesntExist()) {
            throw ValidationException::withMessages(['tax_rate_id' => ['No such tax rate in this workspace.']]);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function userId(array $attributes, ?Party $party): ?int
    {
        if ($party !== null && ! array_key_exists('user_id', $attributes)) {
            return $party->user_id === null ? null : (int) $party->user_id;
        }

        $id = (int) ($attributes['user_id'] ?? 0);

        if ($id <= 0) {
            return null;
        }

        if (User::query()->whereKey($id)->doesntExist()) {
            throw ValidationException::withMessages(['user_id' => ['No Atutu account has that id.']]);
        }

        return $id;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
