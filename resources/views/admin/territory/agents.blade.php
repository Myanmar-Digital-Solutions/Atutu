@extends('admin.layouts.app')

@section('title', 'Representatives')
@section('heading', 'Territory')
@section('subheading', 'Who represents Atutu on each piece of ground')

@section('content')
    @include('admin.territory.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active seats</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Not suspended, not lapsed</span>
        </div>
        <div class="stat">
            <span class="stat-label">Exclusive</span>
            <span class="stat-value">{{ number_format($stats['exclusive']) }}</span>
            <span class="stat-hint">One holder per territory</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Under review</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.territory.applications') }}">Open the queue</a></span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Ground covered</span>
            <span class="stat-value">{{ number_format($stats['territories']) }}</span>
            <span class="stat-hint">Distinct territories held</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Appoint a representative</h2>
            <span class="badge is-gray">Console appointment — the same decision as approving an application</span>
        </div>
        <form method="POST" action="{{ route('admin.territory.agents.appoint') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field full">
                        <label>Find the person</label>
                        <div class="filters">
                            <input class="input" type="search" name="who" value="{{ request('who') }}" placeholder="Name, phone or username">
                            <button class="btn btn-sm btn-muted" type="submit">Search</button>
                        </div>
                        <div class="cell-sub">Pick them from the list below; no one types a user id.</div>
                    </div>
                    <div class="field">
                        <label>Person</label>
                        <select class="input" name="user_id" required>
                            @foreach ($candidates as $candidate)
                                <option value="{{ $candidate->id }}">
                                    {{ $candidate->name }}@if ($candidate->phone) — {{ $candidate->phone }}@endif
                                    @if ($candidate->username) ({{ $candidate->username }})@endif
                                </option>
                            @endforeach
                        </select>
                        @error('user_id')<div class="cell-sub">{{ $message }}</div>@enderror
                    </div>
                    <div class="field">
                        <label>Territory</label>
                        <select class="input" name="territory_id" required>
                            @foreach ($territories as $territory)
                                <option value="{{ $territory->id }}">
                                    {{ $territory->name }} · {{ \App\Modules\Territory\Models\GeoDivision::LEVEL_LABELS[$territory->level] }}@if ($territory->name_local) — {{ $territory->name_local }}@endif
                                </option>
                            @endforeach
                        </select>
                        @error('territory_id')<div class="cell-sub">{{ $message }}</div>@enderror
                    </div>
                    <div class="field">
                        <label>Kind of hold</label>
                        <select class="input" name="kind" required>
                            @foreach (\App\Modules\Territory\Models\TerritoryAgent::KINDS as $kind)
                                @php($blocks = $kind === \App\Modules\Territory\Models\TerritoryAgent::KIND_EXCLUSIVE)
                                <option value="{{ $kind }}">{{ ucfirst($kind) }}{{ $blocks ? ' — blocks rivals on this ground' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Expires (optional)</label>
                        <input class="input" type="date" name="expires_at" value="{{ old('expires_at') }}">
                    </div>
                    <div class="field full">
                        <label>Note</label>
                        <input class="input" name="note" value="{{ old('note') }}" maxlength="280" placeholder="Why this appointment, for the audit trail">
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Appoint</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Roster</h2>
                <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.territory.agents') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Person or territory">
                <select class="input" name="status">
                    <option value="">Any status</option>
                    @foreach (\App\Modules\Territory\Models\TerritoryAgent::STATUS_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== '')
                    <a class="btn btn-muted" href="{{ route('admin.territory.agents') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Representative</th>
                    <th>Territory</th>
                    <th>Hold</th>
                    <th>Status</th>
                    <th>Decided by</th>
                    <th class="num">Book</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <div class="tree-text">
                                <div class="cell-main">{{ $row->user?->displayName() ?? 'Deleted user' }}</div>
                                <div class="cell-sub mono">{{ $row->user?->phone ?? '—' }}</div>
                            </div>
                        </td>
                        <td>
                            <div class="tree-text">
                                <div class="cell-main">{{ $row->territory?->name ?? '—' }}</div>
                                <div class="cell-sub">{{ $row->territory?->fullName() }}</div>
                            </div>
                        </td>
                        <td>
                            <span class="badge {{ $row->isExclusive() ? 'is-blue' : 'is-gray' }}">{{ ucfirst($row->kind) }}</span>
                        </td>
                        <td>
                            <span class="badge {{ match (true) {
                                $row->status === \App\Modules\Territory\Models\TerritoryAgent::STATUS_ACTIVE && ! $row->hasExpired() => 'is-green',
                                $row->status === \App\Modules\Territory\Models\TerritoryAgent::STATUS_PENDING => 'is-violet',
                                default => 'is-gray',
                            } }}">
                                {{ \App\Modules\Territory\Models\TerritoryAgent::STATUS_LABELS[$row->status] ?? $row->status }}
                                @if ($row->expires_at)
                                    · {{ $row->expires_at->format('Y-m-d') }}
                                @endif
                            </span>
                            @if ($row->review_note)
                                <div class="cell-sub">{{ $row->review_note }}</div>
                            @endif
                        </td>
                        <td class="cell-sub">
                            {{ $row->decider?->displayName() ?? '—' }}
                            @if ($row->decided_at)
                                <div class="cell-sub mono">{{ $row->decided_at->format('Y-m-d') }}</div>
                            @endif
                        </td>
                        <td class="num">{{ number_format($row->business_links_count) }}</td>
                        <td>
                            <div class="row-actions">
                                @if ($row->isActive())
                                    <form method="POST" action="{{ route('admin.territory.agents.suspend', $row) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="note" value="Suspended from the console">
                                        <button class="btn btn-sm btn-danger" type="submit">Suspend</button>
                                    </form>
                                @endif
                                @if (! $row->isActive())
                                    <form method="POST" action="{{ route('admin.territory.agents.reinstate', $row) }}">
                                        @csrf
                                        @method('PATCH')
                                        <input type="hidden" name="note" value="Reinstated from the console">
                                        <button class="btn btn-sm btn-muted" type="submit">Reinstate</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty">No appointment matches this filter.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
