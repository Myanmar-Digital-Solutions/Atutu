@extends('admin.layouts.app')

@section('title', $edition->title)
@section('heading', $edition->title)
@section('subheading', $edition->year.' · '.$edition->slug.' · '.ucfirst(str_replace('_', ' ', $edition->status)))

@section('content')
    @php
        $editionBadges = [
            'draft' => 'is-gray',
            'nominating' => 'is-blue',
            'voting' => 'is-green',
            'judging' => 'is-amber',
            'sealed' => 'is-violet',
            'revealed' => 'is-green',
            'archived' => 'is-gray',
        ];
        $roundBadges = [
            'scheduled' => 'is-blue',
            'open' => 'is-green',
            'closed' => 'is-gray',
            'locked' => 'is-violet',
        ];
        $nomineeBadges = [
            'shortlisted' => 'is-blue',
            'nominated' => 'is-amber',
            'withdrawn' => 'is-gray',
            'winner' => 'is-green',
        ];
        $modeLabels = [
            'fan_vote' => 'Fan vote',
            'jury' => 'Jury only',
            'mixed' => 'Fans + jury',
        ];
        $allBallots = $rounds->sum('ballots');
    @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $edition->title }}
                        <span class="badge {{ $editionBadges[$edition->status] ?? 'is-gray' }}">{{ ucfirst($edition->status) }}</span>
                        @if ($edition->votingOpen())
                            <span class="badge is-green">Ballot open</span>
                        @endif
                        @if ($edition->nominationsOpen())
                            <span class="badge is-blue">Members can nominate</span>
                        @endif
                        @if ($edition->isRevealed())
                            <span class="badge is-violet">Winners public</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $edition->city ?: 'City not set' }}
                        · host {{ $edition->host_name ?: '—' }}
                        · broadcaster {{ $edition->broadcaster_name ?: '—' }}
                        · envelope {{ $edition->reveal_at?->format('M j, Y H:i') ?? 'unscheduled' }}
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.awards.index') }}">All ceremonies</a>
                @if ($edition->event)
                    <a class="btn btn-sm" href="{{ route('admin.events.show', $edition->event) }}">Awards night</a>
                @endif
                <a class="btn btn-sm" href="{{ route('admin.awards.editions.fraud', $edition) }}">Vote audit</a>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Awards</span>
            <span class="stat-value">{{ number_format($edition->categories->count()) }}</span>
            <span class="stat-hint">{{ number_format($edition->categories->where('judging_mode', 'fan_vote')->count()) }} decided by fans</span>
        </div>
        <div class="stat">
            <span class="stat-label">Nominees</span>
            <span class="stat-value">{{ number_format($nominees->flatten()->count()) }}</span>
            <span class="stat-hint">{{ number_format($pending->count()) }} member suggestions waiting</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Ballots</span>
            <span class="stat-value">{{ number_format($allBallots) }}</span>
            <span class="stat-hint">{{ number_format($revenue['boost_votes']) }} bought · {{ number_format($revenue['free_votes']) }} free</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Boost revenue</span>
            <span class="stat-value">{{ number_format($revenue['boost_paid']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · {{ $revenue['settled'] ? 'settled' : 'not settled' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Sealed envelopes</span>
            <span class="stat-value">{{ number_format($results->flatten()->where('status', 'sealed')->count()) }}</span>
            <span class="stat-hint">{{ number_format($results->flatten()->where('status', 'revealed')->count()) }} published</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ceremony timeline</h2>
            <span class="cell-sub">Reveal publishes every sealed envelope at once; opening a ballot needs a round with an allowance and a price</span>
        </div>
        <div class="panel-body">
            <form class="inline-form" method="POST" action="{{ route('admin.awards.editions.status', $edition) }}">
                @csrf
                <div class="field">
                    <label for="edition_status">Set status</label>
                    <select class="select" id="edition_status" name="status">
                        @foreach ($statuses as $option)
                            <option value="{{ $option }}" @selected($edition->status === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-primary" type="submit">Save status</button>
            </form>

            @if ($results->flatten()->isNotEmpty())
                <form class="inline-form" method="POST" action="{{ route('admin.awards.editions.reveal', $edition) }}" onsubmit="return confirm('Publish every sealed envelope? Winners become public and cannot be taken back down.');">
                    @csrf
                    <div class="field">
                        <label>Reveal everything</label>
                        <div class="cell-sub">For when the presenter has opened all the envelopes on the night.</div>
                    </div>
                    <button class="btn" type="submit">Reveal all</button>
                </form>
            @endif

            <form class="inline-form" method="POST" action="{{ route('admin.awards.editions.settle', $edition) }}" onsubmit="return confirm('Split this ceremony’s boosted-vote revenue between the organizer and the platform?');">
                @csrf
                <div class="field">
                    <label>Settle revenue</label>
                    <div class="cell-sub">The organizer keeps {{ number_format($shareBps / 100, 1) }}%; the rest is the platform fee.</div>
                </div>
                <button class="btn {{ $revenue['settled'] ? '' : 'btn-primary' }}" type="submit">
                    {{ $revenue['settled'] ? 'Re-run settlement' : 'Settle now' }}
                </button>
            </form>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Rounds</h2>
            <span class="cell-sub">A round carries the free allowance, the boost price and the lock</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Round</th>
                        <th>Award</th>
                        <th>Status</th>
                        <th class="num">Free / per day</th>
                        <th class="num">Votes per {{ \App\Modules\Wallet\Support\Money::label($currency) }}</th>
                        <th class="num">Boost cap</th>
                        <th class="num">Ballots</th>
                        <th class="num">Paid</th>
                        <th>Window</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rounds as $row)
                        @php $round = $row['round']; @endphp
                        <tr>
                            <td>
                                <strong>{{ $round->name }}</strong>
                                <span class="cell-sub">{{ ucfirst($round->kind) }}{{ $round->results_locked_at ? ' · locked '.$round->results_locked_at->format('M j, Y H:i') : '' }}</span>
                            </td>
                            <td>{{ $round->category?->name ?? 'Whole ceremony' }}</td>
                            <td><span class="badge {{ $roundBadges[$round->status] ?? 'is-gray' }}">{{ ucfirst($round->status) }}</span></td>
                            <td class="num">{{ (int) $round->free_votes_per_member }} / {{ (int) $round->free_votes_per_day }}</td>
                            <td class="num">{{ $round->pricesBoosts() ? (int) $round->votes_per_att : '—' }}</td>
                            <td class="num">{{ $round->boost_allowed ? number_format((int) $round->max_boost_per_member) : 'off' }}</td>
                            <td class="num">{{ number_format($row['ballots']) }}</td>
                            <td class="num">{{ number_format($row['paid']) }}</td>
                            <td>
                                <span class="cell-sub">
                                    {{ $round->starts_at?->format('M j, Y H:i') ?? 'opens now' }}
                                    → {{ $round->ends_at?->format('M j, Y H:i') ?? '—' }}
                                </span>
                            </td>
                            <td>
                                <form class="inline-form" method="POST" action="{{ route('admin.awards.rounds.status', $round) }}">
                                    @csrf
                                    <select class="select" name="status" aria-label="Status for {{ $round->name }}">
                                        @foreach ($roundStatuses as $option)
                                            <option value="{{ $option }}" @selected($round->status === $option)>{{ ucfirst($option) }}</option>
                                        @endforeach
                                    </select>
                                    <button class="btn btn-muted btn-sm" type="submit">Set</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="empty">No rounds yet. Open a ballot below and one is created for you.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Open the ballot</h2>
            <span class="cell-sub">Starts voting for the whole ceremony, or for one award if you pick one</span>
        </div>
        <form method="POST" action="{{ route('admin.awards.editions.voting', $edition) }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="vote_category">Award</label>
                    <select class="select" id="vote_category" name="award_category_id">
                        <option value="">Whole ceremony</option>
                        @foreach ($edition->categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="round_name">Round name</label>
                    <input class="input" id="round_name" type="text" name="name" maxlength="120" value="{{ old('name', 'Fan vote') }}" required>
                </div>

                <div class="field">
                    <label for="round_starts">Opens</label>
                    <input class="input" id="round_starts" type="datetime-local" name="starts_at" value="{{ now()->format('Y-m-d\TH:i') }}">
                </div>

                <div class="field">
                    <label for="round_ends">Closes</label>
                    <input @class(['input', 'is-invalid' => $errors->has('ends_at')]) id="round_ends" type="datetime-local" name="ends_at"
                           value="{{ $edition->voting_ends_at?->format('Y-m-d\TH:i') ?? now()->addDays(7)->format('Y-m-d\TH:i') }}">
                    @error('ends_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="free_votes">Free votes per member</label>
                    <input class="input" id="free_votes" type="number" name="free_votes_per_member" min="0" max="100" value="{{ config('atutu.awards.default_free_votes', 1) }}">
                </div>

                <div class="field">
                    <label for="free_votes_day">Free votes per day</label>
                    <input class="input" id="free_votes_day" type="number" name="free_votes_per_day" min="0" max="100" value="1">
                </div>

                <div class="field">
                    <label for="votes_per_att">Boost price (votes per {{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                    <input class="input" id="votes_per_att" type="number" name="votes_per_att" min="0" max="10000" value="{{ $boost['votes_per_att'] ?? 1 }}">
                    <div class="field-help"><span>0 turns paid boosts off for this round.</span></div>
                </div>

                <div class="field">
                    <label for="boost_cap">Boost cap per member (votes)</label>
                    <input class="input" id="boost_cap" type="number" name="max_boost_per_member" min="0" max="100000" value="200">
                </div>

                <div class="field">
                    <label for="boost_allowed">Paid boosts</label>
                    <select class="select" id="boost_allowed" name="boost_allowed">
                        <option value="1">Allowed</option>
                        <option value="0">Free votes only</option>
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Open the ballot</button>
                <span class="cell-sub">A fan's boost spend is capped between {{ number_format($boost['min_amount'] ?? 100) }} and {{ \App\Modules\Wallet\Support\Money::format($boost['max_amount'] ?? 100000, $currency) }} per ballot.</span>
            </div>
        </form>
    </section>

    @if ($pending->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Member nominations</h2>
                <span class="cell-sub">Suggestions from the nomination form — shortlist the ones that belong on the ballot</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Nominee</th>
                            <th>Award</th>
                            <th>Suggested by</th>
                            <th class="num">Support</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pending as $nominee)
                            <tr>
                                <td>
                                    <strong>{{ $nominee->name }}</strong>
                                    <span class="cell-sub">{{ $nominee->work_title ?: 'No work given' }} · suggested {{ $nominee->created_at?->format('M j') }}</span>
                                </td>
                                <td>{{ $nominee->category?->name }}</td>
                                <td>
                                    @if ($nominee->supporter)
                                        <a href="{{ route('admin.users.show', $nominee->user_id) }}">{{ $nominee->supporter->displayName() }}</a>
                                    @else
                                        <span class="cell-sub">—</span>
                                    @endif
                                </td>
                                <td class="num">{{ number_format((int) $nominee->nominations_count) }}</td>
                                <td>
                                    <form class="inline-form" method="POST" action="{{ route('admin.awards.nominees.shortlist', $nominee) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-primary" type="submit">Add to shortlist</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @forelse ($edition->categories as $category)
        @php
            $categoryNominees = $nominees->get($category->id, collect());
            $categoryResults = $results->get($category->id, collect());
            $scoringRounds = $rounds->filter(
                fn (array $row): bool => $row['round']->award_category_id === null
                    || $row['round']->award_category_id === $category->id
            );
        @endphp
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">{{ $category->name }}</h2>
                <span class="cell-sub">
                    {{ $modeLabels[$category->judging_mode] ?? $category->judging_mode }}
                    @if ($category->jury_weight_bps > 0)
                        · jury weighs {{ number_format($category->jury_weight_bps / 100, 1) }}%
                    @endif
                    · {{ $categoryNominees->count() }}/{{ $category->max_nominees }} nominees
                    · {{ $category->status }}
                </span>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Nominee</th>
                            <th>Work</th>
                            <th>Status</th>
                            <th class="num">Votes</th>
                            <th class="num">Jury</th>
                            <th>Sealed envelope</th>
                            <th>Jury mark</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($categoryNominees as $nominee)
                            <tr>
                                <td>
                                    <strong>{{ $nominee->name }}</strong>
                                    @if ($nominee->name_myanmar)
                                        <span class="cell-sub">{{ $nominee->name_myanmar }}</span>
                                    @endif
                                </td>
                                <td>{{ $nominee->work_title ?: '—' }}</td>
                                <td><span class="badge {{ $nomineeBadges[$nominee->status] ?? 'is-gray' }}">{{ ucfirst($nominee->status) }}</span></td>
                                <td class="num">{{ number_format((int) $nominee->votes_count) }}</td>
                                <td class="num">{{ number_format((float) $nominee->jury_score, 1) }}</td>
                                <td>
                                    @php $result = $categoryResults->firstWhere('award_nominee_id', $nominee->id); @endphp
                                    @if ($result)
                                        <span class="badge {{ $result->is_winner ? 'is-green' : 'is-gray' }}">{{ $result->is_winner ? 'Winner' : 'Place '.$result->placement }}</span>
                                        <span class="cell-sub">{{ $result->isRevealed() ? 'published' : 'sealed' }} · final {{ number_format((float) $result->final_score, 2) }}</span>
                                        @if (! $result->isRevealed())
                                            <form class="inline-form" method="POST" action="{{ route('admin.awards.results.reveal', $result) }}" onsubmit="return confirm('Publish this result? It cannot be taken back down.');">
                                                @csrf
                                                <button class="btn btn-sm btn-primary" type="submit">Reveal</button>
                                            </form>
                                        @endif
                                    @else
                                        <span class="cell-sub">Not sealed</span>
                                    @endif
                                </td>
                                <td>
                                    <form class="inline-form" method="POST" action="{{ route('admin.awards.nominees.jury', $nominee) }}">
                                        @csrf
                                        <div class="field">
                                            <label>Juror</label>
                                            <select class="select" name="juror_id" aria-label="Juror for {{ $nominee->name }}">
                                                @foreach ($jurors as $juror)
                                                    <option value="{{ $juror->id }}">{{ $juror->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="field">
                                            <label>Round</label>
                                            <select class="select" name="award_round_id" aria-label="Round for {{ $nominee->name }}">
                                                @forelse ($scoringRounds as $row)
                                                    <option value="{{ $row['round']->id }}">{{ $row['round']->name }}</option>
                                                @empty
                                                    <option value="">No round yet</option>
                                                @endforelse
                                            </select>
                                        </div>
                                        <div class="field">
                                            <label>Score</label>
                                            <input class="input" type="number" name="score" min="0" max="100" step="0.01" style="width: 92px" required>
                                        </div>
                                        <button class="btn btn-muted btn-sm" type="submit">Save mark</button>
                                    </form>
                                </td>
                                <td>
                                    <form class="inline-form" method="POST" action="{{ route('admin.awards.nominees.update', $nominee) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="name" value="{{ $nominee->name }}">
                                        <select class="select" name="status" aria-label="Status for {{ $nominee->name }}">
                                            @foreach ($nomineeStatuses as $option)
                                                <option value="{{ $option }}" @selected($nominee->status === $option)>{{ ucfirst($option) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-muted btn-sm" type="submit">Set</button>
                                    </form>
                                    <form class="inline-form" method="POST" action="{{ route('admin.awards.nominees.destroy', $nominee) }}" onsubmit="return confirm('Remove this nominee from the shortlist?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-danger btn-sm" type="submit">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="empty">Nobody shortlisted yet — add nominees below or approve member nominations.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="panel-body">
                <form class="inline-form" method="POST" action="{{ route('admin.awards.categories.seal', $category) }}" onsubmit="return confirm('Compute and seal this award? The round is locked and no further votes count.');">
                    @csrf
                    <div class="field">
                        <label>Seal this award</label>
                        <div class="cell-sub">Fans keep seeing the last published tally, not this one.</div>
                    </div>
                    <button class="btn btn-primary btn-sm" type="submit">Seal</button>
                </form>

                <form class="inline-form" method="POST" action="{{ route('admin.awards.categories.destroy', $category) }}" onsubmit="return confirm('Delete this award and its nominees?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger btn-sm" type="submit">Delete award</button>
                </form>
            </div>

            <form method="POST" action="{{ route('admin.awards.categories.update', $category) }}">
                @csrf
                @method('PATCH')
                <div class="form-grid">
                    <div class="field">
                        <label for="category_name_{{ $category->id }}">Award name</label>
                        <input class="input" id="category_name_{{ $category->id }}" type="text" name="name" maxlength="160" value="{{ $category->name }}" required>
                    </div>

                    <div class="field">
                        <label for="category_myanmar_{{ $category->id }}">Myanmar name</label>
                        <input class="input" id="category_myanmar_{{ $category->id }}" type="text" name="name_myanmar" maxlength="160" value="{{ $category->name_myanmar }}">
                    </div>

                    <div class="field">
                        <label for="category_mode_{{ $category->id }}">Decided by</label>
                        <select class="select" id="category_mode_{{ $category->id }}" name="judging_mode">
                            @foreach ($judgingModes as $mode)
                                <option value="{{ $mode }}" @selected($category->judging_mode === $mode)>{{ $modeLabels[$mode] ?? $mode }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="category_weight_{{ $category->id }}">Jury weight (bps)</label>
                        <input class="input" id="category_weight_{{ $category->id }}" type="number" name="jury_weight_bps" min="0" max="10000" step="100" value="{{ $category->jury_weight_bps }}">
                        <div class="field-help"><span>Only used when the award is not a pure fan vote.</span></div>
                    </div>

                    <div class="field">
                        <label for="category_max_{{ $category->id }}">Max nominees</label>
                        <input class="input" id="category_max_{{ $category->id }}" type="number" name="max_nominees" min="2" max="20" value="{{ $category->max_nominees }}">
                    </div>

                    <div class="field">
                        <label for="category_status_{{ $category->id }}">Visibility</label>
                        <select class="select" id="category_status_{{ $category->id }}" name="status">
                            @foreach ($categoryStatuses as $option)
                                <option value="{{ $option }}" @selected($category->status === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field">
                        <label for="category_position_{{ $category->id }}">Order</label>
                        <input class="input" id="category_position_{{ $category->id }}" type="number" name="position" min="0" max="99" value="{{ $category->position }}">
                    </div>

                    <div class="field full">
                        <label for="category_rules_{{ $category->id }}">Description shown on the ballot</label>
                        <textarea class="input" id="category_rules_{{ $category->id }}" name="description" rows="2" maxlength="2000">{{ $category->description }}</textarea>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary btn-sm" type="submit">Save award</button>
                </div>
            </form>

            <form method="POST" action="{{ route('admin.awards.nominees.store', $category) }}">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="nominee_name_{{ $category->id }}">Nominee</label>
                        <input class="input" id="nominee_name_{{ $category->id }}" type="text" name="name" maxlength="160" placeholder="Artist, song or album" required>
                    </div>

                    <div class="field">
                        <label for="nominee_myanmar_{{ $category->id }}">Myanmar name</label>
                        <input class="input" id="nominee_myanmar_{{ $category->id }}" type="text" name="name_myanmar" maxlength="160">
                    </div>

                    <div class="field">
                        <label for="nominee_work_{{ $category->id }}">Work</label>
                        <input class="input" id="nominee_work_{{ $category->id }}" type="text" name="work_title" maxlength="200" placeholder="Song or album the nomination is for">
                    </div>

                    <div class="field">
                        <label for="nominee_status_{{ $category->id }}">Status</label>
                        <select class="select" id="nominee_status_{{ $category->id }}" name="status">
                            <option value="shortlisted">Shortlisted</option>
                            <option value="withdrawn">Withdrawn</option>
                        </select>
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-sm" type="submit">Add nominee</button>
                    <span class="cell-sub">Only shortlisted nominees can collect votes.</span>
                </div>
            </form>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body">
                <p class="empty">No awards in this ceremony yet. Add one below before opening a ballot.</p>
            </div>
        </section>
    @endforelse

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add an award</h2>
            <span class="cell-sub">Categories are ordered as they will be announced on stage</span>
        </div>
        <form method="POST" action="{{ route('admin.awards.categories.store', $edition) }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="new_category_name">Award name</label>
                    <input @class(['input', 'is-invalid' => $errors->has('name')]) id="new_category_name" type="text" name="name" maxlength="160" value="{{ old('name') }}" placeholder="Song of the Year" required>
                    @error('name')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="new_category_slug">Slug</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('slug')]) id="new_category_slug" type="text" name="slug" maxlength="140" pattern="[a-z0-9-]+" value="{{ old('slug') }}" placeholder="song-of-the-year" required>
                    @error('slug')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="new_category_myanmar">Myanmar name</label>
                    <input class="input" id="new_category_myanmar" type="text" name="name_myanmar" maxlength="160" value="{{ old('name_myanmar') }}">
                </div>

                <div class="field">
                    <label for="new_category_mode">Decided by</label>
                    <select class="select" id="new_category_mode" name="judging_mode">
                        @foreach ($judgingModes as $mode)
                            <option value="{{ $mode }}">{{ $modeLabels[$mode] ?? $mode }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="new_category_weight">Jury weight (bps)</label>
                    <input class="input" id="new_category_weight" type="number" name="jury_weight_bps" min="0" max="10000" step="100" value="0">
                </div>

                <div class="field">
                    <label for="new_category_max">Max nominees</label>
                    <input class="input" id="new_category_max" type="number" name="max_nominees" min="2" max="20" value="10">
                </div>

                <div class="field">
                    <label for="new_category_icon">Icon</label>
                    <input class="input" id="new_category_icon" type="text" name="icon" maxlength="40" value="{{ old('icon', 'music_note') }}">
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Add award</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ceremony details</h2>
            <span class="cell-sub">Timings here are what the fan-facing countdown reads</span>
        </div>
        <form method="POST" action="{{ route('admin.awards.editions.update', $edition) }}">
            @csrf
            @method('PATCH')
            <div class="form-grid">
                <div class="field">
                    <label for="edition_title">Title</label>
                    <input @class(['input', 'is-invalid' => $errors->has('title')]) id="edition_title" type="text" name="title" maxlength="160" value="{{ old('title', $edition->title) }}" required>
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="edition_title_myanmar">Myanmar title</label>
                    <input class="input" id="edition_title_myanmar" type="text" name="title_myanmar" maxlength="160" value="{{ old('title_myanmar', $edition->title_myanmar) }}">
                </div>

                <div class="field">
                    <label for="edition_year">Year</label>
                    <input class="input" id="edition_year" type="number" name="year" min="1990" max="2999" value="{{ old('year', $edition->year) }}" required>
                </div>

                <div class="field">
                    <label for="edition_event">Awards night</label>
                    <select class="select" id="edition_event" name="booking_event_id">
                        <option value="">None</option>
                        @foreach ($events as $event)
                            <option value="{{ $event->id }}" @selected($edition->booking_event_id === $event->id)>{{ $event->title }}</option>
                        @endforeach
                    </select>
                    <div class="field-help"><span>The live show this ceremony is broadcast from.</span></div>
                </div>

                <div class="field">
                    <label for="edition_host">Host</label>
                    <input class="input" id="edition_host" type="text" name="host_name" maxlength="160" value="{{ old('host_name', $edition->host_name) }}">
                </div>

                <div class="field">
                    <label for="edition_broadcaster">Broadcaster</label>
                    <input class="input" id="edition_broadcaster" type="text" name="broadcaster_name" maxlength="160" value="{{ old('broadcaster_name', $edition->broadcaster_name) }}">
                </div>

                <div class="field">
                    <label for="edition_city">City</label>
                    <input class="input" id="edition_city" type="text" name="city" maxlength="120" value="{{ old('city', $edition->city) }}">
                </div>

                <div class="field">
                    <label for="edition_nominations">Nominations</label>
                    <select class="select" id="edition_nominations" name="allow_member_nominations">
                        <option value="1" @selected($edition->allow_member_nominations)>Members may nominate</option>
                        <option value="0" @selected(! $edition->allow_member_nominations)>Shortlist only</option>
                    </select>
                </div>

                <div class="field">
                    <label for="edition_nomination_cap">Nominations per member</label>
                    <input class="input" id="edition_nomination_cap" type="number" name="max_nominations_per_member" min="0" max="100" value="{{ $edition->max_nominations_per_member }}">
                </div>

                <div class="field">
                    <label for="edition_nomination_starts">Nomination window opens</label>
                    <input class="input" id="edition_nomination_starts" type="datetime-local" name="nomination_starts_at" value="{{ $edition->nomination_starts_at?->format('Y-m-d\TH:i') }}">
                </div>

                <div class="field">
                    <label for="edition_nomination_ends">Nomination window closes</label>
                    <input @class(['input', 'is-invalid' => $errors->has('nomination_ends_at')]) id="edition_nomination_ends" type="datetime-local" name="nomination_ends_at" value="{{ $edition->nomination_ends_at?->format('Y-m-d\TH:i') }}">
                    @error('nomination_ends_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="edition_reveal_at">Envelope opens</label>
                    <input @class(['input', 'is-invalid' => $errors->has('reveal_at')]) id="edition_reveal_at" type="datetime-local" name="reveal_at" value="{{ $edition->reveal_at?->format('Y-m-d\TH:i') }}">
                    <div class="field-help"><span>Winners go public on the site once this passes, even if nobody clicks reveal.</span></div>
                    @error('reveal_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="edition_cover">Cover image URL</label>
                    <input class="input" id="edition_cover" type="url" name="cover_image_url" maxlength="500" value="{{ old('cover_image_url', $edition->cover_image_url) }}">
                </div>

                <div class="field full">
                    <label for="edition_rules">Rules shown on the ballot</label>
                    <textarea class="input" id="edition_rules" name="rules" rows="3" maxlength="4000">{{ old('rules', $edition->rules) }}</textarea>
                </div>

                <div class="field full">
                    <label for="edition_description">Description</label>
                    <textarea class="input" id="edition_description" name="description" rows="3" maxlength="4000">{{ old('description', $edition->description) }}</textarea>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save details</button>
            </div>
        </form>
    </section>
@endsection
