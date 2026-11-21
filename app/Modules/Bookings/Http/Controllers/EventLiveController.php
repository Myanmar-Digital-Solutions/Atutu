<?php

namespace App\Modules\Bookings\Http\Controllers;

use App\Modules\Bookings\Events\LiveStreamCuePublished;
use App\Modules\Bookings\Http\Resources\BookingEventResource;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Bookings\Services\EventLiveService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EventLiveController extends Controller
{
    /**
     * What one viewer may watch right now. The playback address is deliberately the
     * only thing here that a denied viewer never receives, so a gated stream cannot be
     * scraped out of an unrelated field.
     */
    public function show(Request $request, BookingEvent $event, EventLiveService $live): JsonResponse
    {
        abort_unless($event->isPublished(), 404);

        return response()->json([
            'data' => $live->viewFor($event, $request->user()) + [
                'event' => (new BookingEventResource($event))->resolve($request),
            ],
        ]);
    }

    /**
     * The broadcaster's running commentary for tonight's show.
     *
     * Only the organiser may push a cue: this text reaches every connected viewer as
     * though it came from the stage, so it is not a public write.
     */
    public function cue(Request $request, BookingEvent $event): JsonResponse
    {
        abort_unless($event->isPublished(), 404);
        abort_unless($event->isOrganizer($request->user()), 403, 'Only the organizer can post to the live feed.');

        $validated = $request->validate([
            'kind' => ['required', Rule::in(['segment', 'performer', 'nominee', 'reveal', 'note'])],
            'message' => ['required', 'string', 'max:280'],
            'data' => ['nullable', 'array', 'max:10'],
        ]);

        $event->loadMissing('organizer');

        event(new LiveStreamCuePublished(
            $event,
            (string) $validated['kind'],
            (string) $validated['message'],
            (array) ($validated['data'] ?? []),
        ));

        return response()->json([
            'data' => [
                'kind' => $validated['kind'],
                'message' => $validated['message'],
                'event_id' => (int) $event->id,
            ],
        ], 202);
    }
}
