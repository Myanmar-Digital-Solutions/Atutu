<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Games\Models\Game;
use App\Modules\Games\Models\GameScore;
use App\Modules\Games\Services\GamesCatalog;
use App\Modules\Games\Services\GamesScoring;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The games desk: what sits on the shelf, where each row's Play button actually goes,
 * and the queue of score claims that ends in ATT.
 *
 * Two responsibilities, and they are deliberately apart. Listing a game is publishing
 * somebody else's work, so the door fields carry the maker's credit and nothing that
 * re-hosts their bytes. Paying a score is spending Atutu's own money on a number we
 * cannot see inside, so it happens one claim at a time, by a named person, here.
 */
class AdminGamesController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, GamesCatalog $catalog): View
    {
        $this->authorizeAdmin($request);

        [$search, $genre, $status, $kind] = $this->filters($request);

        $games = Game::query()
            ->when($genre !== 'all', fn (Builder $query) => $query->forGenre($genre))
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($kind !== 'all', fn (Builder $query) => $query->where('kind', $kind))
            ->when($search !== '', fn (Builder $query) => $query
                ->where(fn (Builder $inner) => $inner
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('name_myanmar', 'like', "%{$search}%")
                    ->orWhere('publisher', 'like', "%{$search}%")
                    ->orWhere('tagline', 'like', "%{$search}%")))
            ->inOrder()
            ->paginate(100)
            ->withQueryString();

        return view('admin.games.index', [
            'games' => $games,
            'catalog' => $catalog,
            'genres' => Game::GENRES,
            'genreLabels' => collect(Game::GENRES)->mapWithKeys(fn (string $g): array => [$g => $catalog->genreLabel($g)])->all(),
            'kinds' => Game::KINDS,
            'statuses' => Game::STATUSES,
            'platforms' => Game::PLATFORMS,
            'search' => $search,
            'genre' => $genre,
            'status' => $status,
            'kind' => $kind,
            'stats' => $this->overview(),
            'playing' => $catalog->headsByGame(),
            'enabled' => (bool) config('atutu.games.enabled', true),
        ]);
    }

    public function show(Request $request, Game $game, GamesCatalog $catalog): View
    {
        $this->authorizeAdmin($request);

        return view('admin.games.game', [
            'game' => $game,
            'catalog' => $catalog,
            'genres' => Game::GENRES,
            'genreLabels' => collect(Game::GENRES)->mapWithKeys(fn (string $g): array => [$g => $catalog->genreLabel($g)])->all(),
            'kinds' => Game::KINDS,
            'statuses' => Game::STATUSES,
            'plays' => $this->playBreakdown($game),
            'claims' => GameScore::query()
                ->with('user:id,name,username')
                ->where('game_id', $game->id)
                ->latest('id')
                ->limit(12)
                ->get(),
            'board' => $game->hasBoard() ? $catalog->viewFor($game, null)['board'] : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $this->validateGame($request, Game::STATUS_DRAFT);

        $game = Game::query()->create($validated + [
            'slug' => $this->slug($request, $validated['name']),
            'status' => $validated['status'] ?? Game::STATUS_DRAFT,
            'created_by' => $request->user()->id,
        ]);

        return redirect()
            ->route('admin.games.show', $game)
            ->with('status', 'Game added as a draft. Put the maker\'s own address on the door before you publish it.');
    }

    public function update(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $game->update($this->validateGame($request, $game->status));

        return back()->with('status', 'Shelf entry saved.');
    }

    /**
     * Publish, un-publish or retire a game.
     *
     * A playable row goes public only with an address behind the Play button, because a
     * published page with no door is a dead button on a member's screen. A heritage row
     * has no address by design and is judged on its rules text instead.
     */
    public function status(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in(Game::STATUSES)],
        ]);

        $target = (string) $validated['status'];

        if ($target === Game::STATUS_PUBLISHED) {
            if ($game->kind === Game::KIND_PLAYABLE && ! $game->isPlayable()) {
                return back()->withErrors(['status' => 'A playable game needs a verified https play address before it can go public.']);
            }

            if (blank($game->description)) {
                return back()->withErrors(['status' => 'Write what this game is before publishing it — a page with only a name is not a shelf entry.']);
            }
        }

        $game->forceFill(['status' => $target])->save();

        return back()->with('status', match ($target) {
            Game::STATUS_PUBLISHED => $game->kind === Game::KIND_PHYSICAL
                ? $game->name.' is public as a heritage entry — rules on the page, no play door.'
                : $game->name.' is on the shelf; its Play button opens '.($game->publisher ?: parse_url((string) $game->play_url, PHP_URL_HOST)).'.',
            Game::STATUS_ARCHIVED => $game->name.' archived — it has left the shelf, its boards stay.',
            default => $game->name.' moved back to draft.',
        });
    }

    /**
     * The door: where a member actually goes to play, and who is credited for it.
     *
     * Atutu never re-hosts a game it did not make. Both reference makers say so in their
     * own terms, so this stores their addresses and their credit line, https only, and
     * nothing here may point back at Atutu's own storage.
     */
    public function door(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'publisher' => ['nullable', 'string', 'max:160'],
            'publisher_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'attribution' => ['nullable', 'string', 'max:500'],
            'terms_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'play_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'android_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'ios_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
            'cover_image_url' => ['nullable', 'url', 'max:500', 'starts_with:https://'],
        ]);

        $selfHosted = array_filter(
            ['play_url', 'android_url', 'ios_url', 'cover_image_url'],
            fn (string $field): bool => $this->pointsAtAtutu((string) ($validated[$field] ?? '')),
        );

        if ($selfHosted !== []) {
            return back()->withErrors(['play_url' => 'These addresses point at Atutu itself ('.implode(', ', $selfHosted).'). A link-out hub sends the player to the maker — copy the bytes elsewhere or leave the field empty.']);
        }

        $game->update([
            'publisher' => $this->nullable($validated['publisher'] ?? null),
            'publisher_url' => $this->nullable($validated['publisher_url'] ?? null),
            'attribution' => $this->nullable($validated['attribution'] ?? null),
            'terms_url' => $this->nullable($validated['terms_url'] ?? null),
            'play_url' => $this->nullable($validated['play_url'] ?? null),
            'android_url' => $this->nullable($validated['android_url'] ?? null),
            'ios_url' => $this->nullable($validated['ios_url'] ?? null),
            'cover_image_url' => $this->nullable($validated['cover_image_url'] ?? null),
        ]);

        return back()->with('status', $game->play_url === null
            ? 'Door cleared — the page now shows the write-up only.'
            : 'Door saved. Play now opens '.parse_url($game->play_url, PHP_URL_HOST).'.');
    }

    /**
     * What number on this game is worth arguing about, and which way it is good.
     *
     * A board with no metric cannot pay, so clearing the metric is how an operator turns
     * a competitive listing into a plain page. The grace period is set here because it is
     * a property of the game, not of the payout.
     */
    public function board(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'score_metric' => ['nullable', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/'],
            'score_label' => ['nullable', 'string', 'max:80'],
            'score_unit' => ['nullable', 'string', 'max:40'],
            'higher_is_better' => ['nullable', 'boolean'],
            'min_play_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        $metric = $this->nullable($validated['score_metric'] ?? null);

        if ($metric !== null && blank($validated['score_label'] ?? null) && blank($game->score_label)) {
            return back()->withErrors(['score_label' => 'A board needs a name for its number — members claim against "Distance driven", not against "km".']);
        }

        $game->update([
            'score_metric' => $metric,
            'score_label' => $this->nullable($validated['score_label'] ?? null) ?? $game->score_label,
            'score_unit' => $this->nullable($validated['score_unit'] ?? null),
            'higher_is_better' => $request->boolean('higher_is_better'),
            'min_play_seconds' => (int) ($validated['min_play_seconds'] ?? 0),
        ]);

        $wait = (int) ceil((int) $game->min_play_seconds / 60);

        return back()->with('status', $metric === null
            ? 'Scoreboard removed — this page will not accept claims.'
            : 'Board set to '.$metric.'. '.($wait > 0
                ? 'A claim needs '.$wait.' minute'.($wait === 1 ? '' : 's').' of play behind it.'
                : 'Claims can be filed as soon as the game is opened.'));
    }

    public function feature(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $game->forceFill(['is_featured' => ! $game->is_featured])->save();

        return back()->with('status', $game->is_featured
            ? $game->name.' is on the shelf banner.'
            : $game->name.' left the banner.');
    }

    public function destroy(Request $request, Game $game): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if ((int) $game->plays_count > 0) {
            return back()->withErrors(['game' => 'Members have opened this game on the ledger. Archive it instead of deleting, so the plays and the claims stay attributable.']);
        }

        $game->delete();

        return redirect()->route('admin.games.index')->with('status', 'Game removed from the shelf.');
    }

    /**
     * The review desk. Pending first, oldest first — a member waiting on a number is the
     * only claim that still matters; the other tabs are for auditing what was paid.
     */
    public function scores(Request $request, GamesScoring $scoring): View
    {
        $this->authorizeAdmin($request);

        $status = (string) $request->query('status', GameScore::STATUS_PENDING);

        if (! in_array($status, GameScore::STATUSES, true)) {
            $status = GameScore::STATUS_PENDING;
        }

        return view('admin.games.scores', [
            'scores' => $scoring->reviewQueue($status, 50),
            'statuses' => GameScore::STATUSES,
            'status' => $status,
            'games' => Game::query()->inOrder()->get(['id', 'name', 'slug']),
            'stats' => $scoring->overview(),
            'reward' => (int) config('atutu.games.reward_points', 25),
        ]);
    }

    /**
     * Accept or refuse one claim, by name.
     *
     * The points field is here rather than hidden in config because a reviewer sometimes
     * has a good reason to pay a different amount than the default — and when they do,
     * the reason goes in the note the member reads.
     */
    public function review(Request $request, GameScore $score, GamesScoring $scoring, AuditLogger $audit): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['nullable', 'string', 'max:200'],
            'points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        if ($score->status !== GameScore::STATUS_PENDING) {
            return back()->withErrors(['decision' => 'This claim was already read on '.($score->reviewed_at?->format('M j, Y H:i') ?? 'a previous shift').'.']);
        }

        $approve = $validated['decision'] === 'approve';

        if ($approve && blank($validated['note'] ?? null)) {
            return back()->withErrors(['note' => 'Say what you checked. A member who cannot see why their number counted cannot learn how to claim again.']);
        }

        $reviewed = $scoring->review(
            $score,
            $request->user(),
            $approve,
            $this->nullable($validated['note'] ?? null),
            $approve && ($validated['points'] ?? null) !== null ? (int) $validated['points'] : null,
        );

        $audit->log($approve ? 'admin.game_score_verified' : 'admin.game_score_rejected', $request->user(), $reviewed, [
            'game' => $reviewed->game?->name ?? (string) $reviewed->game_id,
            'score' => $reviewed->display ?: $reviewed->line(),
            'reward_points' => (int) $reviewed->reward_points,
        ]);

        return back()->with('status', $approve
            ? 'Verified and pushed to the board'.($reviewed->reward_points > 0 ? ' · '.number_format((int) $reviewed->reward_points).' points credited' : '').'.'
            : 'Claim refused and the member told why.');
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function filters(Request $request): array
    {
        $search = trim((string) $request->query('q'));
        $genre = (string) $request->query('genre', 'all');
        $status = (string) $request->query('status', 'all');
        $kind = (string) $request->query('kind', 'all');

        return [
            $search,
            in_array($genre, Game::GENRES, true) ? $genre : 'all',
            in_array($status, Game::STATUSES, true) ? $status : 'all',
            in_array($kind, Game::KINDS, true) ? $kind : 'all',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateGame(Request $request, string $currentStatus): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'name_myanmar' => ['nullable', 'string', 'max:200'],
            'tagline' => ['nullable', 'string', 'max:200'],
            'tagline_myanmar' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'description_myanmar' => ['nullable', 'string', 'max:5000'],
            'kind' => ['required', Rule::in(Game::KINDS)],
            'genre' => ['required', Rule::in(Game::GENRES)],
            'publisher' => ['nullable', 'string', 'max:160'],
            'controls' => ['nullable', 'string', 'max:200'],
            'age_rating' => ['nullable', 'string', 'max:10'],
            'released_year' => ['nullable', 'integer', 'min:1200', 'max:'.((int) date('Y') + 1)],
            'origin_country' => ['nullable', 'string', 'size:2'],
            'is_multiplayer' => ['nullable', 'boolean'],
            'platforms' => ['nullable', 'array', 'max:5'],
            'platforms.*' => ['string', Rule::in(Game::PLATFORMS)],
            'languages' => ['nullable', 'array', 'max:8'],
            'languages.*' => ['string', 'size:2'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'status' => ['nullable', Rule::in(Game::STATUSES)],
        ]);

        return $validated + [
            'name_myanmar' => $this->nullable($validated['name_myanmar'] ?? null),
            'tagline' => $this->nullable($validated['tagline'] ?? null),
            'tagline_myanmar' => $this->nullable($validated['tagline_myanmar'] ?? null),
            'description' => $this->nullable($validated['description'] ?? null),
            'description_myanmar' => $this->nullable($validated['description_myanmar'] ?? null),
            'publisher' => $this->nullable($validated['publisher'] ?? null),
            'controls' => $this->nullable($validated['controls'] ?? null),
            'age_rating' => $this->nullable($validated['age_rating'] ?? null),
            'origin_country' => mb_strtoupper($this->nullable($validated['origin_country'] ?? null) ?? 'MM'),
            'released_year' => isset($validated['released_year']) ? (int) $validated['released_year'] : null,
            'platforms' => array_values(array_unique($this->list($validated['platforms'] ?? []))),
            'languages' => array_values(array_unique($this->list($validated['languages'] ?? []))),
            'is_multiplayer' => $request->boolean('is_multiplayer'),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'status' => $validated['status'] ?? $currentStatus,
        ];
    }

    private function slug(Request $request, string $name): string
    {
        $given = trim((string) $request->input('slug'));

        return $given !== '' && preg_match('/^[a-z0-9-]+$/', $given) ? $given : Game::makeSlug($name);
    }

    /**
     * @return list<string>
     */
    private function list(mixed $value): array
    {
        return array_values(array_filter(array_map(
            fn ($item): string => mb_strtolower(trim((string) $item)),
            (array) $value,
        ), fn (string $item): bool => $item !== ''));
    }

    private function nullable(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function pointsAtAtutu(string $url): bool
    {
        if ($url === '') {
            return false;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        $own = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        return $host !== '' && $own !== '' && mb_strtolower($host) === mb_strtolower($own);
    }

    /**
     * Openings from the ledger, split the way the shelf counts them.
     *
     * @return array<string, int>
     */
    private function playBreakdown(Game $game): array
    {
        $window = now()->subMinutes(max(1, (int) config('atutu.games.playing_window_minutes', 15)));

        $counts = DB::table('game_sessions')
            ->selectRaw('COUNT(DISTINCT user_id) AS members, SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) AS guests, COUNT(*) AS total')
            ->where('game_id', $game->id)
            ->where('created_at', '>=', $window)
            ->first();

        return [
            'members' => (int) ($counts->members ?? 0),
            'guests' => (int) ($counts->guests ?? 0),
            'now' => (int) ($counts->members ?? 0) + (int) ($counts->guests ?? 0),
            'total' => (int) $game->plays_count,
            'claims' => GameScore::query()->where('game_id', $game->id)->count(),
            'paid' => (int) GameScore::query()->where('game_id', $game->id)->sum('reward_points'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function overview(): array
    {
        $scores = DB::table('game_scores')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'total' => Game::query()->count(),
            'published' => Game::query()->published()->count(),
            'playable' => Game::query()->published()->where('kind', Game::KIND_PLAYABLE)->count(),
            'no_door' => Game::query()->published()->where('kind', Game::KIND_PLAYABLE)->where(fn (Builder $q) => $q->whereNull('play_url')->orWhere('play_url', ''))->count(),
            'plays' => (int) Game::query()->sum('plays_count'),
            'pending' => (int) ($scores[GameScore::STATUS_PENDING] ?? 0),
            'verified' => (int) ($scores[GameScore::STATUS_VERIFIED] ?? 0),
            'paid' => (int) DB::table('game_scores')->where('status', GameScore::STATUS_VERIFIED)->sum('reward_points'),
        ];
    }
}
