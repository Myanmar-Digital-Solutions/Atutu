@extends('admin.layouts.app')

@section('title', 'Serials and magazines')
@section('heading', 'Serials, magazines &amp; cartoons')
@section('subheading', 'Numbered runs with a rhythm — the daily novel, the monthly issue, the cartoon strip')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Start a run</h2>
            <span class="badge is-gray">Attached to an e-book the shop already sells</span>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.series.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="series-name">Run name</label>
                        <input class="input" id="series-name" name="name" maxlength="180" required
                               value="{{ old('name') }}" placeholder="Sky Over the City">
                        <div class="field-help">Used for the link; the title itself comes from the e-book.</div>
                    </div>
                    <div class="field">
                        <label for="series-book">E-book it belongs to</label>
                        <select class="select" id="series-book" name="product_id" required>
                            @foreach ($books as $book)
                                <option value="{{ $book->id }}" @selected((int) old('product_id') === (int) $book->id)>{{ \Illuminate\Support\Str::limit($book->name, 70) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="series-kind">Kind</label>
                        <select class="select" id="series-kind" name="kind" required>
                            @foreach ($kinds as $option)
                                <option value="{{ $option }}" @selected(old('kind', 'series') === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="series-cadence">Rhythm</label>
                        <select class="select" id="series-cadence" name="cadence" required>
                            @foreach ($cadences as $option)
                                <option value="{{ $option }}" @selected(old('cadence', 'daily') === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                        <div class="field-help">Daily is what the အခန်းဆက် reader expects.</div>
                    </div>
                    <div class="field">
                        <label for="series-free">Chapters free before payment</label>
                        <input class="input" id="series-free" name="free_episodes" type="number" min="0" max="200"
                               value="{{ old('free_episodes', 1) }}">
                    </div>
                    <div class="field">
                        <label for="series-position">Order shown</label>
                        <input class="input" id="series-position" name="position" type="number" min="0" max="100000"
                               value="{{ old('position', 0) }}">
                    </div>
                    <div class="field full">
                        <label for="series-summary">Summary</label>
                        <textarea class="input" id="series-summary" name="summary" rows="2" maxlength="500">{{ old('summary') }}</textarea>
                    </div>
                    <div class="field full">
                        <label for="series-summary-my">Summary (Myanmar)</label>
                        <textarea class="input" id="series-summary-my" name="summary_my" rows="2" maxlength="500">{{ old('summary_my') }}</textarea>
                    </div>
                    <div class="field">
                        <label>Availability</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))>
                            Show this run on the shelf
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Start the run</button>
                <a class="btn btn-muted" href="{{ route('admin.ebooks.index') }}">Back to the desk</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.ebooks.series') }}">
                <select class="select" name="kind" onchange="this.form.submit()">
                    <option value="all" @selected($kind === 'all')>Every kind</option>
                    @foreach ($kinds as $option)
                        <option value="{{ $option }}" @selected($kind === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($kind !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.ebooks.series') }}">Reset</a>
                @endif
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Run</th>
                        <th>Kind</th>
                        <th>Rhythm</th>
                        <th class="num">Chapters</th>
                        <th class="num">Free first</th>
                        <th>Publisher</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($runs as $series)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.ebooks.series.show', $series) }}">{{ $series->product?->name ?: 'Title #'.$series->product_id }}</a>
                                </div>
                                <div class="cell-sub">{{ $series->slug }}</div>
                                @if ($series->summary)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($series->summary, 90) }}</div>
                                @endif
                            </td>
                            <td><span class="badge is-{{ $series->kind === 'magazine' ? 'blue' : ($series->kind === 'comic' ? 'violet' : 'gray') }}">{{ ucfirst($series->kind) }}</span></td>
                            <td>{{ ucfirst($series->cadence) }}</td>
                            <td class="num">{{ number_format($series->episodes_count) }}</td>
                            <td class="num">{{ (int) $series->free_episodes }}</td>
                            <td class="cell-sub">{{ $series->publisher?->name ?: '—' }}</td>
                            <td>
                                @if ($series->is_active)
                                    <span class="badge is-green">On the shelf</span>
                                @else
                                    <span class="badge is-gray">Hidden</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.ebooks.series.show', $series) }}">Chapters</a>
                                    <form method="POST" action="{{ route('admin.ebooks.series.toggle', $series) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $series->is_active ? 'Hide' : 'Show' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No serial runs yet. Start one above and publish its first chapter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $runs])
    </section>
@endsection
