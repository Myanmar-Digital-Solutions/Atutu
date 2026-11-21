<?php

namespace App\Modules\Chat\Http\Controllers;

use App\Modules\Chat\Events\ConversationSettingsUpdated;
use App\Modules\Chat\Models\Conversation;
use App\Modules\Shared\Http\Concerns\BroadcastsSafely;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

class ConversationSettingsController extends Controller
{
    use BroadcastsSafely;

    public function update(Request $request, Conversation $conversation): JsonResponse
    {
        Gate::authorize('view', $conversation);

        $maxLength = max(100, (int) config('atutu.conversations.message_max_length', 4096));

        $validated = $request->validate([
            'muted_until' => ['sometimes', 'nullable', 'date'],
            'archived' => ['sometimes', 'boolean'],
            'pinned' => ['sometimes', 'boolean'],
            'draft' => ['sometimes', 'nullable', 'string', 'max:'.$maxLength],
        ]);

        $values = [];

        if ($request->exists('muted_until')) {
            $values['muted_until'] = $validated['muted_until'] === null
                ? null
                : Carbon::parse($validated['muted_until']);
        }

        if ($request->exists('archived')) {
            $values['archived_at'] = $validated['archived'] ? now() : null;
        }

        if ($request->exists('pinned')) {
            $values['pinned_at'] = $validated['pinned'] ? now() : null;
        }

        if ($request->exists('draft')) {
            $draft = trim((string) ($validated['draft'] ?? ''));
            $values['draft'] = $draft === '' ? null : $draft;
            $values['draft_updated_at'] = $draft === '' ? null : now();
        }

        $me = $request->user();

        if ($values !== []) {
            $conversation->participants()->updateExistingPivot($me->id, $values);
        }

        $pivot = $conversation->participants()->whereKey($me->id)->first()?->pivot;

        $settings = [
            'muted_until' => $this->iso($pivot?->muted_until),
            'archived' => $pivot?->archived_at !== null,
            'archived_at' => $this->iso($pivot?->archived_at),
            'pinned' => $pivot?->pinned_at !== null,
            'pinned_at' => $this->iso($pivot?->pinned_at),
            'draft' => $pivot?->draft,
            'draft_updated_at' => $this->iso($pivot?->draft_updated_at),
        ];

        $this->broadcastSafely(new ConversationSettingsUpdated(
            $me->id,
            $conversation->id,
            $settings,
        ));

        return response()->json([
            'conversation_id' => $conversation->id,
            'settings' => $settings,
        ]);
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }
}
