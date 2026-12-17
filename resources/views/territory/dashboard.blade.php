@extends('territory.layouts.app')

@section('title', 'Dashboard')
@section('heading', $territory?->name_local ?: ($territory?->name ?: 'Your territory'))
@section('subheading', $seat->isExclusive() ? 'အပိုင်စား ကိုယ်စားလှယ် — you are the exclusive representative here' : 'Associate representative — you work this ground alongside others')

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Merchants on the ground</span>
            <span class="stat-value">{{ number_format($stats['merchants']) }}</span>
            <span class="stat-hint">{{ number_format($stats['townships']) }} territor{{ $stats['townships'] === 1 ? 'y' : 'ies' }} you can see</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">In your book</span>
            <span class="stat-value">{{ number_format($stats['mine']) }}</span>
            <span class="stat-hint">Merchants you are answerable for</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Verified by you</span>
            <span class="stat-value">{{ number_format($stats['verified']) }}</span>
            <span class="stat-hint">Listings you checked in person</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Appointments held</span>
            <span class="stat-value">{{ number_format($seats->count()) }}</span>
            <span class="stat-hint">{{ $seat->expires_at ? 'Ends '.$seat->expires_at->format('M j, Y') : 'No end date' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What this territory is</h2>
            @if ($territory)
                <span class="badge is-gray">{{ $territory->levelLabel() }}</span>
            @endif
        </div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field full">
                    <label>Territory</label>
                    <div class="cell-main">{{ $territory?->fullName() ?? 'Unassigned' }}</div>
                    <div class="cell-sub">{{ $territory?->name_local }}</div>
                </div>
                <div class="field">
                    <label>Appointed</label>
                    <div class="cell-main">{{ $seat->appointed_at?->format('M j, Y') ?? '—' }}</div>
                </div>
                <div class="field">
                    <label>Decided by</label>
                    <div class="cell-main">{{ $seat->decider?->displayName() ?? 'Atutu' }}</div>
                    @if ($seat->review_note)
                        <div class="cell-sub">{{ $seat->review_note }}</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="panel-foot">
            <a class="btn" href="{{ route('agent.territory') }}">Open the territory</a>
            <a class="btn btn-muted" href="{{ route('agent.book') }}">Add a merchant</a>
        </div>
    </section>

    @if ($seats->count() > 1)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Your other appointments</h2>
                <span class="badge is-gray">{{ number_format($seats->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr><th>Territory</th><th>Held as</th><th></th></tr>
                    </thead>
                    <tbody>
                    @foreach ($seats as $other)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $other->territory?->name }}</div>
                                <div class="cell-sub">{{ $other->territory?->name_local }}</div>
                            </td>
                            <td><span class="badge {{ $other->isExclusive() ? 'is-green' : 'is-gray' }}">{{ $other->kind }}</span></td>
                            <td>
                                @if ((int) $other->id === (int) $seat->id)
                                    <span class="cell-sub">Acting now</span>
                                @else
                                    <a class="btn btn-sm btn-muted" href="{{ route('agent.home', ['agent' => $other->id]) }}">Switch</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recently in your book</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('agent.book') }}">All {{ number_format($stats['mine']) }}</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th>Merchant</th><th>Role</th><th>Contact</th><th>Filed</th></tr>
                </thead>
                <tbody>
                @forelse ($recent as $entry)
                    <tr>
                        <td>
                            <div class="cell-main">{{ $entry->business?->name ?? 'Removed listing' }}</div>
                            <div class="cell-sub">{{ $entry->territory?->name }}</div>
                        </td>
                        <td>{{ $entry->role }}</td>
                        <td class="cell-sub mono">{{ $entry->contact_phone ?: '—' }}</td>
                        <td class="cell-sub">{{ $entry->since_at?->format('M j') ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty">Nothing filed yet. Open your territory and add the shops you work with.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
