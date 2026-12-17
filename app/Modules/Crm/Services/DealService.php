<?php

namespace App\Modules\Crm\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\Party;
use App\Modules\Accounting\Services\DocumentService;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Services\AutomationService;
use App\Modules\Suite\Services\CustomFieldService;
use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteSubjects;
use App\Modules\Wallet\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Working a deal, and what closing one means for the money.
 *
 * The stage decides the odds, never the form: a deal at Negotiation reads 80
 * because that is what the pipeline says. Winning is the only moment CRM reaches
 * for Books, and it reaches by writing an invoice — so revenue appears once, in
 * the ledger, with the deal named on it.
 */
class DealService
{
    public function __construct(
        private readonly PipelineService $pipelines,
        private readonly DocumentService $documents,
        private readonly AutomationService $automations,
        private readonly CustomFieldService $customFields,
        private readonly StageGateService $gates,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        array $attributes,
        ?Deal $deal = null,
        ?SuiteMember $actor = null,
    ): Deal {
        $name = trim((string) ($attributes['name'] ?? $deal?->name ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 160) {
            throw ValidationException::withMessages(['name' => ['A deal needs a name of 2 to 160 characters.']]);
        }

        $amount = (int) ($attributes['amount'] ?? $deal?->amount ?? 0);

        if ($amount <= 0 || $amount > 1_000_000_000_000) {
            throw ValidationException::withMessages(['amount' => ['The amount is what you expect to bill, in whole '
                .Money::label($workspace->currencyCode()).'.']]);
        }

        if ($deal !== null && ! $deal->isOpen()) {
            throw ValidationException::withMessages([
                'deal' => ['That deal is closed. Reopen it before editing it.'],
            ]);
        }

        $pipeline = $this->pipeline($workspace, $attributes['pipeline_id'] ?? $deal?->pipeline_id);

        $stage = match (true) {
            isset($attributes['stage_id']) => $this->pipelines->stage($pipeline, (int) $attributes['stage_id']),
            // A stage belongs to one pipeline, so moving a deal to another starts
            // it again at the top rather than carrying a stage that is not there.
            $deal !== null && (int) $deal->pipeline_id === (int) $pipeline->id => $deal->stage ?? $this->pipelines->firstStage($pipeline),
            default => $this->pipelines->firstStage($pipeline),
        };

        if ($stage->isExit()) {
            throw ValidationException::withMessages([
                'stage_id' => ['Close the deal with win or lose, not by editing its stage.'],
            ]);
        }

        $fields = [
            'workspace_id' => $workspace->id,
            'name' => $name,
            'pipeline_id' => $pipeline->id,
            'stage_id' => $stage->id,
            'probability' => (int) $stage->probability,
            'amount' => $amount,
            'currency' => $workspace->currencyCode(),
            'party_id' => $this->party($workspace, $attributes['party_id'] ?? $deal?->party_id),
            'lead_id' => $this->lead($workspace, $attributes['lead_id'] ?? $deal?->lead_id),
            'owner_member_id' => $this->member($workspace, $attributes['owner_member_id'] ?? $deal?->owner_member_id),
            'expected_close_on' => $this->date($attributes['expected_close_on'] ?? $deal?->expected_close_on),
            'notes' => $this->text($attributes['notes'] ?? $deal?->notes, 2000),
        ];

        if ($deal === null) {
            $fields['created_by'] = $actor?->id;

            $created = Deal::query()->create($fields)->fresh()->load('stage', 'party', 'pipeline');
            $this->automations->record($workspace, SuiteSubjects::DEAL, (int) $created->id, true, $actor);

            return $created;
        }

        unset($fields['currency']);
        $this->customFields->assertAnswered($workspace, SuiteSubjects::DEAL, (int) $deal->id);

        $deal->fill($fields)->save();
        $deal = $deal->fresh()->load('stage', 'party', 'pipeline');
        $this->automations->record($workspace, SuiteSubjects::DEAL, (int) $deal->id, false, $actor);

        return $deal;
    }

    /**
     * Walk the deal to another stage. An exit stage closes it, so the odds and
     * the outcome cannot disagree.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function move(
        SuiteWorkspace $workspace,
        Deal $deal,
        int $stageId,
        ?SuiteMember $actor = null,
        array $attributes = [],
    ): Deal {
        if (! $deal->isOpen()) {
            throw ValidationException::withMessages(['deal' => ['That deal is already '.$deal->status.'.']]);
        }

        $stage = $this->pipelines->stage($deal->pipeline, $stageId);

        if ($stage->isLost()) {
            return $this->lose($workspace, $deal, $attributes['reason'] ?? null, $actor);
        }

        if ($stage->isWon()) {
            return $this->win($workspace, $deal, $actor, $attributes);
        }

        // Read against the deal as the person filling the form says it will be, so
        // a seller who types the amount and the date into the move walks through
        // and one who drags a blank card across does not.
        $this->gates->assert($workspace, $deal, $stage, $actor, $attributes);

        $deal->forceFill([
            'stage_id' => $stage->id,
            'probability' => (int) $stage->probability,
        ] + $this->carried($workspace, $deal, $attributes))->save();

        $deal = $deal->fresh()->load('stage', 'party', 'document');

        // A stage move is the update a rule is most likely to care about — the
        // deal just reached Negotiation — so the automations are told, the same way
        // a save tells them.
        $this->automations->record($workspace, SuiteSubjects::DEAL, (int) $deal->id, false, $actor);

        return $deal;
    }

    /**
     * The fields a move may carry with it, so a board can ask for what a stage
     * demands without sending the seller back to the deal form.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function carried(SuiteWorkspace $workspace, Deal $deal, array $attributes): array
    {
        $fields = [];

        foreach (['amount', 'expected_close_on', 'notes'] as $key) {
            if (! array_key_exists($key, $attributes)) {
                continue;
            }

            $fields[$key] = match ($key) {
                'amount' => (int) $attributes[$key],
                'expected_close_on' => $this->date($attributes[$key]),
                default => $this->text($attributes[$key], 2000),
            };
        }

        if (array_key_exists('party_id', $attributes)) {
            $fields['party_id'] = $this->party($workspace, $attributes['party_id']);
        }

        if (array_key_exists('owner_member_id', $attributes)) {
            $fields['owner_member_id'] = $this->member($workspace, $attributes['owner_member_id']);
        }

        if (($fields['amount'] ?? (int) $deal->amount) <= 0) {
            unset($fields['amount']);
        }

        return $fields;
    }

    /**
     * Close as won, and bill it: the invoice is what puts the money in the books.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function win(
        SuiteWorkspace $workspace,
        Deal $deal,
        ?SuiteMember $actor,
        array $attributes = [],
    ): Deal {
        if (! $deal->isOpen()) {
            throw ValidationException::withMessages(['deal' => ['That deal is already '.$deal->status.'.']]);
        }

        $bill = (bool) ($attributes['bill'] ?? true);

        // Closing from the board may name the contact at the same moment, so the
        // deal is attached before the invoice is asked for.
        if (array_key_exists('party_id', $attributes)) {
            $deal->forceFill(['party_id' => $this->party($workspace, $attributes['party_id'])])->save();
        }

        if ($bill && $deal->party_id === null) {
            throw ValidationException::withMessages([
                'party_id' => ['Attach the contact this deal is with before winning and billing it.'],
            ]);
        }

        $stage = $deal->pipeline->stages()->where('is_won', true)->orderBy('position')->first();

        if ($stage === null) {
            throw ValidationException::withMessages(['pipeline' => ['That pipeline has no stage that means the deal was won.']]);
        }

        // The gate is read before anything is billed: a stage that demands an
        // amount and a contact refuses the close rather than invoicing first and
        // arguing afterwards.
        $this->gates->assert($workspace, $deal, $stage, $actor, $attributes);

        $won = BusinessSchema::transaction(function () use ($workspace, $deal, $actor, $attributes, $bill, $stage): Deal {
            $document = $bill ? $this->bill($workspace, $deal, $actor, $attributes) : null;

            $deal->forceFill([
                'stage_id' => $stage->id,
                'status' => Deal::STATUS_WON,
                'probability' => 100,
                'amount' => (int) ($attributes['amount'] ?? $deal->amount),
                'won_document_id' => $document?->id,
                'closed_at' => now(),
                'lost_reason' => null,
            ])->save();

            return $deal->fresh()->load('stage', 'party', 'document');
        });

        $this->automations->record($workspace, SuiteSubjects::DEAL, (int) $won->id, false, $actor);

        return $won;
    }

    /**
     * Close as lost. The reason is kept, because a funnel nobody can explain is
     * a funnel nobody trusts.
     */
    public function lose(SuiteWorkspace $workspace, Deal $deal, ?string $reason = null, ?SuiteMember $actor = null): Deal
    {
        if (! $deal->isOpen()) {
            throw ValidationException::withMessages(['deal' => ['That deal is already '.$deal->status.'.']]);
        }

        $stage = $deal->pipeline->stages()->where('is_lost', true)->orderBy('position')->first();

        if ($stage === null) {
            throw ValidationException::withMessages(['pipeline' => ['That pipeline has no stage that means the deal was lost.']]);
        }

        $this->gates->assert($workspace, $deal, $stage, $actor);

        $reason = trim((string) $reason);

        $deal->forceFill([
            'stage_id' => $stage->id,
            'status' => Deal::STATUS_LOST,
            'probability' => 0,
            'lost_reason' => $reason === '' ? null : mb_substr($reason, 0, 200),
            'closed_at' => now(),
        ])->save();

        $lost = $deal->fresh()->load('stage', 'party');

        $this->automations->record($workspace, SuiteSubjects::DEAL, (int) $lost->id, false, $actor);

        return $lost;
    }

    /**
     * Bring a closed deal back to a working stage. A deal that was billed cannot
     * be un-won quietly: the invoice has to be voided first, because it happened.
     */
    public function reopen(SuiteWorkspace $workspace, Deal $deal, int $stageId): Deal
    {
        if ($deal->isOpen()) {
            throw ValidationException::withMessages(['deal' => ['That deal is still open.']]);
        }

        $stage = $this->pipelines->stage($deal->pipeline, $stageId);

        if ($stage->isExit()) {
            throw ValidationException::withMessages(['stage_id' => ['Reopen a deal onto a working stage.']]);
        }

        $document = $deal->document;

        if ($document !== null && $document->status !== Document::STATUS_VOID) {
            throw ValidationException::withMessages([
                'deal' => ['Void the invoice '.$document->number.' before reopening this deal.'],
            ]);
        }

        $deal->forceFill([
            'stage_id' => $stage->id,
            'status' => Deal::STATUS_OPEN,
            'probability' => (int) $stage->probability,
            'won_document_id' => null,
            'lost_reason' => null,
            'closed_at' => null,
        ])->save();

        return $deal->fresh()->load('stage', 'party');
    }

    /**
     * The line the merchant will recognise: the deal, at its amount, taxed the
     * way that contact is normally taxed.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function bill(SuiteWorkspace $workspace, Deal $deal, ?SuiteMember $actor, array $attributes): Document
    {
        $party = Party::query()->where('workspace_id', $workspace->id)->find($deal->party_id);

        $document = $this->documents->create($workspace, $actor, [
            'kind' => Document::KIND_INVOICE,
            'party_id' => (int) $deal->party_id,
            'issue_date' => $attributes['issue_date'] ?? now(),
            'due_date' => $attributes['due_date'] ?? null,
            'reference' => 'Deal '.$deal->id,
            'notes' => $this->text($attributes['notes'] ?? null, 1000),
        ], [[
            'description' => $deal->name,
            'quantity' => 1,
            'unit_price' => (int) ($attributes['amount'] ?? $deal->amount),
            'tax_rate_id' => $party?->tax_rate_id,
        ]]);

        return $this->documents->issue($workspace, $document, $actor?->user_id);
    }

    private function pipeline(SuiteWorkspace $workspace, mixed $id): Pipeline
    {
        $id = (int) $id;

        $pipeline = $id > 0
            ? Pipeline::query()->where('workspace_id', $workspace->id)->whereKey($id)->first()
            : $this->pipelines->ensure($workspace);

        if ($pipeline === null) {
            throw ValidationException::withMessages(['pipeline_id' => ['No such pipeline in this workspace.']]);
        }

        return $pipeline;
    }

    private function party(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $party = Party::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($party === null) {
            throw ValidationException::withMessages(['party_id' => ['No such contact in this workspace.']]);
        }

        return (int) $party->id;
    }

    private function lead(SuiteWorkspace $workspace, mixed $id): ?int
    {
        $id = (int) $id;

        if ($id <= 0) {
            return null;
        }

        $lead = Lead::query()->where('workspace_id', $workspace->id)->whereKey($id)->first();

        if ($lead === null) {
            throw ValidationException::withMessages(['lead_id' => ['No such lead in this workspace.']]);
        }

        return (int) $lead->id;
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

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['expected_close_on' => ['That is not a date.']]);
        }
    }

    private function text(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
