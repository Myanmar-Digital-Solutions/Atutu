@extends('admin.layouts.app')

@section('title', 'Mini apps businesses')
@section('heading', 'Mini apps')
@section('subheading', 'Local businesses listed in the directory and nearby screens')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Businesses</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to members</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Not shown in the app</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Highlighted listings</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Promotions</span>
            <span class="stat-value">{{ number_format($stats['promotions']) }}</span>
            <span class="stat-hint">Across all businesses</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Deleted</span>
            <span class="stat-value">{{ number_format($stats['deleted']) }}</span>
            <span class="stat-hint">Recoverable</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.miniapps.businesses') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, description or address">
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>All states</option>
                    <option value="active" @selected($state === 'active')>Active</option>
                    <option value="hidden" @selected($state === 'hidden')>Hidden</option>
                    <option value="featured" @selected($state === 'featured')>Featured</option>
                    <option value="deleted" @selected($state === 'deleted')>Deleted</option>
                </select>
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="all" @selected($category === 'all')>All categories</option>
                    @foreach (\App\Modules\MiniApps\Models\Business::CATEGORY_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($category === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="subcategory" onchange="this.form.submit()">
                    <option value="all" @selected($subcategory === 'all')>All subcategories</option>
                    @foreach (\App\Modules\MiniApps\Models\Business::SUBCATEGORIES as $categoryValue => $subcategories)
                        @continue($category !== 'all' && $category !== $categoryValue)
                        <optgroup label="{{ \App\Modules\MiniApps\Models\Business::CATEGORY_LABELS[$categoryValue] ?? ucfirst($categoryValue) }}">
                            @foreach ($subcategories as $value => $label)
                                <option value="{{ $value }}" @selected($subcategory === $value)>{{ $label }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($businessType === 'all')>All business types</option>
                    @foreach (\App\Modules\MiniApps\Models\Business::BUSINESS_TYPE_LABELS as $value => $label)
                        <option value="{{ $value }}" @selected($businessType === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="select" name="area" onchange="this.form.submit()">
                    <option value="">All areas</option>
                    @foreach ($areas as $area)
                        <option value="{{ $area->id }}" @selected($areaId === $area->id)>{{ $area->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                    <option value="rating" @selected($sort === 'rating')>Best rated</option>
                    <option value="promotions" @selected($sort === 'promotions')>Most promotions</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $state !== 'all' || $category !== 'all' || $subcategory !== 'all' || $businessType !== 'all' || $areaId > 0)
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.businesses') }}">Reset</a>
                @endif
            </form>
            <div style="display:flex;align-items:center;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.miniapps.businesses.export', request()->query()) }}">Export CSV</a>
                <span class="badge is-gray">{{ number_format($businesses->total()) }} businesses</span>
            </div>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Business</th>
                        <th>Area</th>
                        <th class="num">Rating</th>
                        <th class="num">Promotions</th>
                        <th>Visibility</th>
                        <th>Featured</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($businesses as $business)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($business->trashed())
                                        {{ $business->name }}
                                    @else
                                        <a href="{{ route('admin.miniapps.businesses.show', $business) }}">{{ $business->name }}</a>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $business->categoryLabel() }}
                                    @if ($business->subcategoryLabel())
                                        · {{ $business->subcategoryLabel() }}
                                    @endif
                                    @if ($business->businessTypeLabel())
                                        · {{ $business->businessTypeLabel() }}
                                    @endif
                                    {{ $business->address ? ' · '.$business->address : '' }}
                                </div>
                            </td>
                            <td class="cell-sub">{{ $business->area?->name ?? '—' }}</td>
                            <td class="num">{{ number_format($business->rating, 1) }}</td>
                            <td class="num">{{ number_format($business->promotions_count) }}</td>
                            <td>
                                @if ($business->trashed())
                                    <span class="badge is-red">Deleted</span>
                                @elseif ($business->is_active)
                                    <span class="badge is-green">Active</span>
                                @else
                                    <span class="badge is-gray">Hidden</span>
                                @endif
                            </td>
                            <td>
                                @if ($business->is_featured)
                                    <span class="badge is-violet">Featured</span>
                                @else
                                    <span class="badge is-gray">Standard</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    @if ($business->trashed())
                                        <form method="POST" action="{{ route('admin.miniapps.businesses.restore', $business->id) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Restore</button>
                                        </form>
                                    @else
                                        <a class="btn btn-sm" href="{{ route('admin.miniapps.businesses.show', $business) }}">View</a>
                                        <form method="POST" action="{{ route('admin.miniapps.businesses.toggle', $business) }}">
                                            @csrf
                                            <input type="hidden" name="field" value="active">
                                            <button class="btn btn-sm" type="submit">{{ $business->is_active ? 'Hide' : 'Show' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.miniapps.businesses.toggle', $business) }}">
                                            @csrf
                                            <input type="hidden" name="field" value="featured">
                                            <button class="btn btn-sm" type="submit">{{ $business->is_featured ? 'Unfeature' : 'Feature' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.miniapps.businesses.destroy', $business) }}" onsubmit="return confirm('Delete this business? Its promotions stay but are hidden until restored.');">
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
                            <td colspan="7" class="empty">No businesses match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $businesses])
        </div>
    </section>
@endsection
