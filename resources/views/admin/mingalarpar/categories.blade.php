@extends('admin.layouts.app')

@section('title', 'Mingalarpar categories')
@section('heading', 'Mingalarpar')
@section('subheading', 'Catalogue categories used by card offers')

@section('content')
    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Categories</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All catalogue categories</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to cardholders</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Shown on the home screen</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">Assigned across categories</span>
        </div>
    </div>

    <section class="panel" id="category-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit category' : 'Create a category' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.categories') }}">New category</a>
            @else
                <span class="badge is-gray">Slug auto-generated</span>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.mingalarpar.categories.update', $editing) : route('admin.mingalarpar.categories.store') }}">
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
                        <label>Parent</label>
                        <select class="select" name="parent_id">
                            <option value="">Top level</option>
                            @foreach ($categories as $category)
                                @if (! $editing || $category->id !== $editing->id)
                                    <option value="{{ $category->id }}" @selected((int) old('parent_id', $editing?->parent_id) === $category->id)>
                                        {{ $category->name }}
                                    </option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" min="0" name="position" value="{{ old('position', $editing?->position ?? 0) }}">
                    </div>
                    <div class="field">
                        <label>Icon</label>
                        <input class="input" name="icon" value="{{ old('icon', $editing?->icon) }}" maxlength="80" placeholder="utensils">
                    </div>
                    <div class="field">
                        <label>Image URL</label>
                        <div class="media-input">
                            @if (old('image_url', $editing?->image_url))
                                <img class="thumb thumb-sm" src="{{ old('image_url', $editing?->image_url) }}" alt="">
                            @endif
                            <input class="input" name="image_url" value="{{ old('image_url', $editing?->image_url) }}" maxlength="500" placeholder="https://…">
                        </div>
                    </div>
                    <div class="field full">
                        <label>Description</label>
                        <textarea class="input" name="description" maxlength="500">{{ old('description', $editing?->description) }}</textarea>
                    </div>
                    <div class="field">
                        <label>Visibility</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                            Active
                        </label>
                    </div>
                    <div class="field">
                        <label>Home screen</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $editing?->is_featured ?? false))>
                            Featured
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save category' : 'Create category' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Catalogue categories</h2>
                <span class="badge is-gray">{{ number_format($visible->count()) }} of {{ number_format($categories->count()) }}</span>
                @if ($hierarchy)
                    <span class="badge is-blue">Tree view</span>
                @endif
            </div>
            <form class="filters" method="GET" action="{{ route('admin.mingalarpar.categories') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, slug or description">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All visibility</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="hidden" @selected($status === 'hidden')>Hidden</option>
                </select>
                <select class="select" name="featured" onchange="this.form.submit()">
                    <option value="all" @selected($featured === 'all')>All categories</option>
                    <option value="featured" @selected($featured === 'featured')>Featured</option>
                    <option value="regular" @selected($featured === 'regular')>Not featured</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="position" @selected($sort === 'position')>Manual order</option>
                    <option value="name" @selected($sort === 'name')>Name A–Z</option>
                    <option value="offers" @selected($sort === 'offers')>Most offers</option>
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($hasFilters)
                    <a class="btn btn-muted" href="{{ route('admin.mingalarpar.categories') }}">Reset</a>
                @endif
            </form>
        </div>

        @if ($hierarchy && $visible->contains(fn ($category) => $category->children_count > 0))
            <div class="panel-toolbar">
                <button class="btn btn-sm btn-muted" type="button" data-tree-action="expand">Expand all</button>
                <button class="btn btn-sm btn-muted" type="button" data-tree-action="collapse">Collapse all</button>
                <span class="help">Use ↑ / ↓ to change the order cardholders see.</span>
            </div>
        @endif

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Parent</th>
                        <th class="num">Offers</th>
                        <th>Position</th>
                        <th>Visibility</th>
                        <th>Featured</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php
                            $category = $row['category'];
                            $bounds = $boundaries[$category->id] ?? ['first' => true, 'last' => true];
                            $inUse = $category->offers_count > 0 || $category->children_count > 0;
                        @endphp
                        <tr data-depth="{{ $row['depth'] }}">
                            <td>
                                <div class="tree-cell" style="padding-left: {{ $row['depth'] * 22 }}px;">
                                    @if ($hierarchy && $row['has_children'])
                                        <button class="tree-toggle" type="button" data-toggle-category aria-expanded="true" title="Collapse children">▾</button>
                                    @elseif ($hierarchy)
                                        <span class="tree-spacer"></span>
                                    @endif
                                    @if ($category->image_url)
                                        <img class="thumb thumb-sm" src="{{ $category->image_url }}" alt="">
                                    @else
                                        <span class="category-avatar">{{ mb_strtoupper(mb_substr($category->name, 0, 1)) }}</span>
                                    @endif
                                    <div class="tree-text">
                                        <div class="cell-main">
                                            {{ $category->name }}
                                            @if ($category->children_count > 0)
                                                <span class="badge is-gray tiny">{{ number_format($category->children_count) }} sub</span>
                                            @endif
                                        </div>
                                        <div class="cell-sub mono">{{ $category->slug }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="cell-sub">{{ $category->parent?->name ?? 'Top level' }}</td>
                            <td class="num">
                                <a href="{{ route('admin.mingalarpar.offers', ['category' => $category->id]) }}">{{ number_format($category->offers_count) }}</a>
                            </td>
                            <td>
                                <div class="position-cell">
                                    <span class="position-value">#{{ number_format($category->position) }}</span>
                                    @if ($sort === 'position')
                                        <form method="POST" action="{{ route('admin.mingalarpar.categories.move', $category) }}">
                                            @csrf
                                            <input type="hidden" name="direction" value="up">
                                            <button class="btn btn-sm btn-muted btn-icon" type="submit" @disabled($bounds['first']) title="Move up">↑</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.mingalarpar.categories.move', $category) }}">
                                            @csrf
                                            <input type="hidden" name="direction" value="down">
                                            <button class="btn btn-sm btn-muted btn-icon" type="submit" @disabled($bounds['last']) title="Move down">↓</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.mingalarpar.categories.toggle', $category) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="field" value="active">
                                    <button class="badge badge-button {{ $category->is_active ? 'is-green' : 'is-gray' }}" type="submit" title="{{ $category->is_active ? 'Hide from cardholders' : 'Show to cardholders' }}">
                                        {{ $category->is_active ? 'Active' : 'Hidden' }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.mingalarpar.categories.toggle', $category) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="field" value="featured">
                                    <button class="badge badge-button {{ $category->is_featured ? 'is-violet' : 'is-gray' }}" type="submit" title="{{ $category->is_featured ? 'Remove from home screen' : 'Show on home screen' }}">
                                        {{ $category->is_featured ? 'Featured' : 'Standard' }}
                                    </button>
                                </form>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.categories', ['edit' => $category->id]) }}#category-form">Edit</a>
                                    @if ($inUse)
                                        <button class="btn btn-sm btn-muted" type="button" disabled title="Move or remove offers and child categories first.">Delete</button>
                                    @else
                                        <form method="POST" action="{{ route('admin.mingalarpar.categories.destroy', $category) }}" onsubmit="return confirm('Delete this category?');">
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
                            <td colspan="7" class="empty">
                                @if ($hasFilters)
                                    No categories match these filters. <a href="{{ route('admin.mingalarpar.categories') }}">Reset the filters</a>.
                                @else
                                    No categories yet. Create the first one above.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($hierarchy)
        <script>
            (function () {
                var rows = Array.prototype.slice.call(document.querySelectorAll('tr[data-depth]'));

                function apply() {
                    var collapsed = [];

                    rows.forEach(function (row) {
                        var depth = parseInt(row.getAttribute('data-depth'), 10) || 0;

                        while (collapsed.length && collapsed[collapsed.length - 1] >= depth) {
                            collapsed.pop();
                        }

                        row.style.display = collapsed.length ? 'none' : '';

                        var toggle = row.querySelector('[data-toggle-category]');

                        if (toggle && toggle.getAttribute('aria-expanded') === 'false') {
                            collapsed.push(depth);
                        }
                    });
                }

                rows.forEach(function (row) {
                    var toggle = row.querySelector('[data-toggle-category]');

                    if (! toggle) {
                        return;
                    }

                    toggle.addEventListener('click', function () {
                        var expanded = toggle.getAttribute('aria-expanded') === 'true';
                        toggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                        toggle.textContent = expanded ? '▸' : '▾';
                        apply();
                    });
                });

                document.querySelectorAll('[data-tree-action]').forEach(function (button) {
                    button.addEventListener('click', function () {
                        var expand = button.getAttribute('data-tree-action') === 'expand';

                        document.querySelectorAll('[data-toggle-category]').forEach(function (toggle) {
                            toggle.setAttribute('aria-expanded', expand ? 'true' : 'false');
                            toggle.textContent = expand ? '▾' : '▸';
                        });

                        apply();
                    });
                });
            })();
        </script>
    @endif
@endsection
