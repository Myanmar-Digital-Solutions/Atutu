@extends('admin.layouts.app')

@section('title', $game->name)
@section('heading', $game->name)
@section('subheading', $game->slug.' · '.($genreLabels[$game->genre] ?? $game->genre).' · '.ucfirst($game->status))

@section('content')
    @php
        $statusBadges = [
            'draft' => 'is-gray',
            'published' => 'is-green',
            'archived' => 'is-amber',
        ];
        $claimBadges = [
            'pending' => 'is-amber',
            'verified' => 'is-green',
            'rejected' => 'is-gray',
        ];
        $heritage = $game->kind === \App\Modules\Games\Models\Game::KIND_PHYSICAL;
        $wait = (int) ceil($game->minPlaySeconds() / 60);
    @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $game->name }}
                        <span class="badge {{ $statusBadges[$game->status] ?? 'is-gray' }}">{{ ucfirst($game->status) }}</span>
                        <span class="badge {{ $heritage ? 'is-gray' : 'is-blue' }}">{{ $catalog->kindLabel($game) }}</span>
                        @if ($game->is_featured)
                            <span class="badge is-violet">On the banner</span>
                        @endif
                        @if ($game->hasBoard() && ! $game->isPlayable())
                            <span class="badge is-amber">Board with no way to play</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $game->tagline ?: 'No tagline yet' }}
                        · maker {{ $game->publisher ?: 'not credited' }}
                        · {{ $catalog->platformLine($game) }}
                        @if ($game->languageList() !== [])
                            · {{ $game->languageLabels() }}
                        @endif
                    </div>
                    <div class="profile-sub mono">
                        {{ $game->name_myanmar ?: $game->tagline_myanmar ?: 'No Myanmar copy yet' }}
                        @if ($game->hasBoard())
                            · board: {{ $game->bestScoreLine() }} ({{ $game->metricFor(null) }}{{ $game->higher_is_better ? ', higher wins' : ', lower wins' }})
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.games.index') }}">All games</a>
                @if ($game->isPlayable())
                    <a class="btn btn-sm" href="{{ $game->play_url }}" target="_blank" rel="noopener noreferrer">Open the maker's page</a>
                @endif
                <a class="btn btn-sm" href="{{ rtrim(config('app.url'), '/') }}/web/?games={{ $game->slug }}">Open in app</a>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Openings</span>
            <span class="stat-value">{{ number_format($plays['total']) }}</span>
            <span class="stat-hint">Times the shelf handed a player to {{ $game->publisher ?: 'the maker' }}</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Playing now</span>
            <span class="stat-value">{{ number_format($plays['now']) }}</span>
            <span class="stat-hint">{{ number_format($plays['members']) }} members · {{ number_format($plays['guests']) }} guests</span>
        </div>
        <div class="stat">
            <span class="stat-label">Claims</span>
            <span class="stat-value">{{ number_format($plays['claims']) }}</span>
            <span class="stat-hint">{{ $game->hasBoard() ? ($wait > 0 ? 'Needs '.$wait.' minute'.($wait === 1 ? '' : 's').' of play first' : 'No play time needed') : 'No scoreboard on this row' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Points paid</span>
            <span class="stat-value">{{ number_format($plays['paid']) }}</span>
            <span class="stat-hint">Only what a reviewer signed for</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Door state</span>
            <span class="stat-value">{{ $heritage ? 'Rules only' : ($game->isPlayable() ? 'Live' : 'Missing') }}</span>
            <span class="stat-hint">{{ $game->terms_url ? 'Maker terms linked' : 'No terms page recorded' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Shelf status</h2>
            <span class="cell-sub">Publishing a playable row needs a verified https address behind Play; a heritage row is judged on its rules text instead</span>
        </div>
        <div class="panel-body">
            <form class="inline-form" method="POST" action="{{ route('admin.games.status', $game) }}">
                @csrf
                <div class="field">
                    <label for="game_status">Set status</label>
                    <select class="select" id="game_status" name="status">
                        @foreach ($statuses as $option)
                            <option value="{{ $option }}" @selected($game->status === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-primary" type="submit">Save status</button>
            </form>

            <form class="inline-form" method="POST" action="{{ route('admin.games.feature', $game) }}">
                @csrf
                <button class="btn" type="submit">{{ $game->is_featured ? 'Remove from banner' : 'Put on shelf banner' }}</button>
            </form>

            @if ((int) $game->plays_count === 0)
                <form class="inline-form" method="POST" action="{{ route('admin.games.destroy', $game) }}"
                      onsubmit="return confirm('Delete this shelf entry? Once members have opened it, archive it instead so the plays and the claims stay attributable.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete entry</button>
                </form>
            @else
                <span class="cell-sub">Members have opened this game on the ledger, so it can only be archived — its openings and claims stay attributable.</span>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The door</h2>
            <span class="cell-sub">Where Play sends the member, and who is credited for it — Atutu never copies a game it did not make, so this holds addresses, not bytes</span>
        </div>
        <form method="POST" action="{{ route('admin.games.door', $game) }}">
            @csrf
            <div class="form-grid">
                <div class="field full">
                    <label for="play_url">Play address</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('play_url')]) id="play_url" type="url" name="play_url" maxlength="500" value="{{ old('play_url', $game->play_url) }}" placeholder="https://myanmar.opentaxi.world/opentaxi/">
                    <div class="field-help"><span>https only, and never an Atutu address: a link-out hub that re-hosts the maker's file breaks their terms and ours.</span></div>
                    @error('play_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="android_url">Android app</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('android_url')]) id="android_url" type="url" name="android_url" maxlength="500" value="{{ old('android_url', $game->android_url) }}" placeholder="https://play.google.com/store/apps/details?id=…">
                    @error('android_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="ios_url">iPhone app</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('ios_url')]) id="ios_url" type="url" name="ios_url" maxlength="500" value="{{ old('ios_url', $game->ios_url) }}" placeholder="https://apps.apple.com/app/id…">
                    @error('ios_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="door_publisher">Maker</label>
                    <input @class(['input', 'is-invalid' => $errors->has('publisher')]) id="door_publisher" type="text" name="publisher" maxlength="160" value="{{ old('publisher', $game->publisher) }}">
                    <div class="field-help"><span>The person or studio the game is theirs, named as they name themselves.</span></div>
                    @error('publisher')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="publisher_url">Maker's own page</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('publisher_url')]) id="publisher_url" type="url" name="publisher_url" maxlength="500" value="{{ old('publisher_url', $game->publisher_url) }}">
                    @error('publisher_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field full">
                    <label for="attribution">Credit line</label>
                    <textarea @class(['input', 'is-invalid' => $errors->has('attribution')]) id="attribution" name="attribution" rows="2" maxlength="500">{{ old('attribution', $game->attribution) }}</textarea>
                    <div class="field-help"><span>What the maker asks to be said — a licence, an attribution, the map data behind the streets. The member reads this on the game page.</span></div>
                    @error('attribution')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="terms_url">Maker's terms</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('terms_url')]) id="terms_url" type="url" name="terms_url" maxlength="500" value="{{ old('terms_url', $game->terms_url) }}">
                    @error('terms_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="cover_image_url">Cover image URL</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('cover_image_url')]) id="cover_image_url" type="url" name="cover_image_url" maxlength="500" value="{{ old('cover_image_url', $game->cover_image_url) }}">
                    <div class="field-help"><span>Only an image the maker published for sharing. Their art stays theirs, so this field is usually blank.</span></div>
                    @error('cover_image_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save the door</button>
                <span class="cell-sub">Clearing the play address turns the page into a write-up with no Play button — members see no dead link.</span>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Scoreboard</h2>
            <span class="cell-sub">Which number on this game is worth arguing about, and how much play a claim needs behind it before a reviewer reads it</span>
        </div>
        <form method="POST" action="{{ route('admin.games.board', $game) }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="score_metric">Metric key</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('score_metric')]) id="score_metric" type="text" name="score_metric" maxlength="60" value="{{ old('score_metric', $game->score_metric) }}" placeholder="km">
                    <div class="field-help"><span>Lower case, one word. Blank removes the board and stops claims on this page.</span></div>
                    @error('score_metric')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="score_label">Claim label</label>
                    <input @class(['input', 'is-invalid' => $errors->has('score_label')]) id="score_label" type="text" name="score_label" maxlength="80" value="{{ old('score_label', $game->score_label) }}" placeholder="Distance driven">
                    <div class="field-help"><span>What a member claims against — the board's headline.</span></div>
                    @error('score_label')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="score_unit">Unit</label>
                    <input @class(['input', 'is-invalid' => $errors->has('score_unit')]) id="score_unit" type="text" name="score_unit" maxlength="40" value="{{ old('score_unit', $game->score_unit) }}" placeholder="km">
                    @error('score_unit')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="min_play_seconds">Play needed before a claim</label>
                    <input @class(['input', 'is-invalid' => $errors->has('min_play_seconds')]) id="min_play_seconds" type="number" name="min_play_seconds" min="0" max="86400" step="30" value="{{ old('min_play_seconds', $game->min_play_seconds) }}">
                    <div class="field-help"><span>Seconds between opening the door and filing. Zero means a copy-and-paste claim is as good as a played one.</span></div>
                    @error('min_play_seconds')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label class="check">
                        <input type="hidden" name="higher_is_better" value="0">
                        <input type="checkbox" name="higher_is_better" value="1" @checked(old('higher_is_better', $game->higher_is_better))>
                        A bigger number is better
                    </label>
                    <div class="field-help"><span>Off it, the board ranks a fast lap or a short route from the bottom of the column up.</span></div>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save scoreboard</button>
                <span class="cell-sub">Payout per verified claim is {{ number_format((int) config('atutu.games.reward_points', 25)) }} points, and a reviewer can change it per claim.</span>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Verified board</h2>
            <span class="cell-sub">Only what a reviewer signed for. The member's own page shows this same ranking, so it is the number that moves.</span>
        </div>
        @if ($board === [])
            <div class="panel-body"><span class="empty cell-sub">{{ $game->hasBoard() ? 'Nobody has a verified score on this board yet.' : 'This row keeps no scoreboard — its page carries the rules instead.' }}</span></div>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            <th>Member</th>
                            <th class="num">{{ $game->bestScoreLine() }}</th>
                            <th class="num">Claims filed</th>
                            <th>Scored</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($board as $row)
                            <tr>
                                <td class="num">{{ $row['rank'] }}</td>
                                <td>{{ $row['name'] }}</td>
                                <td class="num mono">{{ $row['best_text'] }}</td>
                                <td class="num">{{ number_format($row['claims']) }}</td>
                                <td>{{ $row['scored_at'] ? \Illuminate\Support\Carbon::parse($row['scored_at'])->format('M j, H:i') : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest claims on this game</h2>
            <span class="cell-sub">A number a member typed is a claim until somebody reads it — <a href="{{ route('admin.games.scores') }}">the review desk</a> is where points are spent</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Claimed</th>
                        <th>Their note</th>
                        <th>Status</th>
                        <th class="num">Points</th>
                        <th>Filed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($claims as $claim)
                        <tr>
                            <td>{{ $claim->user?->displayName() ?? 'Former member' }}</td>
                            <td>
                                <span class="mono">{{ $claim->line() }}</span>
                                <span class="cell-sub">{{ $claim->metric }}</span>
                            </td>
                            <td>
                                <span class="cell-sub">{{ $claim->note ?: '—' }}</span>
                                @if ($claim->review_note)
                                    <span class="cell-sub">Reviewer: {{ $claim->review_note }}</span>
                                @endif
                            </td>
                            <td><span class="badge {{ $claimBadges[$claim->status] ?? 'is-gray' }}">{{ ucfirst($claim->status) }}</span></td>
                            <td class="num">{{ number_format((int) $claim->reward_points) }}</td>
                            <td>{{ $claim->created_at?->format('M j, H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No claims on this game yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Shelf entry</h2>
            <span class="cell-sub">What the member reads about the game — the write-up, the genre, the platforms it actually runs on</span>
        </div>
        <form method="POST" action="{{ route('admin.games.update', $game) }}">
            @csrf
            @method('PATCH')
            <div class="form-grid">
                <div class="field">
                    <label for="u-name">Name</label>
                    <input @class(['input', 'is-invalid' => $errors->has('name')]) id="u-name" type="text" name="name" maxlength="200" value="{{ old('name', $game->name) }}" required>
                    @error('name')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-name_myanmar">Myanmar name</label>
                    <input class="input" id="u-name_myanmar" type="text" name="name_myanmar" maxlength="200" value="{{ old('name_myanmar', $game->name_myanmar) }}">
                </div>

                <div class="field">
                    <label for="u-kind">How it is played</label>
                    <select @class(['select', 'is-invalid' => $errors->has('kind')]) id="u-kind" name="kind" required>
                        @foreach ($kinds as $option)
                            <option value="{{ $option }}" @selected(old('kind', $game->kind) === $option)>{{ $option === 'playable' ? 'Playable in a browser or app' : 'Played off a screen' }}</option>
                        @endforeach
                    </select>
                    @error('kind')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-genre">Genre</label>
                    <select @class(['select', 'is-invalid' => $errors->has('genre')]) id="u-genre" name="genre" required>
                        @foreach ($genres as $option)
                            <option value="{{ $option }}" @selected(old('genre', $game->genre) === $option)>{{ $genreLabels[$option] ?? ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    @error('genre')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-tagline">Tagline</label>
                    <input @class(['input', 'is-invalid' => $errors->has('tagline')]) id="u-tagline" type="text" name="tagline" maxlength="200" value="{{ old('tagline', $game->tagline) }}">
                    @error('tagline')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-tagline_myanmar">Myanmar tagline</label>
                    <input class="input" id="u-tagline_myanmar" type="text" name="tagline_myanmar" maxlength="200" value="{{ old('tagline_myanmar', $game->tagline_myanmar) }}">
                </div>

                <div class="field full">
                    <label for="u-description">What the game is</label>
                    <textarea @class(['input', 'is-invalid' => $errors->has('description')]) id="u-description" name="description" rows="5" maxlength="5000">{{ old('description', $game->description) }}</textarea>
                    @error('description')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field full">
                    <label for="u-description_myanmar">What the game is — Myanmar</label>
                    <textarea class="input" id="u-description_myanmar" name="description_myanmar" rows="4" maxlength="5000">{{ old('description_myanmar', $game->description_myanmar) }}</textarea>
                </div>

                <div class="field">
                    <label for="u-controls">How it is controlled</label>
                    <input @class(['input', 'is-invalid' => $errors->has('controls')]) id="u-controls" type="text" name="controls" maxlength="200" value="{{ old('controls', $game->controls) }}">
                    @error('controls')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-age_rating">Age rating</label>
                    <input @class(['input', 'is-invalid' => $errors->has('age_rating')]) id="u-age_rating" type="text" name="age_rating" maxlength="10" value="{{ old('age_rating', $game->age_rating) }}">
                    @error('age_rating')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-released_year">First released</label>
                    <input @class(['input', 'is-invalid' => $errors->has('released_year')]) id="u-released_year" type="number" name="released_year" min="1200" max="{{ (int) date('Y') + 1 }}" value="{{ old('released_year', $game->released_year) }}">
                    @error('released_year')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-origin_country">Country</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('origin_country')]) id="u-origin_country" type="text" name="origin_country" maxlength="2" value="{{ old('origin_country', $game->origin_country) }}">
                    @error('origin_country')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-sort_order">Shelf position</label>
                    <input @class(['input', 'is-invalid' => $errors->has('sort_order')]) id="u-sort_order" type="number" name="sort_order" min="0" max="9999" value="{{ old('sort_order', $game->sort_order) }}">
                    @error('sort_order')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_multiplayer" value="0">
                        <input type="checkbox" name="is_multiplayer" value="1" @checked(old('is_multiplayer', $game->is_multiplayer))>
                        More than one player at a time
                    </label>
                </div>

                @php($selectedPlatforms = (array) old('platforms', $game->platformList()))
                <div class="field full">
                    <label>Runs on</label>
                    <div style="display:flex;flex-wrap:wrap;gap:18px;">
                        @foreach (\App\Modules\Games\Models\Game::PLATFORMS as $option)
                            <label class="check" style="margin:0;">
                                <input type="checkbox" name="platforms[]" value="{{ $option }}" @checked(in_array($option, $selectedPlatforms, true))>
                                {{ $catalog->platformLabel($option) }}
                            </label>
                        @endforeach
                    </div>
                    @error('platforms')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                @php($selectedLanguages = (array) old('languages', $game->languageList()))
                <div class="field full">
                    <label>Languages the game speaks</label>
                    <div style="display:flex;flex-wrap:wrap;gap:18px;">
                        @foreach (['my' => 'Myanmar', 'en' => 'English'] as $code => $label)
                            <label class="check" style="margin:0;">
                                <input type="checkbox" name="languages[]" value="{{ $code }}" @checked(in_array($code, $selectedLanguages, true))>
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    @error('languages')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save shelf entry</button>
                <span class="cell-sub">The slug never changes — members and old links already point at it.</span>
            </div>
        </form>
    </section>
@endsection
