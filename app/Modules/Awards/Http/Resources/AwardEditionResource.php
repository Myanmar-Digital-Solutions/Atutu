<?php

namespace App\Modules\Awards\Http\Resources;

use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardRound;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AwardEdition
 */
class AwardEditionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'title_myanmar' => $this->title_myanmar,
            'description' => $this->description,
            'year' => $this->year === null ? null : (int) $this->year,
            'cover_image_url' => $this->cover_image_url,
            'host_name' => $this->host_name,
            'broadcaster_name' => $this->broadcaster_name,
            'city' => $this->city,
            'status' => $this->status,
            'event_id' => $this->booking_event_id === null ? null : (int) $this->booking_event_id,
            // The second screen opens by slug, which is the one address a client has.
            'event_slug' => $this->whenLoaded('event', fn () => $this->event?->slug),
            'timings' => [
                'nominations_start' => $this->nomination_starts_at?->toIso8601String(),
                'nominations_end' => $this->nomination_ends_at?->toIso8601String(),
                'voting_start' => $this->voting_starts_at?->toIso8601String(),
                'voting_end' => $this->voting_ends_at?->toIso8601String(),
                'reveal_at' => $this->reveal_at?->toIso8601String(),
            ],
            'phase' => [
                'nominations_open' => $this->nominationsOpen(),
                'voting_open' => $this->votingOpen(),
                'revealed' => $this->isRevealed(),
            ],
            'nominating' => [
                'allowed' => $this->allow_member_nominations,
                'max_per_member' => (int) $this->max_nominations_per_member,
            ],
            // A season can run one vote window for every award instead of a round per
            // award, and the rules a fan reads have to say what that window costs and
            // allows. Only the season-wide row belongs here; an award with its own
            // round reports it on the category.
            'round' => $this->whenLoaded('rounds', function (): ?array {
                $round = $this->rounds->first(
                    fn (AwardRound $row): bool => $row->award_category_id === null
                        && $row->kind === AwardRound::KIND_VOTE
                        && $row->isOpen()
                );

                return $round === null ? null : [
                    'id' => (int) $round->id,
                    'ends_at' => $round->ends_at?->toIso8601String(),
                    'free_votes' => $round->freeAllowance(),
                    'boost_allowed' => $round->pricesBoosts() && (bool) config('atutu.awards.boost.enabled', true),
                    'votes_per_att' => (int) $round->votes_per_att,
                ];
            }),
            'rules' => $this->rules,
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'category_count' => $this->whenCounted('categories'),
        ];
    }
}
