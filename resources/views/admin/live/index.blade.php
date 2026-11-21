@extends('admin.layouts.app')

@section('title', 'Live sports')
@section('heading', 'Live sports')
@section('subheading', 'Fixtures and fight cards, the broadcaster feed each one points at, and the scoreboard afterwards')

@section('content')
    @php
        $statusBadges = [
            'draft' => 'is-gray',
            'published' => 'is-green',
            'archived' => 'is-amber',
        ];
        $sportLabels = [
            'football' => 'Football',
            'basketball' => 'Basketball',
            'boxing' => 'Boxing',
            'mma' => 'MMA',
            'ufc' => 'UFC',
            'lethwei' => 'Lethwei',
            'esports' => 'Esports',
            'tennis' => 'Tennis',
            'cricket' => 'Cricket',
            'other' => 'Other',
        ];
    @endphp

    @if (! $enabled)
        <div class="flash" role="status">The Live hub is currently disabled in settings. Members cannot see the match rail or open a broadcast.</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Fixtures</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">On air</span>
            <span class="stat-value">{{ number_format($stats['on_air']) }}</span>
            <span class="stat-hint">Inside their broadcast window right now</span>
        </div>
        <div class="stat">
            <span class="stat-label">Upcoming</span>
            <span class="stat-value">{{ number_format($stats['upcoming']) }}</span>
            <span class="stat-hint">Countdown already running</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">No feed yet</span>
            <span class="stat-value">{{ number_format($stats['no_feed']) }}</span>
            <span class="stat-hint">Public pages that cannot play anything</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Watch views</span>
            <span class="stat-value">{{ number_format($stats['views']) }}</span>
            <span class="stat-hint">Counted by the hub, not the player</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($matches->total()) }} fixtures match this view</span>
        </div>
        <form method="GET" action="{{ route('admin.live.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, team or competition" maxlength="80">
            <select class="select" name="sport">
                <option value="all">Any sport</option>
                @foreach ($sports as $option)
                    <option value="{{ $option }}" @selected($sport === $option)>{{ $sportLabels[$option] ?? ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="status">
                <option value="all">Any status</option>
                @foreach ($statuses as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.live.index') }}">Reset</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Running order</h2>
            <span class="cell-sub">A fixture keeps its own slot even after the whistle — the hub derives live, result and replay from the clock</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Fixture</th>
                        <th>Sport</th>
                        <th>Kick-off</th>
                        <th>On air until</th>
                        <th>Status</th>
                        <th>Feed</th>
                        <th>Score</th>
                        <th class="num">Views</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($matches as $match)
                        <tr>
                            <td>
                                <a href="{{ route('admin.live.matches.show', $match) }}"><strong>{{ $match->title }}</strong></a>
                                <span class="cell-sub">{{ $match->slug }}{{ $match->title_myanmar ? ' · '.$match->title_myanmar : '' }}</span>
                            </td>
                            <td>
                                {{ $sportLabels[$match->sport] ?? $match->sport }}
                                <span class="cell-sub">{{ $match->competition ?: '—' }}</span>
                            </td>
                            <td>{{ $match->starts_at?->format('M j, H:i') ?? 'not set' }}</td>
                            <td>{{ $match->assumedEnd()?->format('M j, H:i') ?? '—' }}</td>
                            <td><span class="badge {{ $statusBadges[$match->status] ?? 'is-gray' }}">{{ ucfirst($match->status) }}</span></td>
                            <td>
                                @if ($match->hasFeed())
                                    <span class="cell-sub">{{ $match->feed_kind }} · {{ $match->broadcaster_name ?: 'unnamed channel' }}</span>
                                    <span class="badge {{ $match->access === 'free' ? 'is-green' : 'is-violet' }}">{{ ucfirst($match->access) }}</span>
                                @else
                                    <span class="badge is-amber">No feed</span>
                                @endif
                            </td>
                            <td>
                                <span class="mono">{{ $match->scoreLine() ?? '—' }}</span>
                            </td>
                            <td class="num">{{ number_format($match->views_count) }}</td>
                            <td><a class="btn btn-sm" href="{{ route('admin.live.matches.show', $match) }}">Open broadcast</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No fixtures yet. Schedule one below — it stays a draft until you publish it.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $matches->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Schedule a fixture</h2>
            <span class="cell-sub">Type in what the broadcaster announced. Atutu never re-hosts a match — the playback address is added on the next screen.</span>
        </div>
        <form method="POST" action="{{ route('admin.live.matches.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input @class(['input', 'is-invalid' => $errors->has('title')]) id="title" type="text" name="title" maxlength="160" value="{{ old('title') }}" placeholder="Yangon United vs Shan United" required>
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="title_myanmar">Myanmar title</label>
                    <input class="input" id="title_myanmar" type="text" name="title_myanmar" maxlength="160" value="{{ old('title_myanmar') }}">
                </div>

                <div class="field">
                    <label for="slug">Slug</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('slug')]) id="slug" type="text" name="slug" pattern="[a-z0-9-]+" maxlength="200" value="{{ old('slug') }}" placeholder="leave blank to generate">
                    @error('slug')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="sport">Sport</label>
                    <select @class(['select', 'is-invalid' => $errors->has('sport')]) id="sport" name="sport" required>
                        @foreach ($sports as $option)
                            <option value="{{ $option }}" @selected(old('sport', 'football') === $option)>{{ $sportLabels[$option] ?? ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    @error('sport')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="competition">Competition</label>
                    <input class="input" id="competition" type="text" name="competition" maxlength="160" value="{{ old('competition') }}" placeholder="M2 Elite League 2026">
                </div>

                <div class="field">
                    <label for="stage">Stage</label>
                    <input class="input" id="stage" type="text" name="stage" maxlength="120" value="{{ old('stage') }}" placeholder="Matchday 12 · Main card">
                </div>

                <div class="field">
                    <label for="contestant_a">Team / fighter A</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('contestant_a')]) id="contestant_a" type="text" name="contestant_a" maxlength="160" value="{{ old('contestant_a') }}">
                    @error('contestant_a')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="contestant_b">Team / fighter B</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('contestant_b')]) id="contestant_b" type="text" name="contestant_b" maxlength="160" value="{{ old('contestant_b') }}">
                    @error('contestant_b')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="venue">Venue</label>
                    <input class="input" id="venue" type="text" name="venue" maxlength="160" value="{{ old('venue') }}" placeholder="Thuwunna Stadium">
                </div>

                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" maxlength="120" value="{{ old('city') }}">
                </div>

                <div class="field">
                    <label for="starts_at">Kick-off</label>
                    <input @class(['input', 'is-invalid' => $errors->has('starts_at')]) id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}" required>
                    @error('starts_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="ends_at">Final whistle</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('ends_at')]) id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at') }}">
                    <div class="field-help"><span>Leave blank and the hub assumes a sport-length window, so the LIVE rail empties itself.</span></div>
                    @error('ends_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="timezone">Timezone</label>
                    <input class="input mono" id="timezone" type="text" name="timezone" maxlength="64" value="{{ old('timezone', 'Asia/Yangon') }}">
                </div>

                <div class="field">
                    <label for="booking_event_id">Ticketed event</label>
                    <select class="select" id="booking_event_id" name="booking_event_id">
                        <option value="">None — watch only</option>
                        @foreach ($events as $event)
                            <option value="{{ $event->id }}" @selected((int) old('booking_event_id') === $event->id)>{{ $event->title }}</option>
                        @endforeach
                    </select>
                    <div class="field-help"><span>Link the fixture to a matchday that also sells seats, so tickets and the broadcast share one page.</span></div>
                </div>

                <div class="field full">
                    <label for="cover_image_url">Cover image URL</label>
                    <input class="input mono" id="cover_image_url" type="url" name="cover_image_url" maxlength="500" value="{{ old('cover_image_url') }}">
                </div>

                <div class="field">
                    <label for="status">Status</label>
                    <select class="select" id="status" name="status">
                        @foreach ($statuses as $option)
                            <option value="{{ $option }}" @selected(old('status', 'draft') === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Schedule fixture</button>
                <span class="cell-sub">Draft fixtures are invisible to members, so a rehearsal never leaks a channel address.</span>
            </div>
        </form>
    </section>
@endsection
