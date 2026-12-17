<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Awards\Models\AwardCategory;
use App\Modules\Awards\Models\AwardEdition;
use App\Modules\Awards\Models\AwardJuryScore;
use App\Modules\Awards\Models\AwardNominee;
use App\Modules\Awards\Models\AwardResult;
use App\Modules\Awards\Models\AwardRound;
use App\Modules\Awards\Models\AwardVote;
use App\Modules\Awards\Services\NominationService;
use App\Modules\Awards\Services\ResultService;
use App\Modules\Bookings\Models\BookingEvent;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Back stage of a ceremony: the operator who opens the ballot, keeps the shortlist
 * honest, seals the envelopes and — the part that decides whether anybody believes the
 * result — reads the vote ledger for signs of a farm.
 *
 * Nothing here publishes a winner by editing a row. A result only exists once
 * ResultService has sealed a category, and it only becomes public through reveal(), so
 * the console cannot leak an envelope early.
 */
class AdminAwardsController extends Controller
{
    use InteractsWithAdminPanel;

    /**
     * Every write this console makes is recorded with the operator, the row and the phase.
     *
     * A helper rather than seventeen method-injected parameters because the point is that none
     * of them can be forgotten: a controller that has to remember to ask for the logger is one
     * refactor away from a decision nobody can trace, which is exactly what an awards result
     * cannot afford to be.
     */
    private function audit(Request $request, string $action, ?Model $subject = null, array $meta = []): void
    {
        app(AuditLogger::class)->log($action, $request->user(), $subject, $meta);
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $year = $request->query('year');

        if (! in_array($status, AwardEdition::STATUSES, true)) {
            $status = 'all';
        }

        $editions = AwardEdition::query()
            ->with('event:id,slug,title')
            ->withCount(['categories', 'nominees'])
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when(is_numeric($year), fn (Builder $query) => $query->where('year', (int) $year))
            ->when($search !== '', fn (Builder $query) => $query
                ->where('title', 'like', "%{$search}%")
                ->orWhere('title_myanmar', 'like', "%{$search}%")
                ->orWhere('slug', 'like', "%{$search}%"))
            ->latest('year')
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.awards.index', [
            'editions' => $editions,
            'events' => BookingEvent::query()->latest('id')->limit(60)->get(['id', 'title']),
            'search' => $search,
            'status' => $status,
            'year' => is_numeric($year) ? (int) $year : null,
            'statuses' => AwardEdition::STATUSES,
            'years' => AwardEdition::query()->distinct()->orderByDesc('year')->pluck('year'),
            'stats' => $this->overview(),
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'enabled' => (bool) config('atutu.awards.enabled', true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:160', 'regex:/^[a-z0-9-]+$/', Rule::unique('award_editions', 'slug')->whereNull('deleted_at')],
            'title' => ['required', 'string', 'max:160'],
            'title_myanmar' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:4000'],
            'year' => ['required', 'integer', 'min:1990', 'max:2999'],
            'edition_of' => ['nullable', 'string', 'max:80'],
            'booking_event_id' => ['nullable', 'integer', Rule::exists('booking_events', 'id')],
            'host_name' => ['nullable', 'string', 'max:160'],
            'broadcaster_name' => ['nullable', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        $edition = AwardEdition::query()->create($validated + [
            'status' => AwardEdition::STATUS_DRAFT,
            'timezone' => ($validated['timezone'] ?? null) ?: 'Asia/Yangon',
            'created_by' => $request->user()->id,
        ]);

        $this->audit($request, 'admin.awards.edition_created', $edition, ['slug' => $edition->slug]);

        return redirect()
            ->route('admin.awards.editions.show', $edition)
            ->with('status', 'Ceremony created as a draft. Nothing is public until you open nominations or voting.');
    }

    public function show(Request $request, AwardEdition $edition): View
    {
        $this->authorizeAdmin($request);

        $edition->load([
            'event:id,slug,title,organizer_user_id',
            'categories' => fn ($query) => $query->withCount('nominees')->orderBy('position')->orderBy('id'),
            'categories.rounds' => fn ($query) => $query->latest('id'),
            'categories.result',
            'rounds' => fn ($query) => $query->whereNull('award_category_id')->latest('id'),
        ]);

        $nominees = AwardNominee::query()
            ->with('category:id,name,slug,award_edition_id')
            ->whereIn('award_category_id', $edition->categories->pluck('id'))
            ->orderBy('award_category_id')
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->groupBy('award_category_id');

        $pending = $edition->nominees()->where('award_nominees.status', AwardNominee::STATUS_NOMINATED)
            ->latest('award_nominees.id')
            ->limit(20)
            ->get();

        return view('admin.awards.edition', [
            'edition' => $edition,
            'nominees' => $nominees,
            'pending' => $pending,
            'results' => AwardResult::query()
                ->with(['nominee:id,name', 'category:id,name'])
                ->where('award_edition_id', $edition->id)
                ->orderBy('award_category_id')
                ->orderBy('placement')
                ->get()
                ->groupBy('award_category_id'),
            'rounds' => $this->allRounds($edition),
            'revenue' => $this->revenue($edition),
            'jurors' => $this->jurorPool(),
            'events' => BookingEvent::query()->latest('id')->limit(60)->get(['id', 'title']),
            'statuses' => AwardEdition::STATUSES,
            'judgingModes' => AwardCategory::JUDGING_MODES,
            'categoryStatuses' => AwardCategory::STATUSES,
            'nomineeStatuses' => AwardNominee::STATUSES,
            'roundStatuses' => AwardRound::STATUSES,
            'boost' => (array) config('atutu.awards.boost', []),
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'shareBps' => (int) config('atutu.awards.organizer_share_bps', 7000),
        ]);
    }

    public function update(Request $request, AwardEdition $edition): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'title_myanmar' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:4000'],
            'cover_image_url' => ['nullable', 'string', 'max:500'],
            'year' => ['required', 'integer', 'min:1990', 'max:2999'],
            'booking_event_id' => ['nullable', 'integer', Rule::exists('booking_events', 'id')],
            'host_name' => ['nullable', 'string', 'max:160'],
            'broadcaster_name' => ['nullable', 'string', 'max:160'],
            'city' => ['nullable', 'string', 'max:120'],
            'rules' => ['nullable', 'string', 'max:4000'],
            'allow_member_nominations' => ['nullable', 'boolean'],
            'max_nominations_per_member' => ['nullable', 'integer', 'min:0', 'max:100'],
            'nomination_starts_at' => ['nullable', 'date'],
            'nomination_ends_at' => ['nullable', 'date', 'after_or_equal:nomination_starts_at'],
            'reveal_at' => ['nullable', 'date'],
        ]);

        $edition->update($this->nullableText($validated, [
            'title_myanmar', 'description', 'cover_image_url', 'host_name', 'broadcaster_name', 'city', 'rules',
        ]) + [
            'allow_member_nominations' => $request->boolean('allow_member_nominations'),
            'max_nominations_per_member' => (int) ($validated['max_nominations_per_member'] ?? 5),
        ]);

        $this->audit($request, 'admin.awards.edition_updated', $edition);

        return back()->with('status', 'Ceremony details saved.');
    }

    /**
     * Move the ceremony along its own timeline. Opening voting is a different job —
     * that one has to create the round the ballots land in — so it lives apart.
     */
    public function status(Request $request, AwardEdition $edition): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in(AwardEdition::STATUSES)],
        ]);

        $target = (string) $validated['status'];

        // A published winner is a public fact. Downgrading the status would hide it from
        // the catalogue while the revealed rows and winner flags stay put, which is a
        // worse lie than leaving it alone, so the only way back is the archive.
        if ($edition->status === AwardEdition::STATUS_REVEALED && $target !== AwardEdition::STATUS_REVEALED
            && $target !== AwardEdition::STATUS_ARCHIVED) {
            return back()->withErrors([
                'status' => 'This ceremony has published winners and cannot be taken back to an earlier phase. Archive it instead.',
            ]);
        }

        if ($target === AwardEdition::STATUS_VOTING) {
            return redirect()
                ->route('admin.awards.editions.show', $edition)
                ->with('status', 'Voting needs a round with a price and an allowance. Use “Open the ballot”.');
        }

        // Reveal is an envelope event, not a checkbox: it goes through the service that
        // stamps who opened it and when.
        if ($target === AwardEdition::STATUS_REVEALED) {
            $opened = app(ResultService::class)->revealEdition($edition, $request->user());

            $this->audit($request, 'admin.awards.nomination_opened', $edition, ['rounds' => $opened ?? 0]);

            return back()->with('status', $opened > 0
                ? "{$opened} sealed result".($opened === 1 ? '' : 's').' published to the public.'
                : 'Nothing to reveal yet — seal a category first.');
        }

        $edition->forceFill(['status' => $target])->save();

        $this->audit($request, 'admin.awards.edition_status', $edition, ['status' => $target]);

        return back()->with('status', 'Ceremony is now '.str_replace('_', ' ', $target).'.');
    }

    public function openVoting(
        Request $request,
        AwardEdition $edition,
        NominationService $nominations,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'award_category_id' => ['nullable', 'integer', Rule::exists('award_categories', 'id')->where('award_edition_id', $edition->id)],
            'name' => ['nullable', 'string', 'max:120'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'free_votes_per_member' => ['nullable', 'integer', 'min:0', 'max:100'],
            'free_votes_per_day' => ['nullable', 'integer', 'min:0', 'max:100'],
            'boost_allowed' => ['nullable', 'boolean'],
            'max_boost_per_member' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'votes_per_att' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $category = $validated['award_category_id'] ?? null
            ? AwardCategory::query()->where('award_edition_id', $edition->id)->find((int) $validated['award_category_id'])
            : null;

        $round = $nominations->openVoting($edition, $category, $validated + [
            'boost_allowed' => $request->boolean('boost_allowed', true),
        ]);

        // The fan-facing countdown reads the ceremony, not the round, so the window an
        // operator just set has to be visible there too.
        $edition->forceFill([
            'voting_starts_at' => $round->starts_at,
            'voting_ends_at' => $round->ends_at,
        ])->save();

        $this->audit($request, 'admin.awards.ballot_opened', $round, ['edition' => $edition->id]);

        return back()->with('status', 'Ballot open in “'.$round->name.'”. Fans can vote from the Awards screen now.');
    }

    public function roundStatus(Request $request, AwardRound $round): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', Rule::in(AwardRound::STATUSES)],
        ]);

        // Closing a poll is a clock decision; locking it is the seal. Only the seal path
        // writes results_locked_at, so a hand-locked row cannot look like a sealed one.
        $round->forceFill(match ($validated['status']) {
            AwardRound::STATUS_LOCKED => [
                'status' => AwardRound::STATUS_LOCKED,
                'results_locked_at' => $round->results_locked_at ?? now(),
            ],
            AwardRound::STATUS_CLOSED => [
                'status' => AwardRound::STATUS_CLOSED,
                'ends_at' => $round->ends_at ?? now(),
            ],
            default => ['status' => $validated['status']],
        })->save();

        $this->audit($request, 'admin.awards.round_status', $round, ['status' => $validated['status']]);

        return back()->with('status', 'Round “'.$round->name.'” is '.$validated['status'].'.');
    }

    public function storeCategory(Request $request, AwardEdition $edition): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:140', 'regex:/^[a-z0-9-]+$/', Rule::unique('award_categories', 'slug')->where('award_edition_id', $edition->id)],
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:40'],
            'max_nominees' => ['nullable', 'integer', 'min:2', 'max:20'],
            'judging_mode' => ['required', Rule::in(AwardCategory::JUDGING_MODES)],
            'jury_weight_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'status' => ['nullable', Rule::in(AwardCategory::STATUSES)],
        ]);

        $category = AwardCategory::query()->create($validated + [
            'award_edition_id' => $edition->id,
            'position' => $this->nextPosition('award_categories', ['award_edition_id' => $edition->id]) + 1,
            'jury_weight_bps' => (int) ($validated['jury_weight_bps'] ?? 0),
            'max_nominees' => (int) ($validated['max_nominees'] ?? 10),
            'status' => $validated['status'] ?? AwardCategory::STATUS_PUBLISHED,
        ]);

        $this->audit($request, 'admin.awards.category_created', $category, ['edition' => $edition->id]);

        return back()->with('status', 'Award added to the ceremony.');
    }

    public function updateCategory(Request $request, AwardCategory $category): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'judging_mode' => ['required', Rule::in(AwardCategory::JUDGING_MODES)],
            'jury_weight_bps' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_nominees' => ['nullable', 'integer', 'min:2', 'max:20'],
            'status' => ['required', Rule::in(AwardCategory::STATUSES)],
            'position' => ['nullable', 'integer', 'min:0', 'max:99'],
        ]);

        $category->update($validated + [
            'jury_weight_bps' => (int) ($validated['jury_weight_bps'] ?? 0),
            'position' => (int) ($validated['position'] ?? $category->position),
        ]);

        $this->audit($request, 'admin.awards.category_updated', $category);

        return back()->with('status', 'Award saved.');
    }

    public function destroyCategory(Request $request, AwardCategory $category): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $edition = $category->award_edition_id;

        if (AwardResult::query()->where('award_category_id', $category->id)->exists()) {
            return back()->withErrors(['category' => 'This award already has sealed results. Reveal or re-seal it instead of deleting.']);
        }

        $deleted_category = $category->id;
        $category->delete();

        $this->audit($request, 'admin.awards.category_deleted', null, ['award_category_id' => $deleted_category]);

        return redirect()
            ->route('admin.awards.editions.show', $edition)
            ->with('status', 'Award deleted.');
    }

    public function storeNominee(Request $request, AwardCategory $category): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'work_title' => ['nullable', 'string', 'max:200'],
            'work_url' => ['nullable', 'string', 'max:500'],
            'representative_name' => ['nullable', 'string', 'max:160'],
            'cover_image_url' => ['nullable', 'string', 'max:500'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', Rule::in(AwardNominee::STATUSES)],
        ]);

        if ($category->nominees()->count() >= $category->max_nominees) {
            return back()->withErrors(['nominee' => 'This award takes '.$category->max_nominees.' nominees at most — withdraw one first.']);
        }

        $nominee = AwardNominee::query()->create($validated + [
            'award_category_id' => $category->id,
            'position' => $this->nextPosition('award_nominees', ['award_category_id' => $category->id]) + 1,
        ]);

        $this->audit($request, 'admin.awards.nominee_created', $nominee, ['category' => $category->id]);

        return back()->with('status', 'Nominee added.');
    }

    public function updateNominee(Request $request, AwardNominee $nominee): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'name_myanmar' => ['nullable', 'string', 'max:160'],
            'work_title' => ['nullable', 'string', 'max:200'],
            'status' => ['required', Rule::in(AwardNominee::STATUSES)],
            'position' => ['nullable', 'integer', 'min:0', 'max:99'],
        ]);

        // A winner is announced by a revealed result, never by this flag, so refusing to
        // hand-set it keeps "winner" meaning the same thing in every read path.
        if ($validated['status'] === AwardNominee::STATUS_WINNER && ! AwardResult::query()
            ->where('award_nominee_id', $nominee->id)
            ->where('is_winner', true)
            ->where('status', AwardResult::STATUS_REVEALED)
            ->exists()) {
            return back()->withErrors(['nominee' => 'A winner appears when its sealed result is revealed, not before.']);
        }

        $nominee->update($validated + ['position' => (int) ($validated['position'] ?? $nominee->position)]);

        $this->audit($request, 'admin.awards.nominee_updated', $nominee, ['status' => $validated['status']]);

        return back()->with('status', 'Nominee saved.');
    }

    /**
     * Turn a fan's suggestion into a shortlisted nominee.
     */
    public function shortlist(Request $request, AwardNominee $nominee, NominationService $nominations): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $nominations->shortlist($nominee);

        $this->audit($request, 'admin.awards.nominee_shortlisted', $nominee);

        return back()->with('status', $nominee->name.' is on the shortlist.');
    }

    public function destroyNominee(Request $request, AwardNominee $nominee): RedirectResponse
    {
        $this->authorizeAdmin($request);

        if (AwardVote::query()->where('award_nominee_id', $nominee->id)->exists()) {
            return back()->withErrors(['nominee' => 'This nominee already has votes on the ledger. Withdraw it instead of deleting.']);
        }

        $category = $nominee->award_category_id;
        $name = $nominee->name;
        $nominee->delete();

        $this->audit($request, 'admin.awards.nominee_deleted', null, [
            'award_category_id' => $category,
            'name' => $name,
        ]);

        return redirect()
            ->route('admin.awards.editions.show', AwardCategory::query()->findOrFail($category)->award_edition_id)
            ->with('status', 'Nominee removed.');
    }

    /**
     * One juror's mark for one nominee. Jurors score the same nominee once; re-entry is
     * an edit, so a mis-typed 7 cannot become two rows.
     */
    public function storeJuryScore(Request $request, AwardNominee $nominee): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'award_round_id' => ['required', 'integer', Rule::exists('award_rounds', 'id')],
            'juror_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'score' => ['required', 'numeric', 'min:0', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $round = AwardRound::query()->findOrFail((int) $validated['award_round_id']);

        if ((int) $round->award_edition_id !== (int) $nominee->category?->award_edition_id) {
            return back()->withErrors(['award_round_id' => 'That round belongs to a different ceremony.']);
        }

        AwardJuryScore::query()->updateOrCreate(
            [
                'award_round_id' => $round->id,
                'award_nominee_id' => $nominee->id,
                'juror_id' => (int) $validated['juror_id'],
            ],
            [
                'score' => (float) $validated['score'],
                'note' => $validated['note'] ?? null,
            ],
        );

        $nominee->forceFill(['jury_score' => $this->juryAverage($nominee)])->save();

        $this->audit($request, 'admin.awards.jury_score_recorded', $nominee, [
            'round' => $round->id,
            'juror' => (int) $validated['juror_id'],
            'score' => (float) $validated['score'],
        ]);

        return back()->with('status', 'Jury mark recorded for '.$nominee->name.'.');
    }

    /**
     * Compute and seal one category's standings. Nothing public changes here.
     */
    public function seal(Request $request, AwardCategory $category, ResultService $results): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $sealed = $results->seal($category, null, $request->user());

        $this->audit($request, 'admin.awards.category_sealed', $category, ['placements' => $sealed->count()]);

        return back()->with('status', 'Sealed '.$sealed->count().' placements for '.$category->name.'. Nobody can see them until you reveal.');
    }

    public function reveal(Request $request, AwardResult $result, ResultService $results): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $results->reveal($result, $request->user());

        $this->audit($request, 'admin.awards.result_revealed', $result);

        return back()->with('status', 'Result published.');
    }

    public function revealEdition(Request $request, AwardEdition $edition, ResultService $results): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $count = $results->revealEdition($edition, $request->user());

        $this->audit($request, 'admin.awards.edition_revealed', $edition, ['revealed' => $count]);

        return back()->with('status', $count > 0
            ? "{$count} result".($count === 1 ? '' : 's').' published — the ceremony is revealed.'
            : 'There are no sealed results to publish yet.');
    }

    public function settle(Request $request, AwardEdition $edition, ResultService $results): RedirectResponse
    {
        $this->authorizeAdmin($request);

        // settle() is a no-op once the edition is settled, so the difference between
        // "nothing to pay" and "you already paid" has to be read before the call.
        $alreadySettled = $edition->settled_at !== null;
        $split = $results->settle($edition, $request->user());
        $currency = (string) config('atutu.awards.currency', 'ATT');

        if ($alreadySettled) {
            return back()->with('status', 'Already settled — '.$split['collected'].' '.$currency.' has been paid out.');
        }

        if ($split['collected'] === 0) {
            return back()->with('status', 'No boosted-vote revenue to settle.');
        }

        $this->audit($request, 'admin.awards.edition_settled', $edition, $split);

        return back()->with('status', $split['organizer'] > 0
            ? 'Settled '.$split['collected'].' '.$currency.': '.number_format($split['organizer']).' to the organizer, '.number_format($split['platform']).' platform fee.'
            : 'Settled '.$split['collected'].' '.$currency.' as platform revenue — the awards night has no organizer wallet to pay out.');
    }

    public function fraud(Request $request, AwardEdition $edition): View
    {
        $this->authorizeAdmin($request);

        $nomineeIds = $this->nomineeIds($edition);

        return view('admin.awards.fraud', [
            'edition' => $edition,
            'totals' => [
                'votes' => AwardVote::query()->whereIn('award_nominee_id', $nomineeIds)->count(),
                'members' => AwardVote::query()->whereIn('award_nominee_id', $nomineeIds)->distinct()->count('user_id'),
                'paid' => (int) AwardVote::query()->whereIn('award_nominee_id', $nomineeIds)->sum('amount_paid'),
            ],
            'clusters' => $this->clusters($nomineeIds),
            'currency' => (string) config('atutu.awards.currency', 'ATT'),
            'threshold' => (int) config('atutu.awards.fraud.ip_members_per_window', 8),
            'window' => (int) config('atutu.awards.fraud.ip_window_minutes', 60),
        ]);
    }

    /**
     * The evidence a reviewer acts on: how many members share one salted address or one
     * device handle, and how many votes that group carried. The raw address is never
     * stored, so this is as close as anyone gets to it.
     *
     * @return array<string, Collection<int, object>>
     */
    private function clusters(Collection $nomineeIds): array
    {
        $rows = AwardVote::query()
            ->whereIn('award_nominee_id', $nomineeIds)
            ->where('created_at', '>=', now()->subHour())
            ->selectRaw('ip_hash, device_label, COUNT(*) as ballots, COUNT(DISTINCT user_id) as members, SUM(weight) as votes, SUM(amount_paid) as paid')
            ->groupBy('ip_hash', 'device_label')
            ->orderByDesc('members')
            ->limit(60)
            ->get();

        return [
            'last_hour' => $rows,
            'all_time' => AwardVote::query()
                ->whereIn('award_nominee_id', $nomineeIds)
                ->whereNotNull('ip_hash')
                ->selectRaw('ip_hash, COUNT(*) as ballots, COUNT(DISTINCT user_id) as members, SUM(weight) as votes')
                ->groupBy('ip_hash')
                ->orderByDesc('members')
                ->limit(30)
                ->get(),
        ];
    }

    /**
     * Every round of the ceremony with what it has actually collected, so the operator
     * can see a poll that is open but empty instead of guessing.
     *
     * @return Collection<int, array{round: AwardRound, ballots: int, paid: int}>
     */
    private function allRounds(AwardEdition $edition): Collection
    {
        return AwardRound::query()
            ->with('category:id,name')
            ->where('award_edition_id', $edition->id)
            ->orderByDesc('id')
            ->get()
            ->map(fn (AwardRound $round): array => [
                'round' => $round,
                'ballots' => (int) AwardVote::query()->where('award_round_id', $round->id)->count(),
                'paid' => (int) AwardVote::query()->where('award_round_id', $round->id)->sum('amount_paid'),
            ]);
    }

    /**
     * @return array<string, int>
     */
    private function revenue(AwardEdition $edition): array
    {
        $sum = fn (string $source): object => AwardVote::query()
            ->whereIn('award_nominee_id', $this->nomineeIds($edition))
            ->where('source', $source)
            ->selectRaw('COALESCE(SUM(weight), 0) as votes, COALESCE(SUM(amount_paid), 0) as paid')
            ->first();

        $free = $sum(AwardVote::SOURCE_FREE);
        $boost = $sum(AwardVote::SOURCE_BOOST);

        return [
            'free_votes' => (int) $free->votes,
            'boost_votes' => (int) $boost->votes,
            'boost_paid' => (int) $boost->paid,
            'jury_votes' => (int) $sum(AwardVote::SOURCE_JURY)->votes,
            'settled' => $edition->settled_at !== null,
        ];
    }

    /**
     * Everything an operator counts or audits is filed under nominees, so this is the
     * one place that knows how to collect them for a ceremony.
     *
     * @return Collection<int, int>
     */
    private function nomineeIds(AwardEdition $edition): Collection
    {
        return $edition->nominees()->pluck('award_nominees.id');
    }

    private function jurorPool(): Collection
    {
        return User::query()
            ->where('is_admin', true)
            ->orderBy('name')
            ->limit(50)
            ->get(['id', 'name']);
    }

    /**
     * A new row goes to the end of its list, so the operator never has to count by hand.
     *
     * @param  array<string, mixed>  $scope
     */
    private function nextPosition(string $table, array $scope): int
    {
        return (int) DB::table($table)->where($scope)->max('position');
    }

    private function juryAverage(AwardNominee $nominee): float
    {
        return round((float) AwardJuryScore::query()->where('award_nominee_id', $nominee->id)->avg('score'), 2);
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function nullableText(array $validated, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $validated)) {
                $validated[$key] = ($validated[$key] === '' || $validated[$key] === null) ? null : $validated[$key];
            }
        }

        return $validated;
    }

    /**
     * @return array<string, int>
     */
    private function overview(): array
    {
        return [
            'editions' => AwardEdition::query()->count(),
            'voting' => AwardEdition::query()->openForVoting()->count(),
            'categories' => AwardCategory::query()->count(),
            'nominees' => AwardNominee::query()->count(),
            'ballots' => AwardVote::query()->count(),
            'revenue' => (int) AwardVote::query()->sum('amount_paid'),
            'sealed' => AwardResult::query()->where('status', AwardResult::STATUS_SEALED)->count(),
        ];
    }
}
