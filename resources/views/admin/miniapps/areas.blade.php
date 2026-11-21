@extends('admin.layouts.app')

@section('title', 'Mini apps areas')
@section('heading', 'Mini apps')
@section('subheading', 'Neighbourhoods members can browse businesses by')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Areas</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">Across all cities</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to members</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Businesses mapped</span>
            <span class="stat-value">{{ number_format($stats['businesses']) }}</span>
            <span class="stat-hint">Assigned to an area</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Cities</span>
            <span class="stat-value">{{ number_format($stats['cities']) }}</span>
            <span class="stat-hint">Distinct coverage</span>
        </div>
    </div>

    <section class="panel" id="area-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit area' : 'Add an area' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.areas') }}">New area</a>
            @else
                <span class="badge is-gray">Slug auto-generated</span>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.miniapps.areas.update', $editing) : route('admin.miniapps.areas.store') }}">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editing?->name) }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editing?->slug) }}" maxlength="140" placeholder="auto">
                    </div>
                    <div class="field">
                        <label>City</label>
                        <input class="input" name="city" value="{{ old('city', $editing?->city ?? 'Yangon') }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" min="0" name="position" value="{{ old('position', $editing?->position ?? 0) }}">
                    </div>
                    <div class="field">
                        <label>Latitude</label>
                        <input class="input" name="latitude" value="{{ old('latitude', $editing?->latitude) }}" placeholder="16.8409" required>
                    </div>
                    <div class="field">
                        <label>Longitude</label>
                        <input class="input" name="longitude" value="{{ old('longitude', $editing?->longitude) }}" placeholder="96.1735" required>
                    </div>
                    <div class="field full">
                        <label>Image URL</label>
                        <div class="media-input">
                            @if (old('image_url', $editing?->image_url))
                                <img class="thumb thumb-sm" src="{{ old('image_url', $editing?->image_url) }}" alt="">
                            @endif
                            <input class="input" name="image_url" value="{{ old('image_url', $editing?->image_url) }}" maxlength="500" placeholder="https://…">
                        </div>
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
                <button class="btn" type="submit">{{ $editing ? 'Save area' : 'Create area' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Areas</h2>
                <span class="badge is-gray">{{ number_format($areas->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.miniapps.areas') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, slug or city">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.areas') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Area</th>
                        <th>City</th>
                        <th class="num">Businesses</th>
                        <th>Coordinates</th>
                        <th>Position</th>
                        <th>Visibility</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($areas as $area)
                        <tr>
                            <td>
                                <div class="tree-cell">
                                    @if ($area->image_url)
                                        <img class="thumb thumb-sm" src="{{ $area->image_url }}" alt="">
                                    @else
                                        <span class="category-avatar">{{ mb_strtoupper(mb_substr($area->name, 0, 1)) }}</span>
                                    @endif
                                    <div class="tree-text">
                                        <div class="cell-main">{{ $area->name }}</div>
                                        <div class="cell-sub mono">{{ $area->slug }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="cell-sub">{{ $area->city }}</td>
                            <td class="num">
                                <a href="{{ route('admin.miniapps.businesses', ['area' => $area->id]) }}">{{ number_format($area->businesses_count) }}</a>
                            </td>
                            <td class="cell-sub mono">{{ $area->latitude }}, {{ $area->longitude }}</td>
                            <td class="num">#{{ number_format($area->position) }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.miniapps.areas.toggle', $area) }}">
                                    @csrf
                                    @method('PATCH')
                                    <button class="badge badge-button {{ $area->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $area->is_active ? 'Hide from members' : 'Show to members' }}">
                                        {{ $area->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.areas', ['edit' => $area->id]) }}#area-form">Edit</a>
                                    @if ($area->businesses_count > 0)
                                        <button class="btn btn-sm btn-muted" type="button" disabled title="Move the businesses in this area first.">Delete</button>
                                    @else
                                        <form method="POST" action="{{ route('admin.miniapps.areas.destroy', $area) }}" onsubmit="return confirm('Delete this area?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No areas match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
