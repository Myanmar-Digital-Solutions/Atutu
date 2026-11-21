@extends('admin.layouts.app')

@section('title', 'Hazard bulletins')
@section('heading', 'Hazard bulletins')
@section('subheading', 'Operator-published warnings for hazards with no machine feed — volcano, dam, industrial and official alerts')

@section('content')
    <nav class="tabs" aria-label="Weather sections">
        <a class="tab" href="{{ route('admin.weather.index') }}">Overview</a>
        <a class="tab" href="{{ route('admin.weather.settings') }}">Settings</a>
        <a class="tab is-active" href="{{ route('admin.weather.bulletins') }}">Bulletins</a>
    </nav>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Bulletins</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All published and archived</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Live now</span>
            <span class="stat-value">{{ number_format($stats['live']) }}</span>
            <span class="stat-hint">Reachable inside their radius</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Geo-targeted</span>
            <span class="stat-value">{{ number_format($stats['geo']) }}</span>
            <span class="stat-hint">Shown only near their coordinates</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Kept out of the member report</span>
        </div>
    </div>

    <section class="panel" id="bulletin-form">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">{{ $editing ? 'Edit bulletin' : 'New bulletin' }}</h2>
                @if ($editing)
                    <span class="badge is-gray">#{{ $editing->id }}</span>
                @endif
            </div>
            <div class="row-actions">
                @if ($editing)
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.weather.bulletins', request()->only('q', 'hazard', 'state')) }}#bulletin-form">New bulletin</a>
                @endif
            </div>
        </div>
        <form method="POST" action="{{ $editing ? route('admin.weather.bulletins.update', $editing) : route('admin.weather.bulletins.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Hazard</label>
                        <select class="select" name="hazard" required>
                            @foreach ($hazards as $hazard)
                                <option value="{{ $hazard['key'] }}" @selected(old('hazard', $editing?->hazard ?? '') === $hazard['key'])>{{ $hazard['label'] }} — {{ $hazard['label_myanmar'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Severity</label>
                        <select class="select" name="severity" required>
                            @foreach ($severities as $severity)
                                <option value="{{ $severity }}" @selected(old('severity', $editing?->severity ?? 'warning') === $severity)>{{ ucfirst($severity) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Title (English)</label>
                        <input class="input" name="title" value="{{ old('title', $editing?->title) }}" maxlength="180" required>
                    </div>
                    <div class="field">
                        <label>Title (Myanmar)</label>
                        <input class="input" name="title_myanmar" value="{{ old('title_myanmar', $editing?->title_myanmar) }}" maxlength="180">
                    </div>
                    <div class="field">
                        <label>Body (English)</label>
                        <textarea class="input" name="body" rows="3" maxlength="5000" required>{{ old('body', $editing?->body) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Body (Myanmar)</label>
                        <textarea class="input" name="body_myanmar" rows="3" maxlength="5000">{{ old('body_myanmar', $editing?->body_myanmar) }}</textarea>
                    </div>
                    <div class="field">
                        <label>What to do</label>
                        <textarea class="input" name="advice" rows="3" maxlength="4000" placeholder="One instruction per line">{{ old('advice', implode("\n", $editing?->advice ?? [])) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Area name</label>
                        <input class="input" name="place" value="{{ old('place', $editing?->place) }}" maxlength="160" placeholder="Shan State, Taunggyi district">
                    </div>
                    <div class="field">
                        <label>Centre latitude</label>
                        <input class="input" type="number" step="0.000001" min="-90" max="90" name="lat" value="{{ old('lat', $editing?->lat) }}">
                    </div>
                    <div class="field">
                        <label>Centre longitude</label>
                        <input class="input" type="number" step="0.000001" min="-180" max="180" name="lng" value="{{ old('lng', $editing?->lng) }}">
                    </div>
                    <div class="field">
                        <label>Radius (km)</label>
                        <input class="input" type="number" min="0" max="1000" name="radius_km" value="{{ old('radius_km', $editing?->radius_km ?? 0) }}">
                        <p class="cell-sub">0 shows the bulletin to everyone; any other value limits it to members inside that radius.</p>
                    </div>
                    <div class="field">
                        <label>Published by</label>
                        <input class="input" name="source_name" value="{{ old('source_name', $editing?->source_name ?? 'Department of Meteorology and Hydrology') }}" maxlength="140" required>
                    </div>
                    <div class="field">
                        <label>Source URL</label>
                        <input class="input" type="url" name="source_url" value="{{ old('source_url', $editing?->source_url) }}" maxlength="400" placeholder="https://">
                    </div>
                    <div class="field">
                        <label>Effective from</label>
                        <input class="input" type="datetime-local" name="published_at" value="{{ old('published_at', $editing?->published_at?->format('Y-m-d\TH:i') ?? now()->format('Y-m-d\TH:i')) }}" required>
                    </div>
                    <div class="field">
                        <label>Expires</label>
                        <input class="input" type="datetime-local" name="expires_at" value="{{ old('expires_at', $editing?->expires_at?->format('Y-m-d\TH:i')) }}">
                        <p class="cell-sub">Leave empty to keep the bulletin until it is switched off.</p>
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                            Show in the member disaster report
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save bulletin' : 'Publish bulletin' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Bulletins</h2>
                <span class="badge is-gray">{{ number_format($bulletins->total()) }}</span>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.weather.bulletins') }}" style="padding:0 18px 14px;">
            <input class="input" name="q" value="{{ $filters['q'] }}" placeholder="Search title, area or source" maxlength="120">
            <select class="select" name="hazard" onchange="this.form.submit()">
                <option value="">All hazards</option>
                @foreach ($hazards as $hazard)
                    <option value="{{ $hazard['key'] }}" @selected($filters['hazard'] === $hazard['key'])>{{ $hazard['label'] }}</option>
                @endforeach
            </select>
            <select class="select" name="state" onchange="this.form.submit()">
                <option value="all" @selected($filters['state'] === 'all')">Any status</option>
                <option value="live" @selected($filters['state'] === 'live')">Live now</option>
                <option value="scheduled" @selected($filters['state'] === 'scheduled')">Scheduled</option>
                <option value="expired" @selected($filters['state'] === 'expired')">Expired</option>
                <option value="hidden" @selected($filters['state'] === 'hidden')">Hidden</option>
            </select>
            <button class="btn" type="submit">Filter</button>
            @if ($filters['q'] !== '' || $filters['hazard'] !== '' || $filters['state'] !== 'all')
                <a class="btn btn-muted" href="{{ route('admin.weather.bulletins') }}">Reset</a>
            @endif
        </form>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Bulletin</th>
                        <th>Hazard</th>
                        <th>Area</th>
                        <th>Window</th>
                        <th>Source</th>
                        <th>Visibility</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($bulletins as $bulletin)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $bulletin->title }}</div>
                                <div class="cell-sub">{{ $bulletin->title_myanmar ?: $bulletin->body }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $bulletin->severity === 'danger' ? 'is-red' : ($bulletin->severity === 'warning' ? 'is-amber' : 'is-gray') }}">{{ ucfirst($bulletin->severity) }}</span>
                                <div class="cell-sub">{{ $bulletin->hazardLabel() }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $bulletin->place ?: 'Nationwide' }}</div>
                                @if ($bulletin->lat !== null)
                                    <div class="cell-sub mono">{{ number_format($bulletin->lat, 3) }}, {{ number_format($bulletin->lng, 3) }} ±{{ $bulletin->radius_km }} km</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $bulletin->published_at->format('Y-m-d H:i') }}
                                <div>{{ $bulletin->expires_at ? 'until '.$bulletin->expires_at->format('Y-m-d H:i') : 'no end date' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $bulletin->source_name }}</div>
                                @if ($bulletin->source_url)
                                    <a class="cell-sub" href="{{ $bulletin->source_url }}" target="_blank" rel="noopener noreferrer">Original</a>
                                @endif
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.weather.bulletins.toggle', $bulletin) }}">
                                    @csrf
                                    <button class="badge badge-button {{ $bulletin->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $bulletin->is_active ? 'Hide from members' : 'Show to members' }}">
                                        {{ $bulletin->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.weather.bulletins', array_merge(request()->only('q', 'hazard', 'state'), ['edit_bulletin' => $bulletin->id])) }}#bulletin-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.weather.bulletins.destroy', $bulletin) }}" onsubmit="return confirm('Delete this bulletin?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No bulletins match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $bulletins])
        </div>
    </section>
@endsection
