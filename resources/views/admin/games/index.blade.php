@extends('admin.layouts.app')

@section('title', 'Games')
@section('heading', 'Games')
@section('subheading', 'The shelf of Myanmar-made games, the door each one opens onto the maker, and the score claims behind it')

@section('content')
    @php
        $statusBadges = [
            'draft' => 'is-gray',
            'published' => 'is-green',
            'archived' => 'is-amber',
        ];
        $heads = array_sum($playing);
    @endphp

    @if (! $enabled)
        <div class="flash" role="status">The Games shelf is currently disabled in settings. Members cannot open the shelf, count a play, or file a score claim.</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">On the shelf</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published · {{ number_format($stats['playable']) }} playable</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Playing now</span>
            <span class="stat-value">{{ number_format($heads) }}</span>
            <span class="stat-hint">Opened in the last {{ (int) config('atutu.games.playing_window_minutes', 15) }} minutes</span>
        </div>
        <div class="stat">
            <span class="stat-label">Openings</span>
            <span class="stat-value">{{ number_format($stats['plays']) }}</span>
            <span class="stat-hint">Counted when the door is handed over</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">No door yet</span>
            <span class="stat-value">{{ number_format($stats['no_door']) }}</span>
            <span class="stat-hint">Published playable rows with nothing to link to</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Claims to read</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <a class="stat-hint" href="{{ route('admin.games.scores') }}">{{ number_format($stats['verified']) }} verified · {{ number_format($stats['paid']) }} points paid</a>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($games->total()) }} shelf entries match this view</span>
        </div>
        <form method="GET" action="{{ route('admin.games.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, maker or tagline" maxlength="80">
            <select class="select" name="genre">
                <option value="all">Any genre</option>
                @foreach ($genres as $option)
                    <option value="{{ $option }}" @selected($genre === $option)>{{ $genreLabels[$option] ?? ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="kind">
                <option value="all">Any kind</option>
                @foreach ($kinds as $option)
                    <option value="{{ $option }}" @selected($kind === $option)>{{ $option === 'playable' ? 'Playable in a browser' : 'Played off a screen' }}</option>
                @endforeach
            </select>
            <select class="select" name="status">
                <option value="all">Any status</option>
                @foreach ($statuses as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.games.index') }}">Reset</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The shelf</h2>
            <span class="cell-sub">Atutu ships no playable byte of its own — each row holds the maker's address, their credit line, and a scoreboard worth arguing about</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Game</th>
                        <th>Genre</th>
                        <th>Door</th>
                        <th>Board</th>
                        <th class="num">Openings</th>
                        <th class="num">Now</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($games as $game)
                        <tr>
                            <td>
                                <a href="{{ route('admin.games.show', $game) }}"><strong>{{ $game->name }}</strong></a>
                                <span class="cell-sub">
                                    {{ $game->slug }}
                                    {{ $game->name_myanmar ? ' · '.$game->name_myanmar : '' }}
                                    {{ $game->publisher ? ' · '.$game->publisher : '' }}
                                </span>
                            </td>
                            <td>
                                {{ $genreLabels[$game->genre] ?? $game->genre }}
                                <span class="cell-sub">{{ $catalog->kindLabel($game) }}</span>
                            </td>
                            <td>
                                @if ($game->isPlayable())
                                    <span class="cell-sub mono">{{ parse_url((string) $game->play_url, PHP_URL_HOST) }}</span>
                                    @if ($game->android_url || $game->ios_url)
                                        <span class="badge is-blue">Store link</span>
                                    @endif
                                @elseif ($game->kind === \App\Modules\Games\Models\Game::KIND_PHYSICAL)
                                    <span class="badge is-gray">No door by design</span>
                                @else
                                    <span class="badge is-amber">No address</span>
                                @endif
                            </td>
                            <td>
                                @if ($game->hasBoard())
                                    <span class="mono">{{ $game->bestScoreLine() }}</span>
                                    <span class="cell-sub">{{ $game->higher_is_better ? 'higher wins' : 'lower wins' }} · {{ $game->metricFor(null) }}</span>
                                @else
                                    <span class="cell-sub">No scoreboard</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($game->plays_count) }}</td>
                            <td class="num">{{ number_format($playing[$game->id] ?? 0) }}</td>
                            <td>
                                <span class="badge {{ $statusBadges[$game->status] ?? 'is-gray' }}">{{ ucfirst($game->status) }}</span>
                                @if ($game->is_featured)
                                    <span class="badge is-violet">Banner</span>
                                @endif
                            </td>
                            <td><a class="btn btn-sm" href="{{ route('admin.games.show', $game) }}">Open shelf entry</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">Nothing on the shelf yet. Add a game below — it stays a draft until you publish it.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $games->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add a game to the shelf</h2>
            <span class="cell-sub">Write what it is and who made it. The maker's own play address goes on the next screen, so a rehearsal never publishes a dead link.</span>
        </div>
        <form method="POST" action="{{ route('admin.games.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input @class(['input', 'is-invalid' => $errors->has('name')]) id="name" type="text" name="name" maxlength="200" value="{{ old('name') }}" placeholder="OpenTaxi" required>
                    @error('name')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="name_myanmar">Myanmar name</label>
                    <input class="input" id="name_myanmar" type="text" name="name_myanmar" maxlength="200" value="{{ old('name_myanmar') }}">
                </div>

                <div class="field">
                    <label for="slug">Slug</label>
                    <input class="input mono" id="slug" type="text" name="slug" pattern="[a-z0-9-]+" maxlength="180" value="{{ old('slug') }}" placeholder="leave blank to generate">
                    <div class="field-help"><span>The address members share. It does not change after the row exists.</span></div>
                </div>

                <div class="field">
                    <label for="kind">How it is played</label>
                    <select @class(['select', 'is-invalid' => $errors->has('kind')]) id="kind" name="kind" required>
                        @foreach ($kinds as $option)
                            <option value="{{ $option }}" @selected(old('kind', 'playable') === $option)>{{ $option === 'playable' ? 'Playable in a browser or app' : 'Played off a screen' }}</option>
                        @endforeach
                    </select>
                    @error('kind')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="genre">Genre</label>
                    <select @class(['select', 'is-invalid' => $errors->has('genre')]) id="genre" name="genre" required>
                        @foreach ($genres as $option)
                            <option value="{{ $option }}" @selected(old('genre', 'casual') === $option)>{{ $genreLabels[$option] ?? ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    @error('genre')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="publisher">Maker</label>
                    <input @class(['input', 'is-invalid' => $errors->has('publisher')]) id="publisher" type="text" name="publisher" maxlength="160" value="{{ old('publisher') }}" placeholder="Nyein Chan Ko Ko">
                    @error('publisher')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="tagline">Tagline</label>
                    <input @class(['input', 'is-invalid' => $errors->has('tagline')]) id="tagline" type="text" name="tagline" maxlength="200" value="{{ old('tagline') }}" placeholder="Drive Yangon, one fare at a time">
                    @error('tagline')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="tagline_myanmar">Myanmar tagline</label>
                    <input class="input" id="tagline_myanmar" type="text" name="tagline_myanmar" maxlength="200" value="{{ old('tagline_myanmar') }}">
                </div>

                <div class="field full">
                    <label for="description">What the game is</label>
                    <textarea @class(['input', 'is-invalid' => $errors->has('description')]) id="description" name="description" rows="4" maxlength="5000" placeholder="Where it runs, what you do, and why it is on Atutu's shelf.">{{ old('description') }}</textarea>
                    <div class="field-help"><span>A published row with only a name tells a member nothing, so the shelf refuses to publish it.</span></div>
                    @error('description')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field full">
                    <label for="description_myanmar">What the game is — Myanmar</label>
                    <textarea class="input" id="description_myanmar" name="description_myanmar" rows="3" maxlength="5000">{{ old('description_myanmar') }}</textarea>
                </div>

                <div class="field">
                    <label for="controls">How it is controlled</label>
                    <input @class(['input', 'is-invalid' => $errors->has('controls')]) id="controls" type="text" name="controls" maxlength="200" value="{{ old('controls') }}" placeholder="W A S D or the arrow keys">
                    @error('controls')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="released_year">First released</label>
                    <input @class(['input', 'is-invalid' => $errors->has('released_year')]) id="released_year" type="number" name="released_year" min="1200" max="{{ (int) date('Y') + 1 }}" value="{{ old('released_year') }}">
                    <div class="field-help"><span>A chinlone board is centuries old — that is the point of the year field.</span></div>
                    @error('released_year')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="age_rating">Age rating</label>
                    <input @class(['input', 'is-invalid' => $errors->has('age_rating')]) id="age_rating" type="text" name="age_rating" maxlength="10" value="{{ old('age_rating') }}" placeholder="3+">
                    @error('age_rating')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="origin_country">Country</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('origin_country')]) id="origin_country" type="text" name="origin_country" maxlength="2" value="{{ old('origin_country', 'MM') }}">
                    @error('origin_country')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="sort_order">Shelf position</label>
                    <input @class(['input', 'is-invalid' => $errors->has('sort_order')]) id="sort_order" type="number" name="sort_order" min="0" max="9999" value="{{ old('sort_order', 0) }}">
                    @error('sort_order')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        @foreach ($statuses as $option)
                            <option value="{{ $option }}" @selected(old('status', 'draft') === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>

                @php($selectedPlatforms = (array) old('platforms', []))
                <div class="field full">
                    <label>Runs on</label>
                    <div style="display:flex;flex-wrap:wrap;gap:18px;">
                        @foreach ($platforms as $option)
                            <label class="check" style="margin:0;">
                                <input type="checkbox" name="platforms[]" value="{{ $option }}" @checked(in_array($option, $selectedPlatforms, true))>
                                {{ $catalog->platformLabel($option) }}
                            </label>
                        @endforeach
                    </div>
                    <div class="field-help"><span>Leave blank and the shelf prints the kind's own default — browser for a playable row, off-screen for a heritage one.</span></div>
                    @error('platforms')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field full">
                    <label>Languages the game speaks</label>
                    @php($selectedLanguages = (array) old('languages', []))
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

                <div class="field">
                    <label class="check">
                        <input type="hidden" name="is_multiplayer" value="0">
                        <input type="checkbox" name="is_multiplayer" value="1" @checked(old('is_multiplayer'))>
                        More than one player at a time
                    </label>
                    <div class="field-help"><span>The shelf says "you can play it together" only when the maker actually publishes that.</span></div>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Add to shelf</button>
                <span class="cell-sub">Draft entries are invisible to members, so a row can be written before its maker is verified.</span>
            </div>
        </form>
    </section>
@endsection
