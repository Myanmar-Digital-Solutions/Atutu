<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shorts\Models\Short;
use App\Modules\Shorts\Models\ShortComment;
use App\Modules\Shorts\Models\ShortFollow;
use App\Modules\Shorts\Models\ShortLike;
use App\Modules\Shorts\Support\ShortMedia;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The review desk for creator video.
 *
 * A clip is published the moment its creator uploads it — that is the only way a
 * short-form feed stays alive — so moderation works in the other direction: it hides
 * what should not have been seen, and every decision is written down with the name of
 * whoever made it.
 */
class AdminShortController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');
        $topic = trim((string) $request->query('topic'));
        $visibility = (string) $request->query('visibility', 'all');

        if (! in_array($state, ['all', 'listed', 'hidden', 'featured', 'vertical'], true)) {
            $state = 'all';
        }

        if (! in_array($visibility, Short::VISIBILITIES, true)) {
            $visibility = 'all';
        }

        $clips = Short::query()
            ->with('creator:id,name,username,is_admin')
            ->when($state === 'hidden', fn (Builder $query) => $query->whereNotNull('hidden_at'))
            ->when($state === 'listed', fn (Builder $query) => $query->whereNull('hidden_at'))
            ->when($state === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($state === 'vertical', fn (Builder $query) => $query->whereColumn('height', '>', 'width'))
            ->when($visibility !== 'all', fn (Builder $query) => $query->where('visibility', $visibility))
            ->when($topic !== '', fn (Builder $query) => $query->where('topic', $topic))
            ->when($search !== '', fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->where('caption', 'like', "%{$search}%")
                    ->orWhere('topic', 'like', "%{$search}%")
                    ->orWhereHas('creator', fn (Builder $creator) => $creator
                        ->where('name', 'like', "%{$search}%"))))
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.shorts.index', [
            'clips' => $clips,
            'states' => ['listed', 'hidden', 'featured', 'vertical', 'all'],
            'visibilities' => Short::VISIBILITIES,
            'state' => $state,
            'visibility' => $visibility,
            'topic' => $topic === '' ? null : $topic,
            'search' => $search,
            'stats' => $this->overview(),
            'topics' => Short::query()->whereNotNull('topic')->distinct()->orderBy('topic')->limit(40)->pluck('topic'),
            'enabled' => (bool) config('atutu.shorts.enabled', true),
        ]);
    }

    public function show(Request $request, Short $short): View
    {
        $this->authorizeAdmin($request);

        $short->load('creator:id,name,username,email,is_admin,avatar_url,created_at');

        return view('admin.shorts.clip', [
            'short' => $short,
            'comments' => ShortComment::query()
                ->with('user:id,name,username')
                ->where('short_id', $short->id)
                ->latest('id')
                ->limit(50)
                ->get(),
            'likes' => (int) ShortLike::query()->where('short_id', $short->id)->count(),
            'views' => $this->viewBreakdown($short),
            'creatorStats' => [
                'clips' => Short::query()->fromCreator($short->user_id)->count(),
                'hidden' => Short::query()->fromCreator($short->user_id)->whereNotNull('hidden_at')->count(),
                'followers' => ShortFollow::query()->where('followed_id', $short->user_id)->count(),
            ],
            'mediaDisk' => (string) config('atutu.shorts.media_disk', 'local'),
        ]);
    }

    /**
     * Take a clip off the feed without deleting the creator's work.
     *
     * Hiding is the reversible half of moderation: the row, its likes and its view
     * ledger stay so an appeal can be judged against what was actually counted.
     */
    public function hide(Request $request, Short $short, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
        ]);

        $short->forceFill([
            'hidden_at' => now(),
            'hidden_reason' => trim((string) $validated['reason']),
        ])->save();

        $audit->log('admin.short_hidden', $request->user(), $short, [
            'reason' => $short->hidden_reason,
            'creator_id' => (int) $short->user_id,
        ]);

        return back()->with('status', 'Short hidden from every feed. The creator keeps their likes and views.');
    }

    public function restore(Request $request, Short $short, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $short->forceFill(['hidden_at' => null, 'hidden_reason' => null])->save();

        $audit->log('admin.short_restored', $request->user(), $short, ['creator_id' => (int) $short->user_id]);

        return back()->with('status', 'Short is listed again.');
    }

    public function feature(Request $request, Short $short, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $short->forceFill(['is_featured' => ! $short->is_featured])->save();

        $audit->log($short->is_featured ? 'admin.short_featured' : 'admin.short_unfeatured', $request->user(), $short);

        return back()->with('status', $short->is_featured
            ? 'Featured — this clip leads the For You rail.'
            : 'Unfeatured.');
    }

    /**
     * Change who a clip is audience to, on the creator's behalf.
     *
     * This is the one edit an admin makes on somebody else's content: it can only
     * narrow the audience, never widen a private clip into the public feed.
     */
    public function visibility(Request $request, Short $short, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'visibility' => ['required', Rule::in(Short::VISIBILITIES)],
        ]);

        $rank = [Short::VISIBILITY_PRIVATE => 0, Short::VISIBILITY_FOLLOWERS => 1, Short::VISIBILITY_PUBLIC => 2];

        if ($rank[$validated['visibility']] > ($rank[$short->visibility] ?? 2)) {
            return back()->withErrors(['visibility' => 'A moderator can restrict a clip but never widen its audience — that is the creator\'s call.']);
        }

        $from = (string) $short->visibility;

        $short->forceFill(['visibility' => $validated['visibility']])->save();

        $audit->log('admin.short_visibility_changed', $request->user(), $short, [
            'from' => $from,
            'to' => $validated['visibility'],
        ]);

        return back()->with('status', 'Audience set to '.$validated['visibility'].'.');
    }

    public function deleteComment(Request $request, Short $short, ShortComment $comment, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ((int) $comment->short_id !== (int) $short->id) {
            abort(404);
        }

        $comment->delete();
        $short->decrement('comments_count', min(1, (int) $short->comments_count));

        $audit->log('admin.short_comment_deleted', $request->user(), $short, ['comment_id' => (int) $comment->id]);

        return back()->with('status', 'Comment removed.');
    }

    /**
     * Remove a clip and its bytes for good.
     *
     * Reserved for a takedown: a hidden row keeps its evidence, a deleted one does not,
     * so the audit entry records who ordered it before the file is gone.
     */
    public function destroy(Request $request, Short $short, ShortMedia $storage, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:200'],
        ]);

        $audit->log('admin.short_deleted', $request->user(), $short, [
            'reason' => trim((string) $validated['reason']),
            'creator_id' => (int) $short->user_id,
            'views' => (int) $short->views_count,
        ]);

        $paths = array_filter([$short->video_path, $short->poster_path]);

        $short->delete();

        foreach ($paths as $path) {
            $storage->delete($path);
        }

        return redirect()
            ->route('admin.shorts.index')
            ->with('status', 'Short deleted with its file.');
    }

    public function creators(Request $request): View
    {
        $this->authorizeAdmin($request);

        $rows = DB::table('shorts')
            ->selectRaw('user_id, COUNT(*) as clips')
            ->selectRaw('COALESCE(SUM(views_count), 0) as views')
            ->selectRaw('COALESCE(SUM(likes_count), 0) as likes')
            ->selectRaw('COALESCE(SUM(comments_count), 0) as comments')
            ->selectRaw('SUM(CASE WHEN hidden_at IS NOT NULL THEN 1 ELSE 0 END) as hidden')
            ->groupBy('user_id')
            ->orderByDesc('views')
            ->limit(100)
            ->get();

        $users = User::query()
            ->whereIn('id', $rows->pluck('user_id')->all())
            ->get(['id', 'name', 'username', 'avatar_url', 'is_admin', 'verified_at', 'banned_at', 'deactivated_at'])
            ->keyBy('id');

        // Two side queries instead of two queries per row: what fans paid each creator,
        // and which play bonuses the platform has settled or still owes.
        $tips = DB::table('short_tips')
            ->selectRaw('creator_id, COUNT(*) as tips, COALESCE(SUM(net_amount), 0) as earned, MIN(currency) as currency')
            ->groupBy('creator_id')
            ->get()
            ->keyBy('creator_id');

        // A bonus row belongs to the creator it pays (`user_id`), while the tips table
        // names both sides — hence the two different group keys.
        $bonuses = DB::table('short_play_bonuses')
            ->selectRaw('user_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) as paid")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END), 0) as owed")
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        return view('admin.shorts.creators', [
            'rows' => $rows->map(fn (object $row): array => [
                'user_id' => (int) $row->user_id,
                'user' => $users->get($row->user_id),
                'clips' => (int) $row->clips,
                'views' => (int) $row->views,
                'likes' => (int) $row->likes,
                'comments' => (int) $row->comments,
                'hidden' => (int) $row->hidden,
                'followers' => ShortFollow::query()->where('followed_id', $row->user_id)->count(),
                'tips' => (int) ($tips[$row->user_id]->tips ?? 0),
                'earned' => (int) ($tips[$row->user_id]->earned ?? 0),
                'bonus_paid' => (int) ($bonuses[$row->user_id]->paid ?? 0),
                'bonus_owed' => (int) ($bonuses[$row->user_id]->owed ?? 0),
                'currency' => (string) ($tips[$row->user_id]->currency ?? 'ATT'),
            ]),
        ]);
    }

    /**
     * Reviewer playback. Admins see the file whatever its audience says, and only
     * through this route, so a private clip never gains a public URL.
     */
    public function media(Request $request, Short $short, ShortMedia $storage, AuditLogger $audit): BinaryFileResponse
    {
        $this->authorizeAdmin($request);

        $response = $storage->response($short->video_path, $short->video_mime);

        abort_if($response === null, 404, 'The file for this short is not on the configured disk.');

        $audit->log('admin.short_media_reviewed', $request->user(), $short);

        return $response;
    }

    /**
     * @return array<string, int>
     */
    private function viewBreakdown(Short $short): array
    {
        return [
            'total' => (int) $short->views_count,
            'rows' => (int) DB::table('short_view_events')->where('short_id', $short->id)->count(),
            'completed' => (int) DB::table('short_view_events')->where('short_id', $short->id)->where('completed', true)->count(),
            'members' => (int) DB::table('short_view_events')->where('short_id', $short->id)->whereNotNull('user_id')->distinct()->count('user_id'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function overview(): array
    {
        return [
            'clips' => Short::query()->count(),
            'public' => Short::query()->where('visibility', Short::VISIBILITY_PUBLIC)->whereNull('hidden_at')->count(),
            'hidden' => Short::query()->whereNotNull('hidden_at')->count(),
            'comments' => ShortComment::query()->count(),
            'creators' => (int) Short::query()->distinct()->count('user_id'),
            'views' => (int) Short::query()->sum('views_count'),
        ];
    }
}
