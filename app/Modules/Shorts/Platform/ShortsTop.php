<?php

namespace App\Modules\Shorts\Platform;

use App\Modules\MiniApps\Platform\CapabilityRequest;
use App\Modules\MiniApps\Platform\CapabilityResult;
use App\Modules\MiniApps\Platform\Contracts\CapabilityHandler;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Support\ShortMedia;

/**
 * The published answer to "what is trending on Shorts right now?".
 *
 * A launcher tile, an event page or a promotion wants a clip to point at without
 * importing this module's tables — and a hidden, private or deleted clip must never
 * reach that list, because the caller has no way to enforce the audience rule.
 */
final class ShortsTop implements CapabilityHandler
{
    public function capability(): string
    {
        return 'shorts.top';
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'topic' => ['nullable', 'string', 'max:60'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function handle(CapabilityRequest $request): CapabilityResult
    {
        $limit = $request->int('limit', 5);
        $topic = $request->string('topic');

        $clips = Short::query()
            ->searchable()
            ->where('visibility', Short::VISIBILITY_PUBLIC)
            ->when($topic !== null, fn ($query) => $query->where('topic', $topic))
            ->orderByDesc('likes_count')
            ->orderByDesc('views_count')
            ->orderByDesc('id')
            ->limit($limit)
            ->with('creator:id,name,username,avatar_url')
            ->get();

        if ($clips->isEmpty()) {
            return CapabilityResult::ok(['clips' => []], 'No shorts are trending yet.');
        }

        $media = app(ShortMedia::class);

        return CapabilityResult::ok([
            'clips' => $clips->map(fn (Short $short): array => [
                'id' => (int) $short->id,
                'caption' => $short->caption,
                'topic' => $short->topic,
                'creator' => $short->creator?->displayName(),
                'creator_id' => (int) $short->user_id,
                'views_count' => (int) $short->views_count,
                'likes_count' => (int) $short->likes_count,
                'poster_url' => $media->posterUrlFor($short),
                'duration_seconds' => $short->duration_seconds,
            ])->all(),
        ], $clips->count().' trending short(s).');
    }
}
