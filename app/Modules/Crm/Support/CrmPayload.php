<?php

namespace App\Modules\Crm\Support;

use App\Modules\Crm\Models\Activity;
use App\Modules\Crm\Models\Deal;
use App\Modules\Crm\Models\Lead;
use App\Modules\Crm\Models\LeadConversion;
use App\Modules\Crm\Models\LeadHistory;
use App\Modules\Crm\Models\Pipeline;
use App\Modules\Crm\Models\Stage;
use App\Modules\Crm\Services\LeadHistoryService;
use App\Modules\Suite\Models\SuiteMember;

/**
 * The JSON shape CRM hands out.
 *
 * Money leaves as whole ATT and nothing personal leaves at all: a lead's phone
 * and email travel to the screens that own the relationship, never as part of a
 * funnel, and a stage carries odds rather than anyone's opinion of a person.
 */
final class CrmPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function lead(Lead $lead): array
    {
        return [
            'id' => (int) $lead->id,
            'number' => $lead->number,
            'name' => $lead->name,
            'first_name' => $lead->first_name,
            'last_name' => $lead->last_name,
            'company' => $lead->company,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'mobile' => $lead->mobile,
            'website' => $lead->website,
            'source' => $lead->source,
            'status' => $lead->status,
            'industry' => $lead->industry,
            'country' => $lead->country,
            'state' => $lead->state,
            'city' => $lead->city,
            'address' => $lead->address,
            'rating' => (int) $lead->rating,
            'score' => (int) $lead->score,
            'annual_revenue' => (int) $lead->annual_revenue,
            'employees' => (int) $lead->employees,
            'value' => (int) $lead->value,
            'currency' => $lead->currency,
            'notes' => $lead->notes,
            'owner' => self::member($lead->owner),
            'party_id' => $lead->party_id === null ? null : (int) $lead->party_id,
            'converted_at' => $lead->converted_at?->toIso8601String(),
            'converted_by' => $lead->converted_by === null ? null : (int) $lead->converted_by,
            'qualified_at' => $lead->qualified_at?->toIso8601String(),
            'duplicate_of' => $lead->duplicate_of_lead_id === null ? null : (int) $lead->duplicate_of_lead_id,
            'is_converted' => $lead->isConverted(),
            'created_at' => $lead->created_at?->toIso8601String(),
        ];
    }

    /**
     * What a conversion made, kept beside the lead so a seller can see the
     * contact and the deal the lead turned into without opening two screens.
     *
     * @return array<string, mixed>|null
     */
    public static function conversion(?LeadConversion $conversion): ?array
    {
        if ($conversion === null) {
            return null;
        }

        return [
            'id' => (int) $conversion->id,
            'party_id' => $conversion->party_id === null ? null : (int) $conversion->party_id,
            'deal_id' => $conversion->deal_id === null ? null : (int) $conversion->deal_id,
            'by' => self::member($conversion->actor),
            'at' => $conversion->converted_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function history(LeadHistory $row): array
    {
        return LeadHistoryService::present($row);
    }

    /**
     * @return array<string, mixed>
     */
    public static function deal(Deal $deal): array
    {
        return [
            'id' => (int) $deal->id,
            'name' => $deal->name,
            'status' => $deal->status,
            'amount' => (int) $deal->amount,
            'currency' => $deal->currency,
            'probability' => (int) $deal->probability,
            'weighted_amount' => $deal->weightedAmount(),
            'expected_close_on' => $deal->expected_close_on?->toDateString(),
            'lost_reason' => $deal->lost_reason,
            'notes' => $deal->notes,
            'closed_at' => $deal->closed_at?->toIso8601String(),
            'pipeline' => self::pipelineBrief($deal->pipeline),
            'stage' => self::stage($deal->stage),
            'party' => $deal->party === null ? null : [
                'id' => (int) $deal->party->id,
                'name' => $deal->party->name,
                'kind' => $deal->party->kind,
            ],
            'lead' => $deal->lead === null ? null : [
                'id' => (int) $deal->lead->id,
                'name' => $deal->lead->name,
            ],
            'owner' => self::member($deal->owner),
            'document' => $deal->document === null ? null : [
                'id' => (int) $deal->document->id,
                'number' => $deal->document->number,
                'status' => $deal->document->status,
                'grand_total' => (int) $deal->document->grand_total,
                'balance' => (int) $deal->document->balance,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function stage(?Stage $stage): ?array
    {
        return $stage === null ? null : [
            'id' => (int) $stage->id,
            'name' => $stage->name,
            'position' => (int) $stage->position,
            'probability' => (int) $stage->probability,
            'is_won' => (bool) $stage->is_won,
            'is_lost' => (bool) $stage->is_lost,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function pipeline(Pipeline $pipeline): array
    {
        return self::pipelineBrief($pipeline) + [
            'description' => $pipeline->description,
            'stages' => $pipeline->relationLoaded('stages')
                ? $pipeline->stages->map(static fn (Stage $stage): array => self::stage($stage))->values()->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function activity(Activity $activity): array
    {
        return [
            'id' => (int) $activity->id,
            'kind' => $activity->kind,
            'title' => $activity->title,
            'notes' => $activity->notes,
            'due_at' => $activity->due_at?->toIso8601String(),
            'done_at' => $activity->done_at?->toIso8601String(),
            'is_overdue' => $activity->isOverdue(),
            'deal_id' => $activity->deal_id === null ? null : (int) $activity->deal_id,
            'lead_id' => $activity->lead_id === null ? null : (int) $activity->lead_id,
            'deal' => $activity->deal === null ? null : [
                'id' => (int) $activity->deal->id,
                'name' => $activity->deal->name,
            ],
            'lead' => $activity->lead === null ? null : [
                'id' => (int) $activity->lead->id,
                'name' => $activity->lead->name,
            ],
            'assignee' => self::member($activity->assignee),
            'created_at' => $activity->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function member(?SuiteMember $member): ?array
    {
        return $member === null ? null : [
            'id' => (int) $member->id,
            'name' => $member->user?->name,
            'role' => $member->role,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pipelineBrief(?Pipeline $pipeline): array
    {
        return [
            'id' => (int) $pipeline?->id,
            'name' => $pipeline?->name,
            'is_default' => (bool) $pipeline?->is_default,
        ];
    }
}
