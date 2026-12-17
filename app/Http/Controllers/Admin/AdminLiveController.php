<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Live\Events\LiveMatchScorePublished;
use App\Modules\Live\Events\LiveMatchStateChanged;
use App\Modules\Live\Models\LiveMatch;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The desk that schedules a broadcast night: which match, on which channel, in which
 * window, and what the scoreboard says afterwards.
 *
 * Fixtures are typed in here rather than imported, because the schedule a broadcaster
 * announces is a promise to a viewer — an operator signs it, and this console is where
 * that signature is applied.
 */
class AdminLiveController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $sport = (string) $request->query('sport', 'all');
        $status = (string) $request->query('status', 'all');

        if (! in_array($sport, LiveMatch::SPORTS, true)) {
            $sport = 'all';
        }

        if (! in_array($status, LiveMatch::STATUSES, true)) {
            $status = 'all';
        }

        $matches = LiveMatch::query()
            ->with('bookingEvent:id,slug,title')
            ->when($sport !== 'all', fn (Builder $query) => $query->forSport($sport))
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->where('title', 'like', "%{$search}%")
                    ->orWhere('title_myanmar', 'like', "%{$search}%")
                    ->orWhere('contestant_a', 'like', "%{$search}%")
                    ->orWhere('contestant_b', 'like', "%{$search}%")
                    ->orWhere('competition', 'like', "%{$search}%")))
            ->orderBy('starts_at')
            ->paginate(100)
            ->withQueryString();

        return view('admin.live.index', [
            'matches' => $matches,
            'sports' => LiveMatch::SPORTS,
            'statuses' => LiveMatch::STATUSES,
            'feedKinds' => LiveMatch::FEED_KINDS,
            'accessLevels' => LiveMatch::ACCESS_LEVELS,
            'sport' => $sport,
            'status' => $status,
            'search' => $search,
            'events' => BookingEvent::query()->latest('id')->limit(60)->get(['id', 'title']),
            'stats' => $this->overview(),
            'enabled' => (bool) config('atutu.live_hub.enabled', true),
        ]);
    }

    public function show(Request $request, LiveMatch $match): View
    {
        $this->authorizeAdmin($request);

        $match->load('bookingEvent:id,slug,title,status');

        return view('admin.live.match', [
            'match' => $match,
            'state' => $match->state(),
            'sports' => LiveMatch::SPORTS,
            'statuses' => LiveMatch::STATUSES,
            'feedKinds' => LiveMatch::FEED_KINDS,
            'accessLevels' => LiveMatch::ACCESS_LEVELS,
            'combat' => LiveMatch::COMBAT_SPORTS,
            'events' => BookingEvent::query()->latest('id')->limit(60)->get(['id', 'title']),
            'watching' => $this->watchingBreakdown($match),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateMatch($request, LiveMatch::STATUS_DRAFT);

        $match = LiveMatch::query()->create($validated + [
            'slug' => $this->slug($request, $validated['title']),
            'status' => $validated['status'] ?? LiveMatch::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.live.matches.show', $match)
            ->with('status', 'Fixture scheduled as a draft. Publish it when the broadcaster confirms the feed.');
    }

    public function update(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateMatch($request, $match->status, $match->id);

        $match->update($validated);

        return back()->with('status', 'Fixture saved.');
    }

    /**
     * Publish, un-publish or retire a fixture.
     *
     * A match goes public only with a kick-off time it can be listed against, because
     * the hub's countdown, on-air window and result fallback all read that column.
     */
    public function status(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in(LiveMatch::STATUSES)],
        ]);

        $target = (string) $validated['status'];

        if ($target === LiveMatch::STATUS_PUBLISHED && $match->starts_at === null) {
            return back()->withErrors(['status' => 'Set the kick-off time before publishing — the countdown and the on-air window both read it.']);
        }

        $match->forceFill(['status' => $target])->save();

        // The payload carries no playback address: a channel a member and a guest can
        // both join must not be the thing that leaks a gated feed.
        event(new LiveMatchStateChanged($match, $match->state()));

        return back()->with('status', match ($target) {
            LiveMatch::STATUS_PUBLISHED => $match->hasFeed()
                ? 'The fixture is public and points at '.$match->broadcaster_name.'.'
                : 'The fixture is public. Until a feed is set, viewers see the kick-off countdown only.',
            LiveMatch::STATUS_ARCHIVED => 'Fixture archived — it has left the running order.',
            default => 'Fixture moved back to draft.',
        });
    }

    /**
     * Point the hub at the broadcaster's own feed.
     *
     * Atutu never re-hosts a match it has no rights to: this stores the address of the
     * page or playlist the broadcaster publishes, and the player embeds it.
     */
    public function feed(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'feed_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'replay_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'feed_kind' => ['nullable', Rule::in(LiveMatch::FEED_KINDS)],
            'broadcaster_name' => ['nullable', 'string', 'max:160'],
            'access' => ['required', Rule::in(LiveMatch::ACCESS_LEVELS)],
        ]);

        $feed = $this->nullable($validated['feed_url'] ?? null);
        $replay = $this->nullable($validated['replay_url'] ?? null);

        if ($feed === null && $replay === null && $match->status === LiveMatch::STATUS_PUBLISHED) {
            return back()->withErrors(['feed_url' => 'A published match needs a feed or a replay address, otherwise its page shows a player with nothing in it.']);
        }

        $match->update([
            'feed_url' => $feed,
            'replay_url' => $replay,
            'feed_kind' => $this->nullable($validated['feed_kind'] ?? null) ?? $match->feed_kind,
            'broadcaster_name' => $this->nullable($validated['broadcaster_name'] ?? null) ?? $match->broadcaster_name,
            'access' => $validated['access'],
        ]);

        event(new LiveMatchStateChanged($match, $match->state()));

        return back()->with('status', $feed === null
            ? 'Feed cleared — the page now shows the schedule only.'
            : 'Playback address saved as '.($match->feed_kind ?? 'embed').'.');
    }

    /**
     * Write the final score.
     *
     * The scoreboard is the one thing a viewer argues about, so it is a deliberate act
     * here — and it notifies everybody watching rather than waiting for a poll.
     */
    public function score(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $combat = in_array($match->sport, LiveMatch::COMBAT_SPORTS, true);

        $validated = $request->validate([
            'score_a' => ['required', 'integer', 'min:0', 'max:999'],
            'score_b' => ['required', 'integer', 'min:0', 'max:999'],
            'result_note' => ['nullable', 'string', 'max:200'],
            'ends_at' => ['nullable', 'date'],
            'publish' => ['nullable', 'boolean'],
        ]);

        if (! $combat && ((int) $validated['score_a'] > 40 || (int) $validated['score_b'] > 40)) {
            return back()->withErrors(['score_a' => 'A goal count above 40 is a typo, not a score. Use the note field for a series result.']);
        }

        $match->update([
            'score_a' => (int) $validated['score_a'],
            'score_b' => (int) $validated['score_b'],
            'result_note' => $this->nullable($validated['result_note'] ?? null),
            'ends_at' => $this->nullable($validated['ends_at'] ?? null) ?? $match->ends_at,
        ]);

        if ($request->boolean('publish')) {
            if ($match->status !== LiveMatch::STATUS_PUBLISHED) {
                $match->forceFill(['status' => LiveMatch::STATUS_PUBLISHED])->save();
            }

            event(new LiveMatchScorePublished($match));

            return back()->with('status', 'Score published: '.$match->scoreLine().'.');
        }

        return back()->with('status', 'Score saved but not pushed to viewers yet.');
    }

    public function feature(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $match->forceFill(['is_featured' => ! $match->is_featured])->save();

        return back()->with('status', $match->is_featured
            ? $match->title.' is on the hub banner.'
            : $match->title.' left the banner.');
    }

    public function destroy(Request $request, LiveMatch $match): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ((int) $match->views_count > 0) {
            return back()->withErrors(['match' => 'This broadcast already has viewers on the ledger. Archive it instead of deleting so the numbers stay honest.']);
        }

        $match->delete();

        return redirect()
            ->route('admin.live.index')
            ->with('status', 'Fixture removed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMatch(Request $request, string $currentStatus, ?int $id = null): array
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'title_myanmar' => ['nullable', 'string', 'max:160'],
            'sport' => ['required', Rule::in(LiveMatch::SPORTS)],
            'competition' => ['nullable', 'string', 'max:160'],
            'stage' => ['nullable', 'string', 'max:120'],
            'contestant_a' => ['nullable', 'string', 'max:160'],
            'contestant_b' => ['nullable', 'string', 'max:160'],
            'venue' => ['nullable', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'cover_image_url' => ['nullable', 'string', 'max:500'],
            'booking_event_id' => ['nullable', 'integer', Rule::exists('booking_events', 'id')],
            'status' => ['nullable', Rule::in(LiveMatch::STATUSES)],
        ]);

        return $validated + [
            'title_myanmar' => $this->nullable($validated['title_myanmar'] ?? null),
            'competition' => $this->nullable($validated['competition'] ?? null),
            'stage' => $this->nullable($validated['stage'] ?? null),
            'contestant_a' => $this->nullable($validated['contestant_a'] ?? null),
            'contestant_b' => $this->nullable($validated['contestant_b'] ?? null),
            'venue' => $this->nullable($validated['venue'] ?? null),
            'city' => $this->nullable($validated['city'] ?? null),
            'cover_image_url' => $this->nullable($validated['cover_image_url'] ?? null),
            'booking_event_id' => $this->nullable($validated['booking_event_id'] ?? null),
            'timezone' => $this->nullable($validated['timezone'] ?? null) ?? 'Asia/Yangon',
            'status' => $validated['status'] ?? $currentStatus,
        ];
    }

    private function slug(Request $request, string $title): string
    {
        $given = trim((string) $request->input('slug'));

        if ($given !== '' && preg_match('/^[a-z0-9-]+$/', $given)) {
            return $given;
        }

        return LiveMatch::makeSlug($title);
    }

    private function nullable(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, int|bool>
     */
    private function watchingBreakdown(LiveMatch $match): array
    {
        $window = now()->subMinutes(max(1, (int) config('atutu.live_hub.watching_window_minutes', 5)));

        return [
            'signed_in' => (int) DB::table('live_view_events')
                ->where('live_match_id', $match->id)
                ->where('kind', 'watch')
                ->where('created_at', '>=', $window)
                ->distinct()
                ->count('user_id'),
            'anonymous' => (int) DB::table('live_view_events')
                ->where('live_match_id', $match->id)
                ->where('kind', 'watch')
                ->where('created_at', '>=', $window)
                ->whereNull('user_id')
                ->count(),
            'replays' => (int) DB::table('live_view_events')
                ->where('live_match_id', $match->id)
                ->where('kind', 'replay')
                ->count(),
            'live' => $match->state() === LiveMatch::STATE_LIVE,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function overview(): array
    {
        return [
            'total' => LiveMatch::query()->count(),
            'published' => LiveMatch::query()->where('status', LiveMatch::STATUS_PUBLISHED)->count(),
            'on_air' => LiveMatch::query()->onAir()->count(),
            'upcoming' => LiveMatch::query()->upcoming()->count(),
            'no_feed' => LiveMatch::query()->published()->whereNull('feed_url')->count(),
            'views' => (int) LiveMatch::query()->sum('views_count'),
        ];
    }
}
