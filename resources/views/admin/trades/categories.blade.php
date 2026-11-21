@extends('admin.layouts.app')

@section('title', 'Trade categories')
@section('heading', 'Trade')
@section('subheading', 'Taxonomy used by the wholesale catalog, RFQs and trade leads')

@section('content')
    @include('admin.trades.partials.tabs')

    @php
        $activeCategories = $categories->where('is_active', true)->count();
        $linkedProducts = $categories->sum('products_count');
    @endphp

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Categories</span>
            <span class="stat-value">{{ number_format($categories->count()) }}</span>
            <span class="stat-hint">Including subcategories</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($activeCategories) }}</span>
            <span class="stat-hint">Available to sellers</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($categories->count() - $activeCategories) }}</span>
            <span class="stat-hint">Kept for existing records</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Linked products</span>
            <span class="stat-value">{{ number_format($linkedProducts) }}</span>
            <span class="stat-hint">Across all categories</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Add a category</h2>
                <p class="cell-sub" style="margin:6px 0 0;">New categories appear in the seller product form and the trade meta endpoint.</p>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.trades.categories.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="name_en">English name</label>
                        <input class="input" id="name_en" type="text" name="name_en" value="{{ old('name_en') }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label for="name_my">Burmese name</label>
                        <input class="input" id="name_my" type="text" name="name_my" value="{{ old('name_my') }}" maxlength="120" placeholder="မြန်မာ အမည်">
                    </div>
                    <div class="field">
                        <label for="slug">Slug</label>
                        <input class="input mono" id="slug" type="text" name="slug" value="{{ old('slug') }}" maxlength="80" placeholder="Generated from the English name">
                    </div>
                    <div class="field">
                        <label for="parent_id">Parent category</label>
                        <select class="select" id="parent_id" name="parent_id">
                            <option value="">Top level</option>
                            @foreach ($parents as $parent)
                                <option value="{{ $parent->id }}" @selected((int) old('parent_id') === (int) $parent->id)>{{ $parent->name_en }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="applies_to">Applies to</label>
                        <select class="select" id="applies_to" name="applies_to">
                            @foreach (['all' => 'All trade', 'b2b' => 'B2B only', 'b2c' => 'B2C only'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('applies_to', 'all') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="icon">Icon key</label>
                        <input class="input mono" id="icon" type="text" name="icon" value="{{ old('icon') }}" maxlength="80" placeholder="Optional">
                    </div>
                    <div class="field">
                        <label for="position">Sort position</label>
                        <input class="input" id="position" type="number" name="position" min="0" max="65535" value="{{ old('position', 0) }}">
                    </div>
                </div>
            </div>

            <div class="form-actions" style="padding:0 18px 18px;">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked(old('is_active', true))>
                    Visible in the app
                </label>
                <button class="btn btn-primary" type="submit">Create category</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">All categories</h2>
            <span class="badge is-gray">{{ number_format($categories->count()) }} total</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th>Parent</th>
                        <th>Slug</th>
                        <th>Applies to</th>
                        <th class="num">Products</th>
                        <th class="num">Position</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($categories as $category)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $category->name_en }}</div>
                                @if ($category->name_my)
                                    <div class="cell-sub">{{ $category->name_my }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $category->parent?->name_en ?? '—' }}</td>
                            <td class="cell-sub mono">{{ $category->slug }}</td>
                            <td class="cell-sub">{{ strtoupper($category->applies_to) }}</td>
                            <td class="num">{{ number_format((int) $category->products_count) }}</td>
                            <td class="num">{{ number_format((int) $category->position) }}</td>
                            <td>
                                <span class="badge {{ $category->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $category->is_active ? 'Active' : 'Hidden' }}
                                </span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.trades.categories.toggle', $category) }}" style="margin-bottom:8px;">
                                    @csrf
                                    <button class="btn btn-sm" type="submit">{{ $category->is_active ? 'Hide' : 'Activate' }}</button>
                                </form>

                                <details>
                                    <summary class="btn btn-sm btn-muted">Edit</summary>
                                    <form method="POST" action="{{ route('admin.trades.categories.update', $category) }}" style="margin-top:10px;">
                                        @csrf
                                        @method('PUT')
                                        <div class="form-grid" style="min-width:320px;">
                                            <div class="field">
                                                <label>English name</label>
                                                <input class="input" type="text" name="name_en" value="{{ $category->name_en }}" maxlength="120" required>
                                            </div>
                                            <div class="field">
                                                <label>Burmese name</label>
                                                <input class="input" type="text" name="name_my" value="{{ $category->name_my }}" maxlength="120">
                                            </div>
                                            <div class="field">
                                                <label>Slug</label>
                                                <input class="input mono" type="text" name="slug" value="{{ $category->slug }}" maxlength="80">
                                            </div>
                                            <div class="field">
                                                <label>Parent</label>
                                                <select class="select" name="parent_id">
                                                    <option value="">Top level</option>
                                                    @foreach ($parents as $parent)
                                                        @continue($parent->id === $category->id)
                                                        <option value="{{ $parent->id }}" @selected((int) $category->parent_id === (int) $parent->id)>{{ $parent->name_en }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Applies to</label>
                                                <select class="select" name="applies_to">
                                                    @foreach (['all' => 'All trade', 'b2b' => 'B2B only', 'b2c' => 'B2C only'] as $value => $label)
                                                        <option value="{{ $value }}" @selected($category->applies_to === $value)>{{ $label }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div class="field">
                                                <label>Position</label>
                                                <input class="input" type="number" name="position" min="0" max="65535" value="{{ (int) $category->position }}">
                                            </div>
                                        </div>
                                        <input type="hidden" name="is_active" value="{{ $category->is_active ? 1 : 0 }}">
                                        <button class="btn btn-sm btn-primary" type="submit" style="margin-top:10px;">Save</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No categories yet. Create the first one above.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
