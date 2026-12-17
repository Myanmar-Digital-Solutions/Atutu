@extends('admin.layouts.app')

@section('title', 'Territories')
@section('heading', 'Territory')
@section('subheading', 'Myanmar’s administrative ladder, and who represents each rung')

@section('content')
    @include('admin.territory.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Territories</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Across every level</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Townships</span>
            <span class="stat-value">{{ number_format($stats['townships']) }}</span>
            <span class="stat-hint">{{ number_format($stats['regions']) }} regions / states above them</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Districts drawn</span>
            <span class="stat-value">{{ number_format($stats['districts']) }}</span>
            <span class="stat-hint">Operator work — not in the snapshot</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Held by an agent</span>
            <span class="stat-value">{{ number_format($stats['held']) }}</span>
            <span class="stat-hint">{{ number_format($stats['bridged_areas']) }} areas bridged</span>
        </div>
    </div>

    <section class="panel" id="division-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit territory' : 'Add a territory' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.divisions') }}">New territory</a>
            @else
                <span class="badge is-gray">Districts are drawn here; townships come from the OSM import</span>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.territory.divisions.update', $editing) : route('admin.territory.divisions.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Level</label>
                        <select class="input" name="level" required>
                            @foreach (\App\Modules\Territory\Models\GeoDivision::LEVEL_LABELS as $value => $label)
                                <option value="{{ $value }}" @selected(old('level', $editing?->level ?? 'district') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('level')<div class="cell-sub">{{ $message }}</div>@enderror
                    </div>
                    <div class="field">
                        <label>Sits under</label>
                        <select class="input" name="parent_id">
                            <option value="">— top of the ladder —</option>
                            <optgroup label="Regions / states">
                                @foreach ($regions as $region)
                                    <option value="{{ $region->id }}" @selected((int) old('parent_id', $editing?->parent_id) === (int) $region->id)>
                                        {{ $region->name }}@if ($region->name_local) — {{ $region->name_local }}@endif
                                    </option>
                                @endforeach
                            </optgroup>
                            <optgroup label="Districts">
                                @foreach ($districts as $district)
                                    <option value="{{ $district->id }}" @selected((int) old('parent_id', $editing?->parent_id) === (int) $district->id)>
                                        {{ $district->name }}@if ($district->parent) — {{ $district->parent->name }}@endif
                                    </option>
                                @endforeach
                            </optgroup>
                        </select>
                        @error('parent_id')<div class="cell-sub">{{ $message }}</div>@enderror
                    </div>
                    <div class="field">
                        <label>Constitutional kind (regions only)</label>
                        <select class="input" name="kind">
                            <option value="">— not a region —</option>
                            @foreach (\App\Modules\Territory\Models\GeoDivision::KINDS as $value => $label)
                                <option value="{{ $value }}" @selected(old('kind', $editing?->kind) === $value)>{{ $label }} ({{ $value }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editing?->name) }}" maxlength="160" required>
                    </div>
                    <div class="field">
                        <label>မြန်မာ name</label>
                        <input class="input" name="name_local" value="{{ old('name_local', $editing?->name_local) }}" maxlength="160" placeholder="ဘိုကလေးမြို့နယ်">
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editing?->slug) }}" maxlength="180" placeholder="auto">
                    </div>
                    <div class="field">
                        <label>Latitude</label>
                        <input class="input" name="latitude" value="{{ old('latitude', $editing?->latitude) }}" placeholder="16.8409">
                    </div>
                    <div class="field">
                        <label>Longitude</label>
                        <input class="input" name="longitude" value="{{ old('longitude', $editing?->longitude) }}" placeholder="96.1735">
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" min="0" name="position" value="{{ old('position', $editing?->position ?? 0) }}">
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                            Active
                        </label>
                    </div>
                    @if ($editing)
                        <div class="field">
                            <label>Delete instead of save</label>
                            <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                                <input type="checkbox" name="delete" value="1">
                                Remove this row (refused while it has children, agents or merchants filed under it)
                            </label>
                        </div>
                    @endif
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save territory' : 'Create territory' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Ladder</h2>
                <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.territory.divisions') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, Burmese name or slug">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.territory.divisions') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Territory</th>
                    <th>Level</th>
                    <th>Under</th>
                    <th class="num">Agents</th>
                    <th>Visibility</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>
                            <div class="tree-text">
                                <div class="cell-main">{{ $row->name }}</div>
                                <div class="cell-sub">{{ $row->name_local ?: $row->slug }}</div>
                            </div>
                        </td>
                        <td><span class="badge is-gray">{{ $row->levelLabel() }}</span></td>
                        <td class="cell-sub">{{ $row->parent?->name ?? '—' }}</td>
                        <td class="num">
                            <a href="{{ route('admin.territory.agents', ['q' => $row->name]) }}">{{ number_format($row->agents_count) }}</a>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('admin.territory.divisions.toggle', $row) }}">
                                @csrf
                                @method('PATCH')
                                <button class="badge badge-button {{ $row->is_active ? 'is-green' : 'is-gray' }}" type="submit">
                                    {{ $row->is_active ? 'Active' : 'Hidden' }}
                                </button>
                            </form>
                        </td>
                        <td>
                            <div class="row-actions">
                                <a class="btn btn-sm btn-muted" href="{{ route('admin.territory.divisions', ['edit' => $row->id]) }}#division-form">Edit</a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No territory matches this filter.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Refreshing the ladder</h2>
            <span class="badge is-gray">Artisan</span>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                Townships and regions come from the OpenStreetMap snapshot in
                <code>database/data/yangon-osm</code>. Re-importing refreshes spellings and
                coordinates, keeps districts an operator has drawn, and re-bridges the mini-app
                areas by slug:
            </p>
            <div class="cell-sub mono">php database/data/yangon-osm/refresh.php &amp;&amp; php artisan territory:import-geography</div>
        </div>
    </section>
@endsection
