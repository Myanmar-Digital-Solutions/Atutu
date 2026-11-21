<?php

namespace App\Modules\Live\Http\Resources;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Services\LiveMatchService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The schedule card a browser draws before anybody has been allowed in.
 *
 * @mixin LiveMatch
 */
class LiveMatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $service = app(LiveMatchService::class);
        $state = $this->state();

        return [
            'id' => (int) $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'title_myanmar' => $this->title_myanmar,
            'sport' => $this->sport,
            'sport_label' => $service->sportLabel((string) $this->sport),
            'competition' => $this->competition,
            'stage' => $this->stage,
            'team_a' => $this->contestant_a,
            'team_b' => $this->contestant_b,
            'venue' => $this->venue,
            'city' => $this->city,
            'timezone' => $this->timezone,
            'starts_at' => optional($this->starts_at)->toIso8601String(),
            'ends_at' => optional($this->ends_at)->toIso8601String(),
            'broadcaster' => $this->broadcaster_name,
            'state' => $state,
            'live' => $state === LiveMatch::STATE_LIVE,
            'access' => $this->access ?? LiveMatch::ACCESS_FREE,
            'is_featured' => (bool) $this->is_featured,
            'views_count' => (int) $this->views_count,
            'event_slug' => $this->bookingEvent?->slug,
            // A result is public information; the feed address is not, and never
            // appears here — that is the per-viewer /live/{slug} call's job.
            'result' => $state === LiveMatch::STATE_RESULT || $state === LiveMatch::STATE_REPLAY
                ? $this->scoreLine()
                : null,
        ];
    }
}
