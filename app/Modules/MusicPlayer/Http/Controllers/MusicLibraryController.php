<?php

namespace App\Modules\MusicPlayer\Http\Controllers;

use App\Modules\MusicPlayer\Http\Requests\RecordMusicPlayRequest;
use App\Modules\MusicPlayer\Http\Requests\SaveMusicPrefsRequest;
use App\Modules\MusicPlayer\Http\Resources\MusicPrefsResource;
use App\Modules\MusicPlayer\Http\Resources\MusicPlayResource;
use App\Modules\MusicPlayer\Http\Resources\OwnedTrackResource;
use App\Modules\MusicPlayer\Models\MusicPlay;
use App\Modules\MusicPlayer\Models\MusicPrefs;
use App\Modules\MusicPlayer\Services\MusicPlaylistSync;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Services\ProductAccessService;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The parts of the player that are not lists: what was heard, how the screen is set, and what
 * this member actually bought.
 *
 * History is a ledger read back, so this controller only ever appends to it and pages through it —
 * there is no edit or delete route, and a member cannot rewrite what they listened to. That is not
 * distrust; it is what makes "most played" mean anything when the same song can be entered from a
 * playlist, the library, or a purchase.
 *
 * Preferences are the member's, not the handset's, and are stored in the unit the client sends
 * rather than a server-side reinterpretation of it. The purchases shelf borrows the Shop's own
 * entitlement read instead of re-deriving it here, because a second copy of that query would be a
 * second place to get a refund wrong.
 */
class MusicLibraryController extends Controller
{
    public function __construct(private readonly MusicPlaylistSync $sync) {}

    /**
     * GET /music-player/history
     *
     * The ledger, newest first, gathered under day headings so the screen reads as days rather
     * than as an undifferentiated list of timestamps.
     */
    public function history(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(200, max(1, (int) $request->query('per_page', 60)));
        $source = $request->query('source');

        $query = MusicPlay::query()->ofUser($viewer);

        if (is_string($source) && in_array($source, MusicPlay::SOURCES, true)) {
            $query->where('source', $source);
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('played_at')->orderByDesc('id')->forPage($page, $limit)->get();
        $days = [];

        foreach ($rows as $play) {
            $entry = (new MusicPlayResource($play))->resolve($request);
            $key = $entry['day'] ?? 'unknown';

            if (! isset($days[$key])) {
                $days[$key] = [
                    'day' => $key,
                    'date' => $play->played_at?->toDateString(),
                    'plays' => [],
                ];
            }

            $days[$key]['plays'][] = $entry;
        }

        return response()->json([
            'data' => array_values($days),
            'page' => $page,
            'total' => $total,
            'has_more' => $page * $limit < $total,
        ]);
    }

    /**
     * POST /music-player/plays
     *
     * One listen. `played_ms` is clamped to the track's own length on the way in, because a
     * handset that counts its buffer would otherwise inflate every total the member reads.
     */
    public function record(RecordMusicPlayRequest $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $play = $this->sync->recordPlay($viewer, $request->validated());

        return response()->json([
            'data' => (new MusicPlayResource($play))->resolve($request),
        ], 201);
    }

    /**
     * GET /music-player/prefs
     *
     * Unset options come back as nulls. A fresh account is told the server holds nothing, rather
     * than being handed defaults the member never chose.
     */
    public function prefs(Request $request): JsonResponse
    {
        return response()->json([
            'data' => (new MusicPrefsResource(MusicPrefs::for($this->viewer($request))))->resolve($request),
        ]);
    }

    /**
     * PUT /music-player/prefs
     *
     * Only the keys actually sent are written, so a screen that saves when its repeat button
     * changes cannot clear the member's curve by leaving it out of the payload.
     */
    public function savePrefs(SaveMusicPrefsRequest $request): JsonResponse
    {
        $prefs = MusicPrefs::for($this->viewer($request));
        $data = $request->validated();

        $prefs->fill(array_intersect_key($data, array_flip([
            'repeat_mode',
            'shuffle',
            'sleep_minutes',
            'crossfade_seconds',
            'equalizer',
        ])));

        if (array_key_exists('volume', $data)) {
            $prefs->volume = $request->volumeMilli();
        }

        $prefs->save();

        return response()->json([
            'data' => (new MusicPrefsResource($prefs->refresh()))->resolve($request),
        ]);
    }

    /**
     * GET /music-player/purchases
     *
     * The music this member owns, shaped as tracks so the player can queue them beside the files
     * on the phone. Read through the Shop's own access service: paid orders and issued grants,
     * including refunds and revocations as that service already resolves them, and never a
     * re-implemented join that could disagree with the storefront about who owns what.
     */
    public function purchases(Request $request, ProductAccessService $access): JsonResponse
    {
        $viewer = $this->viewer($request);
        $limit = min(200, max(1, (int) $request->query('limit', 100)));

        $rows = $access->library($viewer)
            ->filter(fn (array $entry): bool => $entry['product'] instanceof Product && $entry['product']->isMusic())
            ->values()
            ->slice(0, $limit)
            ->map(fn (array $entry): array => (new OwnedTrackResource($entry))->resolve($request))
            ->all();

        return response()->json([
            'data' => $rows,
            'total' => count($rows),
        ]);
    }

    /**
     * The group is mounted behind `auth:sanctum`, so reaching here means a token was accepted. The
     * check exists so a future route that forgets the middleware fails as 401 rather than as an
     * unscoped query over somebody else's listening history.
     */
    private function viewer(Request $request): User
    {
        $viewer = $request->user();

        abort_if($viewer === null, 401, 'A signed-in member is needed for the music library.');

        return $viewer;
    }
}
