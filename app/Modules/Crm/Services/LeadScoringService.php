<?php

namespace App\Modules\Crm\Services;

use App\Modules\Crm\Models\Lead;
use App\Modules\Suite\Models\SuiteWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * How warm a lead is, worked out rather than guessed.
 *
 * A seller's instinct is the best signal there is and it is also the one that
 * drifts: the leads on the top of today's list shape tomorrow's instinct. So the
 * score is computed from what is on the record — where it came from, whether it
 * can actually be reached, how big the company behind it is, how much the seller
 * thinks it is worth next to the other leads in this workspace, and the rating a
 * person gave it on purpose.
 *
 * Every part is a whole number out of 100 with the weight stated next to it, and
 * nothing here reads a model or an outside service: two leads with the same
 * record score the same, which is the only way a seller can argue with a score.
 */
class LeadScoringService
{
    /**
     * Where the lead came from, in points. A name that walked in or was sent over
     * by somebody who already buys has been vouched for; a form on the internet
     * has not.
     */
    public const SOURCE_WEIGHTS = [
        'referral' => 20,
        'walk_in' => 18,
        'exhibition' => 16,
        'market' => 14,
        'phone' => 12,
        'website' => 10,
        'google' => 10,
        'email_campaign' => 9,
        'advertisement' => 8,
        'facebook' => 7,
        'social' => 6,
        'other' => 5,
    ];

    public const MAX = 100;

    public const CONTACT_POINTS = 8;

    public const COMPANY_POINTS = 7;

    public const RATING_STEP = 6;

    public const SIZE_MAX = 15;

    public const VALUE_MAX = 25;

    /**
     * The score for one lead, as it would be stored.
     */
    public function score(SuiteWorkspace $workspace, Lead $lead, ?int $valueCeiling = null): int
    {
        $points = self::SOURCE_WEIGHTS[(string) $lead->source] ?? 5;

        if ($lead->email !== null && $lead->email !== '') {
            $points += self::CONTACT_POINTS;
        }

        if (($lead->phone !== null && $lead->phone !== '') || ($lead->mobile !== null && $lead->mobile !== '')) {
            $points += self::CONTACT_POINTS;
        }

        if ($lead->company !== null && $lead->company !== '') {
            $points += self::COMPANY_POINTS;
        }

        $points += max(0, min(Lead::MAX_RATING, (int) $lead->rating)) * self::RATING_STEP;
        $points += $this->sizePoints($lead);
        $points += $this->valuePoints($workspace, $lead, $valueCeiling);

        return max(0, min(self::MAX, $points));
    }

    /**
     * Re-score every lead in the workspace in one pass.
     *
     * The value comparison is a single aggregate the whole list shares, so it is
     * read once here rather than once per row; the rest of the arithmetic needs
     * only the row itself.
     *
     * @return int how many leads moved
     */
    public function recalculate(SuiteWorkspace $workspace, ?Lead $only = null): int
    {
        if ($only !== null) {
            $score = $this->score($workspace, $only, $this->valueCeiling($workspace));

            if ((int) $only->score === $score) {
                return 0;
            }

            $only->forceFill(['score' => $score])->save();

            return 1;
        }

        $ceiling = $this->valueCeiling($workspace);
        $moved = 0;

        Lead::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', Lead::STATUS_CONVERTED)
            ->chunkById(500, function ($leads) use ($workspace, $ceiling, &$moved): void {
                foreach ($leads as $lead) {
                    /** @var Lead $lead */
                    $score = $this->score($workspace, $lead, $ceiling);

                    if ((int) $lead->score !== $score) {
                        $lead->forceFill(['score' => $score])->save();
                        $moved++;
                    }
                }
            });

        return $moved;
    }

    /**
     * Bigger is worth chasing, up to a point: the steps are deliberately coarse
     * because nobody can defend a score that turned on four extra employees.
     */
    private function sizePoints(Lead $lead): int
    {
        $people = (int) $lead->employees;

        if ($people >= 500) {
            return self::SIZE_MAX;
        }

        if ($people >= 100) {
            return 12;
        }

        if ($people >= 25) {
            return 9;
        }

        if ($people >= 10) {
            return 6;
        }

        return $people > 0 ? 3 : 0;
    }

    /**
     * What the seller expects from this lead, measured against the richest lead
     * in the same workspace. An absolute figure would score a village shop and a
     * city chain on the same ruler.
     */
    private function valuePoints(SuiteWorkspace $workspace, Lead $lead, ?int $ceiling): int
    {
        $value = (int) $lead->value;

        if ($value <= 0) {
            return 0;
        }

        $ceiling = (int) ($ceiling ?? $this->valueCeiling($workspace));

        if ($ceiling <= 0) {
            return self::VALUE_MAX;
        }

        return (int) floor(min(1, $value / $ceiling) * self::VALUE_MAX);
    }

    private function valueCeiling(SuiteWorkspace $workspace): int
    {
        return (int) DB::connection('business')->table('crm_leads')
            ->where('workspace_id', $workspace->id)
            ->whereNull('deleted_at')
            ->max('value');
    }
}
