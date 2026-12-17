<?php

namespace App\Modules\Crm\Services;

use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Services\PartyService;
use App\Modules\Crm\Models\AssignmentRule;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadConversion;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Services\SequenceService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Turning a stranger into somebody the shop can invoice.
 *
 * A lead keeps everything a contact needs but has not earned yet. Converting it
 * writes one row into the Books party list, once: the same phone number cannot
 * become two customers, and a lead that has been converted reads as converted
 * ever after, however many times the button is pressed.
 *
 * Three things every save does besides storing what was typed. It takes the
 * lead's number from the workspace counter, so a list reads LD-0001, LD-0002 in
 * the order the work arrived and never hands a retired number to a new name. It
 * works the score out, so the warmest lead on the list is warm for a reason a
 * second person can check. And it writes what changed into the lead's history,
 * so "who turned this down?" has an answer that is not a guess.
 */
class LeadService
{
    public const NUMBER_PREFIX = 'LD-';

    public const SEQUENCE_KEY = 'crm.leads';

    /**
     * The fields a bulk action may move. Money, name and the identifiers a
     * duplicate check reads stay single-lead work on purpose: a seller selecting
     * forty rows is re-filing them, not re-pricing them.
     */
    public const BULK_FIELDS = [
        'status',
        'source',
        'owner_member_id',
        'rating',
        'industry',
        'country',
        'state',
        'city',
    ];

    public function __construct(
        private readonly PartyService $parties,
        private readonly DealService $deals,
        private readonly AutomationService $automations,
        private readonly CustomFieldService $customFields,
        private readonly LeadConfigService $config,
        private readonly LeadHistoryService $history,
        private readonly LeadScoringService $scoring,
        private readonly SequenceService $sequences,
        private readonly LeadDuplicateService $duplicates,
        private readonly AssignmentRuleService $assignment,
    ) {}

    /**
     * Create or edit a lead. `party_id` and `converted_at` are deliberately not
     * part of this form: only `convert()` writes them, so a conversion always
     * comes with the contact it made.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        array $attributes,
        ?Lead $lead = null,
        ?SuiteMember $actor = null,
        bool $allowDuplicate = false,
    ): Lead {
        $fields = $this->fields($workspace, $attributes, $lead);

        if ($lead === null) {
            $this->duplicates->assert($workspace, $fields, null, $allowDuplicate);

            $fields['workspace_id'] = $workspace->id;
            $fields['currency'] = $workspace->currencyCode();
            $fields['created_by'] = $actor?->id;
            $fields['number'] = $this->nextNumber($workspace);
            $fields['score'] = $this->scoring->score($workspace, new Lead($fields));

            // A lead nobody named an owner for goes wherever the queue says it
            // should; one a person chose keeps that choice. A rule that overrode a
            // hand-off would make the owner column something nobody trusts.
            $assigned = empty($fields['owner_member_id'])
                ? $this->assignment->pick($workspace, AssignmentRule::SUBJECT_LEAD, $fields)
                : null;

            if ($assigned !== null) {
                $fields['owner_member_id'] = $assigned['member_id'];
            }

            $created = Lead::query()->create($fields)->fresh();

            $this->history->record($workspace, $created, $actor, LeadHistory::ACTION_CREATED);

            if ($assigned !== null) {
                $this->history->record(
                    $workspace,
                    $created,
                    $actor,
                    LeadHistory::ACTION_ASSIGNED,
                    ['owner_member_id' => [null, $assigned['member_id']]],
                    'By assignment rule',
                );
            }

            $this->automations->record($workspace, SuiteSubjects::LEAD, (int) $created->id, true, $actor);

            return $created;
        }

        $this->customFields->assertAnswered($workspace, SuiteSubjects::LEAD, (int) $lead->id);

        if ($this->touchesIdentity($fields, $lead)) {
            $this->duplicates->assert($workspace, $fields, (int) $lead->id, $allowDuplicate);
        }

        $before = $this->tracked($lead);

        if ($lead->status !== Lead::STATUS_QUALIFIED
            && ($fields['status'] ?? $lead->status) === Lead::STATUS_QUALIFIED
            && $lead->qualified_at === null) {
            $fields['qualified_at'] = now();
        }

        $lead->fill($fields);
        $lead->forceFill(['score' => $this->scoring->score($workspace, $lead)]);
        $lead->save();
        $lead = $lead->fresh();

        $this->history->record(
            $workspace,
            $lead,
            $actor,
            LeadHistory::ACTION_UPDATED,
            $this->diff($before, $this->tracked($lead)),
        );
        $this->automations->record($workspace, SuiteSubjects::LEAD, (int) $lead->id, false, $actor);

        return $lead;
    }

    /**
     * Make the lead a customer, and — unless the merchant says otherwise — open
     * the deal that came in with it.
     *
     * The contact is either made here or picked from the contacts already in
     * Books, which is the whole point of converting rather than re-typing: the
     * lead's phone belongs to the customer that phone already reaches. Whichever
     * way it goes, one row lands in crm_lead_conversions naming the contact, the
     * deal and the person who did it, and the lead's own history is left where it
     * was — a converted lead keeps the record of being worked.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{lead: Lead, party: Party, deal: Deal|null, conversion: LeadConversion}
     */
    public function convert(
        SuiteWorkspace $workspace,
        Lead $lead,
        ?SuiteMember $actor,
        array $attributes = [],
    ): array {
        if ($lead->isConverted()) {
            throw ValidationException::withMessages([
                'lead' => [$lead->name.' is already a contact of this workspace.'],
            ]);
        }

        if (in_array($lead->status, [Lead::STATUS_UNQUALIFIED, Lead::STATUS_DUPLICATE], true)) {
            throw ValidationException::withMessages([
                'lead' => ['Qualify this lead before turning it into a contact.'],
            ]);
        }

        $existing = isset($attributes['party_id']) && $attributes['party_id'] !== null
            ? Party::query()->where('workspace_id', $workspace->id)->whereKey((int) $attributes['party_id'])->first()
            : null;

        if (isset($attributes['party_id']) && $attributes['party_id'] !== null && $existing === null) {
            throw ValidationException::withMessages([
                'party_id' => ["That contact is not one of this workspace's."],
            ]);
        }

        $fromStatus = (string) $lead->status;
        $fromParty = $lead->party_id === null ? null : (int) $lead->party_id;

        try {
            $result = BusinessSchema::transaction(function () use ($workspace, $lead, $actor, $attributes, $existing, $fromStatus, $fromParty): array {
                $party = $existing ?? $this->parties->save($workspace, [
                    'kind' => 'customer',
                    'name' => (string) ($attributes['name'] ?? $lead->name),
                    'company' => $attributes['company'] ?? $lead->company,
                    'email' => $attributes['email'] ?? $lead->email,
                    'phone' => $attributes['phone'] ?? $lead->phone,
                    'address' => $attributes['address'] ?? $lead->address,
                    'city' => $attributes['city'] ?? $lead->city,
                    'terms_days' => $attributes['terms_days'] ?? 0,
                    'notes' => $lead->notes,
                ], null, $actor);

                $lead->forceFill([
                    'status' => Lead::STATUS_CONVERTED,
                    'party_id' => $party->id,
                    'converted_at' => now(),
                    'converted_by' => $actor?->id,
                ])->save();

                $deal = ($attributes['create_deal'] ?? true)
                    ? $this->deals->save($workspace, [
                        'name' => (string) ($attributes['deal_name'] ?? ($lead->company ?: $lead->name)),
                        'amount' => (int) ($attributes['amount'] ?? $lead->value),
                        'party_id' => $party->id,
                        'lead_id' => $lead->id,
                        'owner_member_id' => $lead->owner_member_id,
                    ], null, $actor)
                    : null;

                $conversion = LeadConversion::query()->create([
                    'workspace_id' => $workspace->id,
                    'lead_id' => $lead->id,
                    'party_id' => $party->id,
                    'deal_id' => $deal?->id,
                    'actor_member_id' => $actor?->id,
                    'converted_at' => $lead->converted_at,
                ]);

                $this->history->record($workspace, $lead, $actor, LeadHistory::ACTION_CONVERTED, [
                    'status' => [$fromStatus, Lead::STATUS_CONVERTED],
                    'party_id' => [$fromParty, (int) $party->id],
                ], $existing === null ? 'Made '.$party->name : 'Joined to existing contact');

                return [
                    'lead' => $lead->fresh()->load('party', 'owner', 'conversion'),
                    'party' => $party,
                    'deal' => $deal,
                    'conversion' => $conversion,
                ];
            });
        } catch (QueryException $exception) {
            // The unique (workspace, lead) pair is the last word on a second
            // conversion: whatever raced in — a double click, a retried request,
            // a rule — one of them is refused here rather than twice stored.
            if ($this->isDuplicateConversion($exception)) {
                throw ValidationException::withMessages([
                    'lead' => ['This lead has already been converted.'],
                ]);
            }

            throw $exception;
        }

        $this->automations->record($workspace, SuiteSubjects::LEAD, (int) $lead->id, false, $actor);

        return $result;
    }

    /**
     * Hand a lead to somebody else, or to nobody.
     */
    public function assign(SuiteWorkspace $workspace, Lead $lead, mixed $ownerId, ?SuiteMember $actor = null): Lead
    {
        $before = (int) $lead->owner_member_id;
        $after = $this->member($workspace, $ownerId);

        $lead->forceFill(['owner_member_id' => $after])->save();
        $lead = $lead->fresh();

        $this->history->record($workspace, $lead, $actor, LeadHistory::ACTION_ASSIGNED, [
            'owner_member_id' => [$before === 0 ? null : $before, $after],
        ]);

        $this->automations->record($workspace, SuiteSubjects::LEAD, (int) $lead->id, false, $actor);

        return $lead;
    }

    /**
     * Take a lead off the list. The row stays, with its history, its notes and
     * its conversion record, because a deleted lead that took its evidence with
     * it is a lead nobody can account for.
     */
    public function remove(SuiteWorkspace $workspace, Lead $lead, ?SuiteMember $actor = null): Lead
    {
        $lead->delete();

        $this->history->record($workspace, $lead, $actor, LeadHistory::ACTION_DELETED, [], $lead->name);

        return $lead;
    }

    public function restore(SuiteWorkspace $workspace, Lead $lead, ?SuiteMember $actor = null): Lead
    {
        $lead->restore();

        $this->history->record($workspace, $lead->fresh(), $actor, LeadHistory::ACTION_RESTORED, [], $lead->name);

        return $lead->fresh();
    }

    /**
     * Move the score rule over a list: every lead re-scored against what the
     * workspace holds today, so a week of new big leads reorders the old ones.
     */
    public function rescore(SuiteWorkspace $workspace, ?Lead $lead = null, ?SuiteMember $actor = null): int
    {
        if ($lead === null) {
            return $this->scoring->recalculate($workspace);
        }

        $before = (int) $lead->score;
        $moved = $this->scoring->recalculate($workspace, $lead);
        $after = $lead->fresh();

        if ($moved > 0) {
            $this->history->record($workspace, $after, $actor, LeadHistory::ACTION_SCORED, [
                'score' => [$before, (int) $after->score],
            ]);
        }

        return $moved;
    }

    /**
     * Re-file a stack of leads in one go.
     *
     * Each row goes through the same save a single edit uses, so a bulk move
     * cannot slip past a validation one lead at a time would have caught. A row
     * that fails is reported rather than quietly skipped: a seller who thinks
     * forty leads moved wants to know which three did not, and why.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $attributes
     * @return array{updated: int, failed: list<array{id: int, name: string, reason: string}>}
     */
    public function bulkUpdate(
        SuiteWorkspace $workspace,
        array $ids,
        array $attributes,
        ?SuiteMember $actor = null,
    ): array {
        $fields = array_intersect_key($attributes, array_flip(self::BULK_FIELDS));

        if ($fields === []) {
            throw ValidationException::withMessages([
                'attributes' => ['Pick what to change: a status, a source, an owner, a rating or a location.'],
            ]);
        }

        [$found, $missing] = $this->partition($workspace, $ids);
        $updated = 0;
        $failed = $this->unreachable($missing);

        foreach ($found as $lead) {
            try {
                $this->save($workspace, $fields, $lead, $actor, true);
                $updated++;
            } catch (ValidationException $exception) {
                $failed[] = [
                    'id' => (int) $lead->id,
                    'name' => $lead->name,
                    'reason' => $this->reason($exception),
                ];
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /**
     * @param  list<int>  $ids
     * @return array{deleted: int, failed: list<array{id: int, name: string, reason: string}>}
     */
    public function bulkDelete(SuiteWorkspace $workspace, array $ids, ?SuiteMember $actor = null): array
    {
        [$found, $missing] = $this->partition($workspace, $ids);
        $deleted = 0;
        $failed = $this->unreachable($missing);

        foreach ($found as $lead) {
            try {
                $this->remove($workspace, $lead, $actor);
                $deleted++;
            } catch (ValidationException $exception) {
                $failed[] = ['id' => (int) $lead->id, 'name' => $lead->name, 'reason' => $this->reason($exception)];
            }
        }

        return ['deleted' => $deleted, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function fields(SuiteWorkspace $workspace, array $attributes, ?Lead $lead): array
    {
        $name = $this->name($attributes, $lead);

        $status = (string) ($attributes['status'] ?? $lead?->status ?? Lead::STATUS_NEW);
        $this->config->assert($workspace, LeadConfigService::STATUS, $status);

        if ($status === Lead::STATUS_CONVERTED && $lead?->party_id === null) {
            throw ValidationException::withMessages(['status' => ['Convert the lead to make it a contact.']]);
        }

        if ($lead !== null && $lead->isConverted() && $status !== Lead::STATUS_CONVERTED) {
            throw ValidationException::withMessages(['status' => ['A converted lead stays a contact.']]);
        }

        $source = (string) ($attributes['source'] ?? $lead?->source ?? 'other');
        $this->config->assert($workspace, LeadConfigService::SOURCE, $source);

        $value = $this->money(
            $workspace,
            $attributes['value'] ?? $lead?->value,
            'value',
            'The expected value is a whole '.Money::label($workspace->currencyCode()).' amount.',
        );
        $annualRevenue = $this->money($workspace, $attributes['annual_revenue'] ?? $lead?->annual_revenue, 'annual_revenue');

        $email = $this->email($attributes['email'] ?? $lead?->email);

        return [
            'name' => $name,
            'first_name' => $this->text($attributes['first_name'] ?? $lead?->first_name, 80),
            'last_name' => $this->text($attributes['last_name'] ?? $lead?->last_name, 80),
            'company' => $this->text($attributes['company'] ?? $lead?->company, 160),
            'email' => $email,
            'phone' => $this->phone($attributes['phone'] ?? $lead?->phone),
            'mobile' => $this->phone($attributes['mobile'] ?? $lead?->mobile),
            'website' => $this->website($attributes['website'] ?? $lead?->website),
            'industry' => $this->text($attributes['industry'] ?? $lead?->industry, 80),
            'country' => $this->text($attributes['country'] ?? $lead?->country, 80),
            'state' => $this->text($attributes['state'] ?? $lead?->state, 80),
            'city' => $this->text($attributes['city'] ?? $lead?->city, 80),
            'address' => $this->text($attributes['address'] ?? $lead?->address, 300),
            'rating' => $this->rating($attributes['rating'] ?? $lead?->rating),
            'employees' => $this->whole($attributes['employees'] ?? $lead?->employees),
            'source' => $source,
            'status' => $status,
            'value' => $value,
            'annual_revenue' => $annualRevenue,
            'notes' => $this->text($attributes['notes'] ?? $lead?->notes, 2000),
            'owner_member_id' => $this->member($workspace, $attributes['owner_member_id'] ?? $lead?->owner_member_id),
        ];
    }

    /**
     * A lead is saved under one name, however it was typed.
     *
     * A form collects a first and a last name because that is how a person is
     * addressed; every screen, filter and payload reads `name`, because that is
     * what a list is sorted by. Filling one from the other keeps the two from
     * disagreeing, which is the only way a lead ends up findable under a name the
     * seller never wrote.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function name(array $attributes, ?Lead $lead): string
    {
        $given = trim((string) ($attributes['name'] ?? $lead?->name ?? ''));

        if ($given === '' && (isset($attributes['first_name']) || isset($attributes['last_name']))) {
            $given = trim(trim((string) $attributes['first_name'] ?? '').' '.trim((string) $attributes['last_name'] ?? ''));
        }

        if (mb_strlen($given) < 2 || mb_strlen($given) > 160) {
            throw ValidationException::withMessages(['name' => ['A lead needs a name of 2 to 160 characters.']]);
        }

        return $given;
    }

    /**
     * @return array<string, mixed>
     */
    private function tracked(Lead $lead): array
    {
        return array_intersect_key($lead->getAttributes(), array_flip(LeadHistoryService::TRACKED));
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $field => $value) {
            $previous = $before[$field] ?? null;

            if ($this->same($previous, $value)) {
                continue;
            }

            $changes[$field] = [$previous, $value];
        }

        return $changes;
    }

    private function same(mixed $left, mixed $right): bool
    {
        $left = $left instanceof \DateTimeInterface ? $left->format('Y-m-d H:i:s') : $left;
        $right = $right instanceof \DateTimeInterface ? $right->format('Y-m-d H:i:s') : $right;

        return (string) ($left ?? '') === (string) ($right ?? '');
    }

    /**
     * Did this edit change the details a duplicate check reads? A seller fixing a
     * typo in an address should not be cross-examined about the list.
     *
     * @param  array<string, mixed>  $fields
     */
    private function touchesIdentity(array $fields, Lead $lead): bool
    {
        foreach (['email', 'phone', 'mobile', 'company', 'name'] as $field) {
            if (array_key_exists($field, $fields) && ! $this->same($lead->getAttribute($field), $fields[$field])) {
                return true;
            }
        }

        return false;
    }

    private function nextNumber(SuiteWorkspace $workspace): string
    {
        $next = $this->sequences->allocate(
            $workspace,
            self::SEQUENCE_KEY,
            fn (): int => $this->highestStored($workspace),
        );

        return self::NUMBER_PREFIX.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    private function highestStored(SuiteWorkspace $workspace): int
    {
        return Lead::query()
            ->withTrashed()
            ->where('workspace_id', $workspace->id)
            ->where('number', 'like', self::NUMBER_PREFIX.'%')
            ->pluck('number')
            ->reduce(
                static fn (int $carry, string $number): int => max(
                    $carry,
                    (int) substr($number, strlen(self::NUMBER_PREFIX)),
                ),
                0,
            );
    }

    private function isDuplicateConversion(QueryException $exception): bool
    {
        return $exception->getCode() === '23000'
            && str_contains($exception->getMessage(), 'crm_lead_conversions_workspace_lead_unique');
    }

    /**
     * The rows a bulk call may act on, and the ids it cannot.
     *
     * A selected row that is not this workspace's — an id typed by hand, a list
     * stale by a colleague's delete — is not quietly dropped: the caller is told
     * which numbers did not move, because the difference between "all forty" and
     * "thirty-nine" is the whole of a sales week.
     *
     * @param  list<int>  $ids
     * @return array{0: list<Lead>, 1: list<int>}
     */
    private function partition(SuiteWorkspace $workspace, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === [] || count($ids) > 200) {
            throw ValidationException::withMessages([
                'ids' => [count($ids) > 200
                    ? 'Two hundred leads at a time is the most this will move.'
                    : 'Choose the leads to change.'],
            ]);
        }

        $found = Lead::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        return [
            $found->all(),
            array_values(array_diff($ids, $found->pluck('id')->map(static fn ($id): int => (int) $id)->all())),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array{id: int, name: string, reason: string}>
     */
    private function unreachable(array $ids): array
    {
        return array_map(static fn (int $id): array => [
            'id' => $id,
            'name' => '',
            'reason' => 'No lead in this workspace answers to that number.',
        ], $ids);
    }

    private function reason(ValidationException $exception): string
    {
        return collect($exception->errors())->flatten()->first() ?? 'That change was refused.';
    }

    private function member(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $member = SuiteMember::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($member === null) {
            throw ValidationException::withMessages(['owner_member_id' => ['That person does not hold a seat here.']]);
        }

        return (int) $member->id;
    }

    private function money(SuiteWorkspace $workspace, mixed $value, string $field, ?string $wording = null): int
    {
        $value = (int) $value;

        if ($value < 0 || $value > 1_000_000_000_000) {
            throw ValidationException::withMessages([$field => [$wording ?? 'The amount is a whole '
                .Money::label($workspace->currencyCode()).' figure.']]);
        }

        return $value;
    }

    private function rating(mixed $value): int
    {
        $value = (int) $value;

        if ($value < 0 || $value > Lead::MAX_RATING) {
            throw ValidationException::withMessages([
                'rating' => ['A rating is between 0 and '.Lead::MAX_RATING.' stars.'],
            ]);
        }

        return $value;
    }

    private function whole(mixed $value): int
    {
        $value = (int) $value;

        if ($value < 0 || $value > 10_000_000) {
            throw ValidationException::withMessages(['employees' => ['That is not a number of people.']]);
        }

        return $value;
    }

    private function email(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || mb_strlen($value) > 160) {
            throw ValidationException::withMessages(['email' => ['That email address does not read as one.']]);
        }

        return mb_strtolower($value);
    }

    private function phone(mixed $value): ?string
    {
        $value = preg_replace('/[^\d+]/', '', (string) $value) ?? '';

        return $value === '' ? null : mb_substr($value, 0, 40);
    }

    private function website(mixed $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (mb_strlen($value) > 160 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw ValidationException::withMessages(['website' => ['A website needs to read as a web address.']]);
        }

        return $value;
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
