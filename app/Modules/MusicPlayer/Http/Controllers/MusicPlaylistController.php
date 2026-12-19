<?php

namespace App\Modules\MusicPlayer\Http\Controllers;

use App\Modules\MusicPlayer\Http\Requests\AddMusicPlaylistTracksRequest;
use App\Modules\MusicPlayer\Http\Requests\ReorderMusicPlaylistRequest;
use App\Modules\MusicPlayer\Http\Requests\StoreMusicPlaylistRequest;
use App\Modules\MusicPlayer\Http\Requests\UpdateMusicPlaylistRequest;
use App\Modules\MusicPlayer\Http\Resources\MusicPlaylistResource;
use App\Modules\MusicPlayer\Http\Resources\MusicPlaylistTrackResource;
use App\Modules\MusicPlayer\Models\MusicPlaylist;
use App\Modules\MusicPlayer\Models\MusicPlaylistTrack;
use App\Modules\MusicPlayer\Services\MusicPlaylistSync;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The member's own playlists: the lists they built on the phone, kept where a new phone can
 * find them.
 *
 * Ownership is settled the same way in every write here, and the answer is deliberately
 * different for the two kinds of stranger. A list nobody published and nobody here owns does not
 * exist for the caller — 404, because confirming that such an id is real would tell a member
 * something about somebody else's library. A list that *is* published, but is not theirs, does
 * exist and is refused by name — 403, because pretending it is gone would be a lie the caller
 * can disprove by opening it in the browser.
 *
 * Nothing here is gated on membership or payment. A playlist is the member's own arrangement of
 * files they already hold; charging for the shelf that remembers it would be charging for the
 * server's memory.
 */
class MusicPlaylistController extends Controller
{
    public function __construct(private readonly MusicPlaylistSync $sync) {}

    /**
     * GET /music-player/playlists
     *
     * The member's library, newest touched first. `?scope=public` browses what other members
     * published instead — the two are never mixed into one list, because a shelf that shows a
     * stranger's list beside the member's own gives no way to tell what is safe to edit.
     */
    public function index(Request $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $page = max(1, (int) $request->query('page', 1));
        $limit = min(100, max(1, (int) $request->query('per_page', 50)));
        $scope = $request->query('scope') === 'public' ? 'public' : 'mine';
        $search = trim((string) $request->query('q', ''));

        $query = $scope === 'public'
            ? MusicPlaylist::query()->public()->orderByDesc('updated_at')
            : MusicPlaylist::query()->ownedBy($viewer)->inLibraryOrder();

        if ($search !== '') {
            $query->where(function ($inner) use ($search): void {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%');
            });
        }

        $total = (clone $query)->count();
        $rows = $query->forPage($page, $limit)->get();

        return response()->json([
            'data' => $rows->map(
                fn (MusicPlaylist $playlist): array => (new MusicPlaylistResource($playlist))->resolve($request)
            )->values()->all(),
            'scope' => $scope,
            'page' => $page,
            'total' => $total,
            'has_more' => $page * $limit < $total,
        ]);
    }

    /**
     * POST /music-player/playlists
     *
     * A list, and optionally its tracks in the same call — a library restored over a flaky
     * connection should not be left as an empty shell because the second request was lost.
     */
    public function store(StoreMusicPlaylistRequest $request): JsonResponse
    {
        $viewer = $this->viewer($request);
        $data = $request->validated();

        $playlist = MusicPlaylist::query()->create([
            'user_id' => $viewer->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'cover_color' => $data['cover_color'] ?? null,
            'kind' => $data['kind'] ?? MusicPlaylist::KIND_MANUAL,
            'is_public' => (bool) ($data['is_public'] ?? false),
        ]);

        $added = [];

        if (! empty($data['tracks'])) {
            $added = $this->sync->appendTracks($playlist, $data['tracks'])['tracks'];
        }

        if (($data['is_public'] ?? false) && $playlist->refresh()->isPublic()) {
            $this->sync->announceSharing($playlist, $viewer);
        }

        $stats = $this->sync->playStats($viewer, array_map(
            static fn (MusicPlaylistTrack $track): string => (string) $track->file_key,
            $added
        ));

        $payload = (new MusicPlaylistResource($playlist, $stats))->resolve($request);
        // Stated explicitly rather than merged, because the resource already carries a
        // `tracks` key (null: the relationship was never loaded) and a union would keep the null.
        $payload['tracks'] = array_map(
            static fn (MusicPlaylistTrack $track): array => (new MusicPlaylistTrackResource(
                $track,
                $stats[$track->file_key] ?? null
            ))->resolve($request),
            $added
        );

        return response()->json(['data' => $payload], 201);
    }

    /**
     * GET /music-player/playlists/{playlist}
     *
     * The list with its rows. Somebody else's published list reads here too — that is what
     * sharing is for — and the caller simply does not get the owner's listening counts.
     */
    public function show(Request $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->readGuard($playlist, $viewer);
        $playlist->load('tracks');

        $stats = $playlist->isOwnedBy($viewer)
            ? $this->sync->playStats($viewer, $playlist->tracks->pluck('file_key')->all())
            : [];

        return response()->json([
            'data' => (new MusicPlaylistResource($playlist, $stats))->resolve($request),
        ]);
    }

    /**
     * PATCH /music-player/playlists/{playlist}
     */
    public function update(UpdateMusicPlaylistRequest $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->writeGuard($playlist, $viewer);
        $data = $request->validated();
        $becamePublic = $request->makesPublic();

        $playlist->fill(array_intersect_key($data, array_flip([
            'name',
            'description',
            'cover_color',
            'kind',
            'is_public',
        ])))->save();
        $playlist->refresh();

        if ($becamePublic) {
            $this->sync->announceSharing($playlist, $viewer);
        }

        return response()->json([
            'data' => (new MusicPlaylistResource($playlist))->resolve($request),
        ]);
    }

    /**
     * DELETE /music-player/playlists/{playlist}
     *
     * Soft, and the listening history outlives it: the rows in `music_plays` keep their titles
     * and dates and simply stop naming a list. The track rows go with the list — nothing reads
     * them once it is gone. A member who deletes a playlist by mistake has lost an arrangement,
     * not the fact that they heard those songs.
     */
    public function destroy(Request $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->writeGuard($playlist, $viewer);
        $id = (int) $playlist->id;

        // The column is nullable-on-delete, but a soft delete never reaches the database to ask,
        // so the ledger is detached here. Otherwise history would keep naming a list nobody can open.
        $playlist->plays()->update(['playlist_id' => null]);
        MusicPlaylistTrack::query()->where('playlist_id', $id)->delete();
        $playlist->delete();

        return response()->json([
            'data' => ['id' => $id, 'deleted' => true],
        ]);
    }

    /**
     * POST /music-player/playlists/{playlist}/tracks
     *
     * A track that is already in the list is skipped, not duplicated, so a sync that cannot tell
     * whether its last attempt landed gets the same answer either way.
     */
    public function addTracks(AddMusicPlaylistTracksRequest $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->writeGuard($playlist, $viewer);
        $data = $request->validated();
        $result = $this->sync->appendTracks($playlist, $data['tracks'], isset($data['position']) ? (int) $data['position'] : null);

        return response()->json([
            'data' => [
                'added' => $result['added'],
                'skipped' => $result['skipped'],
                'capped' => $result['capped'],
                'tracks' => array_map(
                    fn (MusicPlaylistTrack $track): array => (new MusicPlaylistTrackResource($track))->resolve($request),
                    $result['tracks']
                ),
                'playlist' => (new MusicPlaylistResource($playlist->refresh()))->resolve($request),
            ],
        ]);
    }

    /**
     * DELETE /music-player/playlists/{playlist}/tracks
     *
     * The ids travel in the body because a playlist row's identity means nothing to the handset
     * that is asking, and a member can take several songs out with one gesture.
     */
    public function removeTrack(Request $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->writeGuard($playlist, $viewer);
        $data = $request->validate([
            'track_ids' => ['required_without:track_id', 'nullable', 'array', 'min:1', 'max:200'],
            'track_ids.*' => ['required', 'integer', 'min:1'],
            'track_id' => ['required_without:track_ids', 'nullable', 'integer', 'min:1'],
        ]);

        $ids = array_map('intval', $data['track_ids'] ?? [$data['track_id']]);
        $removed = $this->sync->removeTracks($playlist, $ids);

        if ($removed === 0) {
            throw ValidationException::withMessages([
                'track_ids' => ['None of those tracks are in this playlist.'],
            ]);
        }

        return response()->json([
            'data' => [
                'removed' => $removed,
                'playlist' => (new MusicPlaylistResource($playlist->refresh()))->resolve($request),
            ],
        ]);
    }

    /**
     * PATCH /music-player/playlists/{playlist}/order
     *
     * The whole list, in the order the member now sees it. A partial order is refused: the rows
     * that were not named have no honest place to go.
     */
    public function reorder(ReorderMusicPlaylistRequest $request, MusicPlaylist $playlist): JsonResponse
    {
        $viewer = $this->viewer($request);
        $this->writeGuard($playlist, $viewer);
        $result = $this->sync->reorder($playlist, $request->orderedIds());

        if (! $result['ok']) {
            throw ValidationException::withMessages(['tracks' => [$result['error']]]);
        }

        $playlist->load('tracks');

        // The resource emits the rows itself once the relation is loaded; positions are the
        // only thing that changed, so there is nothing to merge on top of it.
        return response()->json([
            'data' => (new MusicPlaylistResource($playlist))->resolve($request),
        ]);
    }

    /**
     * Every route under this group runs behind `auth:sanctum`, so a token is a precondition of
     * reaching the action at all. The guard is here so the reading stays honest: a null user must
     * never become a query that returns everybody's rows.
     */
    private function viewer(Request $request): User
    {
        $viewer = $request->user();

        abort_if($viewer === null, 401, 'A signed-in member is needed for the music library.');

        return $viewer;
    }

    private function readGuard(MusicPlaylist $playlist, User $viewer): void
    {
        if (! $playlist->isVisibleTo($viewer)) {
            abort(404, 'That playlist is not published.');
        }
    }

    private function writeGuard(MusicPlaylist $playlist, User $viewer): void
    {
        if ($playlist->isOwnedBy($viewer)) {
            return;
        }

        abort($playlist->isPublic() ? 403 : 404, $playlist->isPublic()
            ? 'Only the member who built this playlist can change it.'
            : 'That playlist is not published.');
    }
}
