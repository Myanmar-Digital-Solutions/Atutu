@extends('admin.layouts.app')

@section('title', 'Mini apps bus routes')
@section('heading', 'Mini apps')
@section('subheading', 'Transit lines and stop details shown in the bus guide')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Routes</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Shown to members</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Not shown</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">With details</span>
            <span class="stat-value">{{ number_format($stats['detailed']) }}</span>
            <span class="stat-hint">Fare, stops or notes</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Import &amp; export</h2>
                <span class="badge is-gray">CSV</span>
            </div>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.bus-routes.export', request()->only('q', 'state', 'sort')) }}">Export CSV</a>
        </div>
        <form method="POST" action="{{ route('admin.miniapps.bus-routes.import') }}" enctype="multipart/form-data">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="bus-routes-file">CSV file</label>
                        <input class="input" id="bus-routes-file" type="file" name="file" accept=".csv,text/csv" required>
                        <p class="cell-sub">Up to 5,000 rows. Required columns: Line number, Origin, Destination. Optional: Fare ({{ \App\Modules\Wallet\Support\Money::priceLabel() }}), Service start, Service end, Stops, Notes, Position, Visibility. Separate stops with <code>|</code> or new lines. Matching line + origin + destination rows are updated.</p>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Import routes</button>
            </div>
        </form>
    </section>

    <section class="panel" id="route-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit bus route' : 'Add a bus route' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.bus-routes') }}">New route</a>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.miniapps.bus-routes.update', $editing) : route('admin.miniapps.bus-routes.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Line number</label>
                        <input class="input" name="line_number" value="{{ old('line_number', $editing?->line_number) }}" maxlength="10" required>
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" min="0" name="position" value="{{ old('position', $editing?->position) }}" placeholder="Next">
                    </div>
                    <div class="field">
                        <label>Origin</label>
                        <input class="input" name="origin" value="{{ old('origin', $editing?->origin) }}" maxlength="180" required>
                    </div>
                    <div class="field">
                        <label>Destination</label>
                        <input class="input" name="destination" value="{{ old('destination', $editing?->destination) }}" maxlength="180" required>
                    </div>
                    <div class="field">
                        <label>Fare ({{ \App\Modules\Wallet\Support\Money::priceLabel() }})</label>
                        <input class="input" type="number" min="0" max="100000" name="fare" value="{{ old('fare', $editing?->fare) }}" placeholder="300">
                    </div>
                    <div class="field">
                        <label>Service hours</label>
                        <div style="display:flex;gap:8px;align-items:center;">
                            <input class="input" type="time" name="service_start" value="{{ old('service_start', $editing?->service_start) }}" aria-label="Service start">
                            <span class="cell-sub">to</span>
                            <input class="input" type="time" name="service_end" value="{{ old('service_end', $editing?->service_end) }}" aria-label="Service end">
                        </div>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Stops</label>
                        <textarea class="input" name="stops" rows="4" maxlength="5000" placeholder="One stop per line, in travel order">{{ old('stops', $editing ? implode("\n", $editing->stopList()) : '') }}</textarea>
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Notes</label>
                        <textarea class="input" name="notes" rows="2" maxlength="2000" placeholder="Optional passenger notes">{{ old('notes', $editing?->notes) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                            Active
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save route' : 'Create route' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Routes</h2>
                <span class="badge is-gray">{{ number_format($routes->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.miniapps.bus-routes') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Line, place, stop or note">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="hidden" @selected($state === 'hidden')>Hidden</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="position" @selected($sort === 'position')>Display order</option>
                    <option value="line" @selected($sort === 'line')>Line number</option>
                    <option value="recent" @selected($sort === 'recent')>Recently added</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $sort !== 'position')
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.bus-routes') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Line</th>
                        <th>Route</th>
                        <th>Fare</th>
                        <th>Hours</th>
                        <th>Stops</th>
                        <th>Visibility</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($routes as $route)
                        <tr>
                            <td>
                                <div class="cell-main mono">{{ $route->line_number }}</div>
                                <div class="cell-sub">#{{ number_format($route->position) }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $route->origin }}</div>
                                <div class="cell-sub">→ {{ $route->destination }}</div>
                            </td>
                            <td class="num">
                                @if ($route->fare !== null)
                                    {{ number_format($route->fare) }} A
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($route->service_start || $route->service_end)
                                    {{ $route->service_start ?: '?' }}–{{ $route->service_end ?: '?' }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ count($route->stopList()) ?: '—' }}
                                @if ($route->notes)
                                    <div class="cell-sub" title="{{ $route->notes }}">Note</div>
                                @endif
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.miniapps.bus-routes.toggle', $route) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button class="badge badge-button {{ $route->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $route->is_active ? 'Hide from members' : 'Show to members' }}">
                                        {{ $route->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.bus-routes', ['edit' => $route->id]) }}#route-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.miniapps.bus-routes.destroy', $route) }}" onsubmit="return confirm('Delete this bus route?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No bus routes match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
