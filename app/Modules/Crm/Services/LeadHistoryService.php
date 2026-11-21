<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Suite\Models\SuiteMember;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Wallet\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * The evidence a lead was changed, written by the save rather than by a person.
 *
 * A seller who finds a lead sitting in “Unqualified” is entitled to know who put
 * it there and what it said before. So every field that carries meaning is
 * diffed on save and one line is written per field: the words a human reads, not
 * the ids and codes behind them, because an audit trail nobody can read is a
 * second table nobody checks.
 *
 * The suite activity trail stays where the conversations are. This table only
 * ever answers what changed.
 */
class LeadHistoryService
{
    /**
     * The fields worth a line of history. Notes are deliberately absent: a note
     * is prose a seller edits, and diffing prose produces a trail no one reads.
     *
     * @var list<string>
     */
    public const TRACKED = [
        'name',
        'first_name',
        'last_name',
        'company',
        'email',
        'phone',
        'mobile',
        'website',
        'source',
        'status',
        'industry',
        'country',
        'state',
        'city',
        'address',
        'rating',
        'score',
        'annual_revenue',
        'employees',
        'value',
        'owner_member_id',
        'duplicate_of_lead_id',
    ];

    public function __construct(private readonly LeadConfigService $config) {}

    /**
     * One line per changed field, or one line for the event when nothing did.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    public function record(
        SuiteWorkspace $workspace,
        Lead $lead,
        ?SuiteMember $actor,
        string $action,
        array $changes = [],
        ?string $notes = null,
    ): void {
        $rows = [];
        $now = now();

        foreach ($changes as $field => $pair) {
            $before = $this->readable($workspace, $lead, $field, $pair[0] ?? null);
            $after = $this->readable($workspace, $lead, $field, $pair[1] ?? null);

            if ($before === $after) {
                continue;
            }

            $rows[] = [
                'workspace_id' => $workspace->id,
                'lead_id' => $lead->id,
                'actor_member_id' => $actor?->id,
                'action' => $action,
                'field' => $field,
                'old_value' => $before === null ? null : mb_substr($before, 0, 300),
                'new_value' => $after === null ? null : mb_substr($after, 0, 300),
                'notes' => $notes === null ? null : mb_substr($notes, 0, 300),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            $rows[] = [
                'workspace_id' => $workspace->id,
                'lead_id' => $lead->id,
                'actor_member_id' => $actor?->id,
                'action' => $action,
                'field' => null,
                'old_value' => null,
                'new_value' => null,
                'notes' => $notes === null ? null : mb_substr($notes, 0, 300),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        LeadHistory::query()->insert($rows);
    }

    /**
     * @return Collection<int, LeadHistory>
     */
    public function for(SuiteWorkspace $workspace, Lead $lead, int $limit = 100): Collection
    {
        return LeadHistory::query()
            ->where('workspace_id', $workspace->id)
            ->where('lead_id', $lead->id)
            ->with('actor.user')
            ->latest('id')
            ->limit(max(1, min($limit, 500)))
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(LeadHistory $row): array
    {
        return [
            'id' => (int) $row->id,
            'action' => $row->action,
            'field' => $row->field,
            'field_label' => $row->field === null ? null : self::fieldLabel((string) $row->field),
            'from' => $row->old_value,
            'to' => $row->new_value,
            'notes' => $row->notes,
            'actor' => $row->actor === null ? null : [
                'id' => (int) $row->actor->id,
                'name' => $row->actor->user?->name,
            ],
            'at' => $row->created_at?->toIso8601String(),
        ];
    }

    /**
     * The value as a person would say it out loud.
     */
    private function readable(SuiteWorkspace $workspace, Lead $lead, string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'source' => $this->config->label($workspace, LeadConfigService::SOURCE, (string) $value),
            'status' => $this->config->label($workspace, LeadConfigService::STATUS, (string) $value),
            'owner_member_id', 'created_by' => SuiteMember::query()
                ->whereKey((int) $value)->with('user')->get()->first()?->user?->name ?? 'Somebody no longer here',
            'duplicate_of_lead_id' => 'Lead #'.(int) $value,
            'annual_revenue' => Money::price((int) $value, $lead->currency),
            'value' => Money::price((int) $value, $lead->currency),
            'rating' => (int) $value.'/'.Lead::MAX_RATING,
            'score' => (string) (int) $value,
            'employees' => (int) $value > 0 ? (string) (int) $value : null,
            default => mb_substr(trim((string) $value), 0, 300),
        };
    }

    private static function fieldLabel(string $field): string
    {
        return ucwords(str_replace('_', ' ', $field));
    }
}
