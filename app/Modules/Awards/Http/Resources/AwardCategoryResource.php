<?php

namespace App\Modules\Awards\Http\Resources;

use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AwardCategory
 */
class AwardCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $revealed = $this->relationLoaded('edition') && ($this->edition?->isRevealed() ?? false);
        $liveCounts = (bool) config('atutu.awards.tally.live_counts', true);
        $round = $this->relationLoaded('rounds')
            ? $this->rounds->first(fn (AwardRound $row): bool => $row->kind === AwardRound::KIND_VOTE && $row->isOpen())
            : null;

        return [
            'id' => (int) $this->id,
            'edition_id' => (int) $this->award_edition_id,
            'slug' => $this->slug,
            'name' => $this->name,
            'name_myanmar' => $this->name_myanmar,
            'description' => $this->description,
            'icon' => $this->icon,
            'position' => (int) $this->position,
            'judging_mode' => $this->judging_mode,
            'accepts_votes' => $this->acceptsFanVotes(),
            'jury_weight' => $this->juryWeight(),
            'max_nominees' => (int) $this->max_nominees,
            'round' => $round === null ? null : [
                'id' => (int) $round->id,
                'kind' => $round->kind,
                'ends_at' => $round->ends_at?->toIso8601String(),
                'free_votes' => $round->freeAllowance(),
                'boost_allowed' => $round->pricesBoosts() && (bool) config('atutu.awards.boost.enabled', true),
                'votes_per_att' => (int) $round->votes_per_att,
            ],
            'nominees' => $this->whenLoaded(
                'nominees',
                fn (): array => $this->nominees
                    ->map(fn (AwardNominee $nominee): array => (new AwardNomineeResource($nominee, $revealed, $liveCounts))->resolve($request))
                    ->values()
                    ->all(),
            ),
        ];
    }
}
