<?php

namespace App\Modules\Live\Platform;

use App\Modules\Live\Models\LiveMatch;
use App\Modules\Live\Services\LiveMatchService;
use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use Illuminate\Validation\Rule;

/**
 * The published answer to "what is on air right now?".
 *
 * An events page, a moments feed or the launcher wants the on-air rail without
 * importing the Live module's tables, and only published fixtures may ever appear.
 */
final class LiveNow implements CapabilityHandler
{
    public function capability(): string
    {
        return 'live.now';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sport' => ['nullable', 'string', Rule::in(LiveMatch::SPORTS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $limit = $request->int('limit', 5);
        $live = app(LiveMatchService::class);

        $onAir = LiveMatch::query()
            ->published()
            ->forSport($request->string('sport'))
            ->onAir()
            ->limit($limit)
            ->get();

        $next = LiveMatch::query()
            ->published()
            ->forSport($request->string('sport'))
            ->upcoming()
            ->limit(1)
            ->first();

        $row = static fn (LiveMatch $match): array => [
            'id' => (int) $match->id,
            'slug' => $match->slug,
            'title' => $match->title,
            'sport' => $match->sport,
            'sport_label' => $live->sportLabel($match->sport),
            'competition' => $match->competition,
            'state' => $match->state(),
            'broadcaster' => $match->broadcaster_name,
            'access' => $match->access ?? LiveMatch::ACCESS_FREE,
            'starts_at' => $match->starts_at?->toIso8601String(),
            'score' => $match->scoreLine(),
        ];

        return CapabilityResult::ok([
            'on_air' => $onAir->map($row)->all(),
            'next' => $next === null ? null : $row($next) + [
                'seconds_to_kickoff' => $next->secondsToKickoff(),
            ],
        ], $onAir->isEmpty() ? 'Nothing is on air right now.' : $onAir->count().' broadcast(s) on air.');
    }
}
