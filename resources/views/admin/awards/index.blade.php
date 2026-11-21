@extends('admin.layouts.app')

@section('title', 'Awards')
@section('heading', 'Awards')
@section('subheading', 'Ceremonies, categories, nominee shortlists, ballot rounds, sealed results and boosted-vote revenue')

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
    @endphp

    @if (! $enabled)
        <div class="flash" role="status">Awards is currently disabled in settings. Members cannot see ceremonies or cast ballots.</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Ceremonies</span>
            <span class="stat-value">{{ number_format($stats['editions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['voting']) }} voting now</span>
        </div>
        <div class="stat">
            <span class="stat-label">Awards</span>
            <span class="stat-value">{{ number_format($stats['categories']) }}</span>
            <span class="stat-hint">{{ number_format($stats['nominees']) }} nominees shortlisted</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Ballots</span>
            <span class="stat-value">{{ number_format($stats['ballots']) }}</span>
            <span class="stat-hint">Free and paid votes on the ledger</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Boost revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} from paid votes</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Sealed envelopes</span>
            <span class="stat-value">{{ number_format($stats['sealed']) }}</span>
            <span class="stat-hint">Computed, not yet published</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($editions->total()) }} ceremonies</span>
        </div>
        <form method="GET" action="{{ route('admin.awards.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title or slug" maxlength="80">
            <select class="select" name="status">
                <option value="all">Any status</option>
                @foreach ($statuses as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="year">
                <option value="">Any year</option>
                @foreach ($years as $option)
                    <option value="{{ $option }}" @selected($year === (int) $option)>{{ $option }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.awards.index') }}">Reset</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Ceremonies</h2>
            <span class="cell-sub">A ceremony carries its own awards, rounds and envelope</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Ceremony</th>
                        <th>Year</th>
                        <th>Status</th>
                        <th>Awards night</th>
                        <th class="num">Awards</th>
                        <th class="num">Nominees</th>
                        <th>Voting window</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($editions as $edition)
                        <tr>
                            <td>
                                <a href="{{ route('admin.awards.editions.show', $edition) }}"><strong>{{ $edition->title }}</strong></a>
                                <span class="cell-sub">{{ $edition->slug }}{{ $edition->title_myanmar ? ' · '.$edition->title_myanmar : '' }}</span>
                            </td>
                            <td>{{ $edition->year }}</td>
                            <td><span class="badge {{ $editionBadges[$edition->status] ?? 'is-gray' }}">{{ ucfirst($edition->status) }}</span></td>
                            <td>
                                @if ($edition->event)
                                    <a href="{{ route('admin.events.show', $edition->event) }}">{{ $edition->event->title }}</a>
                                @else
                                    <span class="cell-sub">No show linked</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($edition->categories_count) }}</td>
                            <td class="num">{{ number_format($edition->nominees_count) }}</td>
                            <td>
                                <span class="cell-sub">
                                    {{ $edition->voting_starts_at?->format('M j, Y H:i') ?? 'not scheduled' }}
                                    → {{ $edition->voting_ends_at?->format('M j, Y H:i') ?? '—' }}
                                </span>
                            </td>
                            <td><a class="btn btn-sm" href="{{ route('admin.awards.editions.show', $edition) }}">Run ceremony</a></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No ceremonies yet. Add one below to start building a ballot.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $editions->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New ceremony</h2>
            <span class="cell-sub">Starts as a draft — nothing is public until you open nominations or voting</span>
        </div>
        <form method="POST" action="{{ route('admin.awards.editions.store') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="title">Title</label>
                    <input @class(['input', 'is-invalid' => $errors->has('title')]) id="title" type="text" name="title" maxlength="160" value="{{ old('title') }}" placeholder="Myanmar Digital Music Awards 2027" required>
                    @error('title')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="slug">Slug</label>
                    <input @class(['input mono', 'is-invalid' => $errors->has('slug')]) id="slug" type="text" name="slug" maxlength="160" pattern="[a-z0-9-]+" value="{{ old('slug') }}" placeholder="mdma-2027" required>
                    @error('slug')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="title_myanmar">Myanmar title</label>
                    <input class="input" id="title_myanmar" type="text" name="title_myanmar" maxlength="160" value="{{ old('title_myanmar') }}">
                </div>

                <div class="field">
                    <label for="year">Year</label>
                    <input @class(['input', 'is-invalid' => $errors->has('year')]) id="year" type="number" name="year" min="1990" max="2999" value="{{ old('year', now()->year) }}" required>
                    @error('year')<p class="field-error">{{ $message }}</p>@enderror
                </div>

                <div class="field">
                    <label for="edition_of">Series</label>
                    <input class="input" id="edition_of" type="text" name="edition_of" maxlength="80" value="{{ old('edition_of') }}" placeholder="MDMA">
                </div>

                <div class="field">
                    <label for="booking_event_id">Awards night</label>
                    <select class="select" id="booking_event_id" name="booking_event_id">
                        <option value="">None — no live show linked</option>
                        @foreach ($events as $event)
                            <option value="{{ $event->id }}" @selected((int) old('booking_event_id') === $event->id)>{{ $event->title }}</option>
                        @endforeach
                    </select>
                    <div class="field-help"><span>The ceremony night this ballot votes towards, with its simulcast and ticket sales.</span></div>
                </div>

                <div class="field">
                    <label for="host_name">Host</label>
                    <input class="input" id="host_name" type="text" name="host_name" maxlength="160" value="{{ old('host_name') }}">
                </div>

                <div class="field">
                    <label for="broadcaster_name">Broadcaster</label>
                    <input class="input" id="broadcaster_name" type="text" name="broadcaster_name" maxlength="160" value="{{ old('broadcaster_name') }}" placeholder="YTV Free to Air Channel">
                </div>

                <div class="field">
                    <label for="city">City</label>
                    <input class="input" id="city" type="text" name="city" maxlength="120" value="{{ old('city') }}">
                </div>

                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="4000">{{ old('description') }}</textarea>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Create ceremony</button>
                <span class="cell-sub">Add its awards on the next screen, then open nominations or the ballot.</span>
            </div>
        </form>
    </section>
@endsection
