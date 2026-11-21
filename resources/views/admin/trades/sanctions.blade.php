@extends('admin.layouts.app')

@section('title', 'Trade sanctions list')
@section('heading', 'Trade')
@section('subheading', 'Sanctions entries and screening review')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Active entries</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Of {{ number_format($stats['total']) }} total</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Potential matches</span>
            <span class="stat-value">{{ number_format($stats['potential']) }}</span>
            <span class="stat-hint">Awaiting review</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Confirmed matches</span>
            <span class="stat-value">{{ number_format($stats['confirmed']) }}</span>
            <span class="stat-hint">Flagged critical</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <strong>Add sanctions entry</strong>
                <div class="cell-sub">Aliases are comma separated. Names are normalized before matching.</div>
            </div>
        </div>
        <form method="POST" action="{{ route('admin.trades.sanctions.store') }}" style="padding:1rem">
            @csrf
            <div class="filters">
                <input class="input" type="text" name="name" placeholder="Name" required maxlength="200">
                <input class="input" type="text" name="aliases" placeholder="Aliases, comma separated" maxlength="2000">
                <input class="input" type="text" name="country_code" placeholder="Country (MM)" maxlength="2">
                <input class="input" type="text" name="list_source" placeholder="List source" required maxlength="80">
                <input class="input" type="text" name="reference" placeholder="Reference" maxlength="120">
                <button class="btn" type="submit">Add entry</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.sanctions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name or reference">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.trades.sanctions') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($entries->total()) }} entries</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Aliases</th>
                        <th>Country</th>
                        <th>Source</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $entry->name }}</div>
                                <div class="cell-sub">{{ $entry->reference ?? '—' }}</div>
                            </td>
                            <td class="cell-sub">{{ implode(', ', (array) ($entry->aliases ?? [])) ?: '—' }}</td>
                            <td class="cell-sub">{{ $entry->country_code ?? '—' }}</td>
                            <td class="cell-sub">{{ $entry->list_source }}</td>
                            <td>
                                <span class="badge {{ $entry->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $entry->is_active ? 'Active' : 'Inactive' }}
                                </span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.trades.sanctions.toggle', $entry) }}">
                                    @csrf
                                    <button class="btn btn-muted" type="submit">{{ $entry->is_active ? 'Deactivate' : 'Activate' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No sanctions entries match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $entries])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <strong>Screening results needing review</strong>
                <div class="cell-sub">Re-screen an organization from its verification page after updating the list.</div>
            </div>
            <span class="badge is-gray">Latest {{ $results->count() }}</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Organization</th>
                        <th>Matched entry</th>
                        <th>Score</th>
                        <th>Status</th>
                        <th>Screened</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($results as $result)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $result->organization?->name ?? 'Organization #'.$result->organization_id }}</div>
                                <div class="cell-sub">#{{ $result->id }}</div>
                            </td>
                            <td class="cell-sub">{{ $result->matchedEntry?->name ?? '—' }}</td>
                            <td class="cell-sub">{{ $result->score }}</td>
                            <td>
                                <span class="badge {{ $result->status === 'confirmed' ? 'is-red' : 'is-amber' }}">
                                    {{ ucfirst(str_replace('_', ' ', $result->status)) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ optional($result->screened_at)->format('M j, Y H:i') ?? '—' }}</td>
                            <td>
                                @if ($result->status === \App\Modules\Trade\Models\TradeScreeningResult::STATUS_POTENTIAL)
                                    <form method="POST" action="{{ route('admin.trades.sanctions.review', $result) }}">
                                        @csrf
                                        <input class="input" type="text" name="note" placeholder="Review note" maxlength="500">
                                        <div class="cell-sub" style="margin-top:.35rem">
                                            <button class="btn btn-muted" type="submit" name="status" value="clear">Clear</button>
                                            <button class="btn btn-muted" type="submit" name="status" value="confirmed">Confirm match</button>
                                        </div>
                                    </form>
                                @else
                                    <span class="cell-sub">{{ data_get($result->metadata, 'review_note') ?? '—' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No screening results need review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
