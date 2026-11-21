@extends('admin.layouts.app')

@section('title', $match->title)
@section('heading', $match->title)
@section('subheading', $match->slug.' · '.$match->sport.' · '.ucfirst($state))

@section('content')
    @php
        $statusBadges = [
            'draft' => 'is-gray',
            'published' => 'is-green',
            'archived' => 'is-amber',
        ];
        $stateBadges = [
            'none' => 'is-gray',
            'scheduled' => 'is-blue',
            'live' => 'is-green',
            'result' => 'is-violet',
            'replay' => 'is-amber',
        ];
        $isCombat = in_array($match->sport, $combat, true);
    @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $match->title }}
                        <span class="badge {{ $statusBadges[$match->status] ?? 'is-gray' }}">{{ ucfirst($match->status) }}</span>
                        <span class="badge {{ $stateBadges[$state] ?? 'is-gray' }}">{{ ucfirst($state) }}</span>
                        @if ($match->is_featured)
                            <span class="badge is-violet">On the banner</span>
                        @endif
                        @if ($match->isGated())
                            <span class="badge is-amber">Members only</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $match->competition ?: 'No competition listed' }}
                        {{ $match->stage ? ' · '.$match->stage : '' }}
                        · {{ $match->venue ?: 'venue not set' }}{{ $match->city ? ', '.$match->city : '' }}
                        · kick-off {{ $match->starts_at?->format('M j, Y H:i') ?? 'not set' }} ({{ $match->timezone ?: 'Asia/Yangon' }})
                    </div>
                    <div class="profile-sub mono">
                        {{ $match->contestant_a ?: 'TBD' }} vs {{ $match->contestant_b ?: 'TBD' }}
                        @if ($match->scoreLine())
                            · {{ $match->scoreLine() }}
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.live.index') }}">All fixtures</a>
                @if ($match->bookingEvent)
                    <a class="btn btn-sm" href="{{ route('admin.events.show', $match->bookingEvent) }}">Ticketed event</a>
                @endif
                <a class="btn btn-sm" href="{{ rtrim(config('app.url'), '/') }}/web/?live={{ $match->slug }}">Open in app</a>
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Watch views</span>
            <span class="stat-value">{{ number_format($match->views_count) }}</span>
            <span class="stat-hint">Counted server-side when the player starts</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Watching now</span>
            <span class="stat-value">{{ number_format($watching['signed_in'] + $watching['anonymous']) }}</span>
            <span class="stat-hint">{{ number_format($watching['signed_in']) }} members · {{ number_format($watching['anonymous']) }} guests</span>
        </div>
        <div class="stat">
            <span class="stat-label">On air</span>
            <span class="stat-value">{{ $watching['live'] ? 'Yes' : 'No' }}</span>
            <span class="stat-hint">{{ $match->hasFeed() ? $match->feed_kind.' · '.($match->broadcaster_name ?: 'unnamed channel') : 'No playback address yet' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Replay plays</span>
            <span class="stat-value">{{ number_format($watching['replays']) }}</span>
            <span class="stat-hint">{{ $match->replay_url ? 'Replay address published' : 'No replay address' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Seconds to kick-off</span>
            <span class="stat-value">{{ number_format($match->secondsToKickoff()) }}</span>
            <span class="stat-hint">{{ $match->state() === 'scheduled' ? 'Countdown is running on the public page' : 'Countdown finished' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Broadcast status</h2>
            <span class="cell-sub">Publishing makes the fixture public and pushes the state change to every open player; it never carries the playback address</span>
        </div>
        <div class="panel-body">
            <form class="inline-form" method="POST" action="{{ route('admin.live.matches.status', $match) }}">
                @csrf
                <div class="field">
                    <label for="match_status">Set status</label>
                    <select class="select" id="match_status" name="status">
                        @foreach ($statuses as $option)
                            <option value="{{ $option }}" @selected($match->status === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn btn-primary" type="submit">Save status</button>
            </form>

            <form class="inline-form" method="POST" action="{{ route('admin.live.matches.feature', $match) }}">
                @csrf
                <button class="btn" type="submit">{{ $match->is_featured ? 'Remove from banner' : 'Put on hub banner' }}</button>
            </form>

            @if ((int) $match->views_count === 0)
                <form class="inline-form" method="POST" action="{{ route('admin.live.matches.destroy', $match) }}"
                      onsubmit="return confirm('Delete this fixture? A broadcast people already watched should be archived instead, so the numbers stay honest.');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete fixture</button>
                </form>
            @else
                <span class="cell-sub">This broadcast has viewers on the ledger, so it can only be archived, never deleted.</span>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Playback</h2>
            <span class="cell-sub">Paste the broadcaster's own address — Atutu embeds it and never re-hosts a match it has no rights to</span>
        </div>
        <form method="POST" action="{{ route('admin.live.matches.feed', $match) }}">
            @csrf
            <div class="form-grid">
                <div class="field full">
                    <label for="feed_url">Live feed URL</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('feed_url')]) id="feed_url" type="url" name="feed_url" maxlength="500" value="{{ old('feed_url', $match->feed_url) }}" placeholder="https://www.youtube.com/watch?v=…">
                    <div class="field-help"><span>https only. Clearing it on a published fixture is refused while its page still needs something to play.</span></div>
                    @error('feed_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field full">
                    <label for="replay_url">Replay URL</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('replay_url')]) id="replay_url" type="url" name="replay_url" maxlength="500" value="{{ old('replay_url', $match->replay_url) }}" placeholder="https://www.youtube.com/watch?v=…">
                    <div class="field-help"><span>Once the whistle has gone, a match with a replay shows as replay rather than result.</span></div>
                    @error('replay_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="feed_kind">Feed kind</label>
                    <select @class(['select', 'is-invalid' => $errors->has('feed_kind')]) id="feed_kind" name="feed_kind">
                        <option value="">Keep: {{ $match->feed_kind ?: 'embed' }}</option>
                        @foreach ($feedKinds as $option)
                            <option value="{{ $option }}" @selected(old('feed_kind') === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    @error('feed_kind')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="broadcaster_name">Broadcaster</label>
                    <input class="input" id="broadcaster_name" type="text" name="broadcaster_name" maxlength="160" value="{{ old('broadcaster_name', $match->broadcaster_name) }}" placeholder="SKY NET / Free to Air">
                </div>

                <div class="field">
                    <label for="access">Who can watch</label>
                    <select @class(['select', 'is-invalid' => $errors->has('access')]) id="access" name="access" required>
                        @foreach ($accessLevels as $option)
                            <option value="{{ $option }}" @selected(old('access', $match->access) === $option)>{{ $option === 'free' ? 'Free — anybody' : 'Members only' }}</option>
                        @endforeach
                    </select>
                    @error('access')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save playback</button>
                <span class="cell-sub">Saving pushes the new state to viewers already watching, so nobody sits on a dead player.</span>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Scoreboard</h2>
            <span class="cell-sub">{{ $isCombat ? 'A combat card scores rounds or a decision — write the outcome in the note.' : 'Type the final score, then push it: a phone should not have to reload for a goal.' }}</span>
        </div>
        <form method="POST" action="{{ route('admin.live.matches.score', $match) }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="score_a">{{ $match->contestant_a ?: 'Home / Red corner' }}</label>
                    <input @class(['input', 'is-invalid' => $errors->has('score_a')]) id="score_a" type="number" name="score_a" min="0" max="999" value="{{ old('score_a', $match->score_a ?? 0) }}" required>
                    @error('score_a')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="score_b">{{ $match->contestant_b ?: 'Away / Blue corner' }}</label>
                    <input @class(['input', 'is-invalid' => $errors->has('score_b')]) id="score_b" type="number" name="score_b" min="0" max="999" value="{{ old('score_b', $match->score_b ?? 0) }}" required>
                    @error('score_b')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="result_note">Result note</label>
                    <input @class(['input', 'is-invalid' => $errors->has('result_note')]) id="result_note" type="text" name="result_note" maxlength="200" value="{{ old('result_note', $match->result_note) }}" placeholder="{{ $isCombat ? 'KO round 4 · Title retained' : 'After extra time' }}">
                    @error('result_note')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="ends_at">Final whistle</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('ends_at')]) id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $match->ends_at?->format('Y-m-d\TH:i')) }}">
                    <div class="field-help"><span>Set it once the game is actually over — that is what moves the hub off LIVE.</span></div>
                    @error('ends_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn" type="submit">Save without pushing</button>
                <button class="btn btn-primary" type="submit" name="publish" value="1">Publish score now</button>
                <span class="cell-sub">Publishing also makes the fixture public if it is still a draft.</span>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Fixture details</h2>
            <span class="cell-sub">Everything a viewer reads before the kick-off</span>
        </div>
        <form method="POST" action="{{ route('admin.live.matches.update', $match) }}">
            @csrf
            @method('PATCH')
            <div class="form-grid">
                <div class="field">
                    <label for="u-title">Title</label>
                    <input @class(['input', 'is-invalid' => $errors->has('title')]) id="u-title" type="text" name="title" maxlength="160" value="{{ old('title', $match->title) }}" required>
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-title_myanmar">Myanmar title</label>
                    <input class="input" id="u-title_myanmar" type="text" name="title_myanmar" maxlength="160" value="{{ old('title_myanmar', $match->title_myanmar) }}">
                </div>

                <div class="field">
                    <label for="u-sport">Sport</label>
                    <select class="select" id="u-sport" name="sport" required>
                        @foreach ($sports as $option)
                            <option value="{{ $option }}" @selected($match->sport === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field">
                    <label for="u-competition">Competition</label>
                    <input class="input" id="u-competition" type="text" name="competition" maxlength="160" value="{{ old('competition', $match->competition) }}">
                </div>

                <div class="field">
                    <label for="u-stage">Stage</label>
                    <input class="input" id="u-stage" type="text" name="stage" maxlength="120" value="{{ old('stage', $match->stage) }}">
                </div>

                <div class="field">
                    <label for="u-contestant_a">Team / fighter A</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('contestant_a')]) id="u-contestant_a" type="text" name="contestant_a" maxlength="160" value="{{ old('contestant_a', $match->contestant_a) }}">
                    @error('contestant_a')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-contestant_b">Team / fighter B</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('contestant_b')]) id="u-contestant_b" type="text" name="contestant_b" maxlength="160" value="{{ old('contestant_b', $match->contestant_b) }}">
                    @error('contestant_b')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-venue">Venue</label>
                    <input class="input" id="u-venue" type="text" name="venue" maxlength="160" value="{{ old('venue', $match->venue) }}">
                </div>

                <div class="field">
                    <label for="u-city">City</label>
                    <input class="input" id="u-city" type="text" name="city" maxlength="120" value="{{ old('city', $match->city) }}">
                </div>

                <div class="field">
                    <label for="u-starts_at">Kick-off</label>
                    <input @class(['input', 'is-invalid' => $errors->has('starts_at')]) id="u-starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at', $match->starts_at?->format('Y-m-d\TH:i')) }}" required>
                    @error('starts_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-ends_at">Final whistle</label>
                    <input class="input" @class(['input', 'is-invalid' => $errors->has('ends_at')]) id="u-ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $match->ends_at?->format('Y-m-d\TH:i')) }}">
                    @error('ends_at')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-timezone">Timezone</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('timezone')]) id="u-timezone" type="text" name="timezone" maxlength="64" value="{{ old('timezone', $match->timezone) }}">
                    @error('timezone')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="u-booking_event_id">Ticketed event</label>
                    <select class="select" id="u-booking_event_id" name="booking_event_id">
                        <option value="">None — watch only</option>
                        @foreach ($events as $event)
                            <option value="{{ $event->id }}" @selected((int) old('booking_event_id', $match->booking_event_id) === $event->id)>{{ $event->title }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="field full">
                    <label for="u-cover_image_url">Cover image URL</label>
                    <input class="input mono" @class(['input mono', 'is-invalid' => $errors->has('cover_image_url')]) id="u-cover_image_url" type="url" name="cover_image_url" maxlength="500" value="{{ old('cover_image_url', $match->cover_image_url) }}">
                    @error('cover_image_url')<p class="field-error">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save fixture</button>
                <span class="cell-sub">Changing the clock re-derives the state on the next hub read; a viewer already watching gets the change pushed to them.</span>
            </div>
        </form>
    </section>
@endsection
