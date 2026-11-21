<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Document;
use App\Modules\Accounting\Models\DocumentItem;
use App\Modules\Accounting\Models\RecurringRule;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recurring documents: one template, billed again and again.
 *
 * A run copies the template's lines into a brand new document rather than
 * re-issuing the old one, so every period keeps its own number, its own journal
 * and its own payment. The rule then holds only a date.
 *
 * Missed periods collapse into one bill. A rule switched on after four months
 * away should not silently produce four invoices nobody approved; the merchant
 * sees one dated at the oldest unpaid period and raises the rest on purpose.
 */
class RecurringService
{
    private const MAX_CATCH_UP = 400;

    public function __construct(
        private readonly DocumentService $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function save(
        SuiteWorkspace $workspace,
        ?SuiteMember $actor,
        array $attributes,
        ?RecurringRule $rule = null,
    ): RecurringRule {
        $template = Document::query()
            ->where('workspace_id', $workspace->id)
            ->whereKey((int) ($attributes['document_id'] ?? 0))
            ->first();

        if ($template === null) {
            throw ValidationException::withMessages(['document_id' => ['Choose the invoice or bill to repeat.']]);
        }

        if (! in_array($template->kind, [Document::KIND_INVOICE, Document::KIND_BILL], true)) {
            throw ValidationException::withMessages(['document_id' => ['Only an invoice or a bill can repeat — an estimate is a question, not a charge.']]);
        }

        $frequency = (string) ($attributes['frequency'] ?? RecurringRule::FREQUENCY_MONTHLY);

        if (! in_array($frequency, RecurringRule::FREQUENCIES, true)) {
            throw ValidationException::withMessages(['frequency' => ['Repeat daily, weekly, monthly or yearly.']]);
        }

        $start = $this->day($attributes['start_on'] ?? $rule?->start_on ?? $template->issue_date ?? now());
        $end = array_key_exists('end_on', $attributes)
            ? $this->dayOrNull($attributes['end_on'])
            : $rule?->end_on;

        if ($end !== null && $end->lt($start)) {
            throw ValidationException::withMessages(['end_on' => ['The last billing date cannot fall before the first.']]);
        }

        $limit = array_key_exists('occurrences_limit', $attributes)
            ? ($attributes['occurrences_limit'] === null || $attributes['occurrences_limit'] === ''
                ? null
                : max(1, (int) $attributes['occurrences_limit']))
            : $rule?->occurrences_limit;

        $next = isset($attributes['next_run_on']) && $attributes['next_run_on'] !== ''
            ? $this->day($attributes['next_run_on'])
            : ($rule?->next_run_on ?? $start);

        return DB::transaction(function () use ($workspace, $actor, $attributes, $rule, $template, $frequency, $start, $end, $limit, $next): RecurringRule {
            $row = $rule ?? new RecurringRule;

            $row->fill([
                'workspace_id' => $workspace->id,
                'document_id' => $template->id,
                'name' => $this->text($attributes['name'] ?? $row->name) ?? $template->number,
                'frequency' => $frequency,
                'interval' => max(1, min(60, (int) ($attributes['interval'] ?? $row->interval ?? 1))),
                'start_on' => $start,
                'next_run_on' => $next,
                'end_on' => $end,
                'occurrences_limit' => $limit,
                'auto_issue' => (bool) ($attributes['auto_issue'] ?? $row->auto_issue ?? true),
                'status' => (string) ($attributes['status'] ?? $row->status ?? RecurringRule::STATUS_ACTIVE),
            ]);

            if (! in_array($row->status, RecurringRule::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => ['A rule is active, paused or finished.']]);
            }

            if ($row->created_by === null) {
                $row->created_by = $actor?->user_id;
            }

            $row->save();

            return $row->fresh()->load('template.party', 'lastDocument');
        });
    }

    public function setStatus(RecurringRule $rule, string $status): RecurringRule
    {
        if (! in_array($status, RecurringRule::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => ['A rule is active, paused or finished.']]);
        }

        if ($rule->status === RecurringRule::STATUS_FINISHED && $status === RecurringRule::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['status' => ['A finished rule needs a new run date before it can bill again.']]);
        }

        $rule->forceFill(['status' => $status])->save();

        return $rule->fresh();
    }

    /**
     * Bill this rule now, whatever the calendar says.
     *
     * @return array{rule: RecurringRule, document: Document|null, reason: string|null}
     */
    public function run(SuiteWorkspace $workspace, ?SuiteMember $actor, RecurringRule $rule, ?Carbon $asAt = null): array
    {
        $asAt = ($asAt ?? now())->copy()->startOfDay();

        if ($rule->status === RecurringRule::STATUS_FINISHED) {
            return $this->outcome($rule, null, 'This rule has already finished.');
        }

        $template = Document::query()->where('workspace_id', $workspace->id)->find($rule->document_id);

        if ($template === null) {
            return $this->outcome($rule, null, 'The document this rule repeats no longer exists.');
        }

        $on = $rule->next_run_on !== null && $rule->next_run_on->lte($asAt)
            ? $rule->next_run_on->copy()
            : $asAt->copy();

        $document = DB::transaction(function () use ($workspace, $actor, $rule, $template, $on, $asAt): Document {
            // The template's own payment window is what repeats: a 30-day invoice
            // stays a 30-day invoice in April whether or not it was written in March.
            $terms = max(0, (int) ($template->party?->terms_days ?? 0));

            if ($terms === 0 && $template->due_date !== null && $template->issue_date !== null) {
                $terms = max(0, (int) $template->issue_date->diffInDays($template->due_date));
            }

            $document = $this->documents->create($workspace, $actor, [
                'kind' => $template->kind,
                'party_id' => $template->party_id,
                'issue_date' => $on->toDateString(),
                'due_date' => $template->due_date === null && $terms === 0
                    ? null
                    : $on->copy()->addDays($terms)->toDateString(),
                'reference' => $template->number,
                'discount' => (int) $template->discount,
                'notes' => $template->notes,
            ], $template->items->map(static fn (DocumentItem $item): array => [
                'item_id' => $item->item_id,
                'description' => $item->description,
                'unit' => $item->unit,
                'quantity' => (float) $item->quantity,
                'unit_price' => (int) $item->unit_price,
                'tax_rate_id' => $item->tax_rate_id,
                'expense_account_id' => $item->expense_account_id,
            ])->all());

            $document = $rule->auto_issue
                ? $this->documents->issue($workspace, $document, $actor?->user_id)
                : $document;

            $next = $this->nextAfter($rule, $on, $asAt);
            $runs = (int) $rule->occurrences_run + 1;
            $limit = (int) $rule->occurrences_limit;

            $finished = $limit > 0 && $runs >= $limit;

            if ($rule->end_on !== null) {
                $finished = $finished || $next->gt($rule->end_on);
            }

            $rule->forceFill([
                'occurrences_run' => $runs,
                'last_run_on' => $on,
                'last_document_id' => $document->id,
                'next_run_on' => $next,
                'status' => $finished ? RecurringRule::STATUS_FINISHED : $rule->status,
            ])->save();

            return $document;
        });

        return $this->outcome($rule->fresh(), $document, null);
    }

    /**
     * Bill every rule that is due, across the suite.
     *
     * @return array{scanned: int, billed: int, drafts: int, failed: list<array<string, mixed>>, workspaces: int}
     */
    public function runDue(?Carbon $asAt = null, ?int $workspaceId = null, int $limit = 200): array
    {
        $asAt = ($asAt ?? now())->copy()->startOfDay();

        $rules = RecurringRule::query()
            ->with('template')
            ->where('status', RecurringRule::STATUS_ACTIVE)
            ->whereDate('next_run_on', '<=', $asAt->toDateString())
            ->when($workspaceId, fn ($query) => $query->where('workspace_id', (int) $workspaceId))
            ->orderBy('workspace_id')
            ->orderBy('next_run_on')
            ->orderBy('id')
            ->limit(max(1, min(2000, $limit)))
            ->get();

        $billed = 0;
        $drafts = 0;
        $failed = [];
        $workspaces = [];

        foreach ($rules as $rule) {
            $workspace = SuiteWorkspace::query()->find($rule->workspace_id);

            if ($workspace === null) {
                $failed[] = ['rule' => (int) $rule->id, 'reason' => 'Its workspace is gone.'];

                continue;
            }

            // One rule must not stop the sweep: a broken template is reported and
            // the rest of the tenants still get billed on time.
            try {
                $result = $this->run($workspace, $this->ownerMember($workspace), $rule, $asAt);
            } catch (\Throwable $error) {
                $failed[] = ['rule' => (int) $rule->id, 'reason' => mb_substr($error->getMessage(), 0, 200)];

                continue;
            }

            if ($result['document'] === null) {
                $failed[] = ['rule' => (int) $rule->id, 'reason' => $result['reason']];

                continue;
            }

            $workspaces[(int) $workspace->id] = true;
            $result['document']->status === Document::STATUS_DRAFT ? $drafts++ : $billed++;
        }

        return [
            'scanned' => $rules->count(),
            'billed' => $billed,
            'drafts' => $drafts,
            'failed' => $failed,
            'workspaces' => count($workspaces),
        ];
    }

    /**
     * The dates a rule would bill on, so a screen can show the plan before it
     * commits anybody to anything.
     *
     * @return list<string>
     */
    public function schedule(RecurringRule $rule, int $count = 6): array
    {
        $dates = [];
        $cursor = ($rule->next_run_on ?? now())->copy()->startOfDay();

        for ($i = 0; $i < max(1, min(24, $count)); $i++) {
            if ($rule->end_on !== null && $cursor->gt($rule->end_on)) {
                break;
            }

            $dates[] = $cursor->toDateString();
            $cursor = $rule->nextDateAfter($cursor);
        }

        return $dates;
    }

    /**
     * Which rules are sitting overdue right now, for `--dry-run` and for the
     * screen that warns a merchant before a night's billing lands.
     *
     * @return list<array<string, mixed>>
     */
    public function scheduleDue(?Carbon $asAt = null, ?int $workspaceId = null): array
    {
        $asAt = ($asAt ?? now())->copy()->startOfDay();

        return RecurringRule::query()
            ->with('template.party')
            ->where('status', RecurringRule::STATUS_ACTIVE)
            ->whereDate('next_run_on', '<=', $asAt->toDateString())
            ->when($workspaceId, fn ($query) => $query->where('workspace_id', (int) $workspaceId))
            ->orderBy('workspace_id')
            ->orderBy('next_run_on')
            ->get()
            ->map(static fn (RecurringRule $rule): array => [
                'rule' => (int) $rule->id,
                'name' => $rule->name,
                'workspace' => (int) $rule->workspace_id,
                'next_run_on' => $rule->next_run_on?->toDateString(),
                'template' => $rule->template?->number,
                'amount' => (int) ($rule->template?->grand_total ?? 0),
                'will_issue' => (bool) $rule->auto_issue,
                'runs_left' => $rule->occurrences_limit === null
                    ? null
                    : max(0, (int) $rule->occurrences_limit - (int) $rule->occurrences_run),
            ])
            ->all();
    }

    /**
     * The first run date strictly after `$asAt`, stepping from the stored date so
     * the month-end anchor the merchant chose keeps its grip.
     */
    private function nextAfter(RecurringRule $rule, Carbon $billedOn, Carbon $asAt): Carbon
    {
        $next = $rule->nextDateAfter($billedOn);
        $steps = 0;

        while ($next->lte($asAt) && $steps < self::MAX_CATCH_UP) {
            $next = $rule->nextDateAfter($next);
            $steps++;
        }

        return $next;
    }

    /**
     * @return array{rule: RecurringRule, document: Document|null, reason: string|null}
     */
    private function outcome(RecurringRule $rule, ?Document $document, ?string $reason): array
    {
        return ['rule' => $rule, 'document' => $document, 'reason' => $reason];
    }

    private function ownerMember(SuiteWorkspace $workspace): ?SuiteMember
    {
        return SuiteMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('role', SuiteMember::ROLE_OWNER)
            ->orderBy('id')
            ->first();
    }

    private function day(mixed $value): Carbon
    {
        return $value instanceof Carbon
            ? $value->copy()->startOfDay()
            : Carbon::parse((string) $value)->startOfDay();
    }

    private function dayOrNull(mixed $value): ?Carbon
    {
        return $value === null || $value === '' ? null : $this->day($value);
    }

    private function text(mixed $value, int $max = 120): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
