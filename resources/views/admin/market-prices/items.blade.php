@extends('admin.layouts.app')

@section('title', 'Market price items')
@section('heading', 'Market prices · Items')
@section('subheading', 'The commodity catalogue: banana, cigarettes, snacks, fuel, gold and more')

@section('content')
    @php($imageMaxMb = round(max(256, (int) config('market_prices.image_max_kb', 5120)) / 1024))
    @include('admin.market-prices.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">All items</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['categories']) }} categories</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Published</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible in the app</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Featured</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Shown on the price home</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Import &amp; export</h2>
                <span class="badge is-gray">CSV</span>
            </div>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.items.export', request()->only('q', 'category', 'state')) }}">Export CSV</a>
        </div>
        <form method="POST" action="{{ route('admin.prices.items.import') }}" enctype="multipart/form-data">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="items-file">CSV file</label>
                        <input class="input" id="items-file" type="file" name="file" accept=".csv,text/csv" required>
                        <p class="cell-sub">Up to 5,000 rows. Required: Name, Category. Optional: Slug, Name Myanmar, Unit, Unit Myanmar, Keywords, Featured, Active, Position. Rows are matched by slug and updated.</p>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">Import items</button>
            </div>
        </form>
    </section>

    <section class="panel" id="item-form">
        <div class="panel-head">
            <h2 class="panel-title">{{ $editing ? 'Edit item' : 'Add an item' }}</h2>
            @if ($editing)
                <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.items') }}">New item</a>
            @endif
        </div>
        <form method="POST" action="{{ $editing ? route('admin.prices.items.update', $editing) : route('admin.prices.items.store') }}" enctype="multipart/form-data">
            @csrf
            @if ($editing)
                @method('PATCH')
            @endif
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Category</label>
                        <select class="select" name="category_id" required>
                            @foreach ($categories as $category)
                                <option value="{{ $category->id }}" @selected((int) old('category_id', $editing?->category_id) === $category->id)>{{ $category->name }} ({{ $category->slug }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label>Name</label>
                        <input class="input" name="name" value="{{ old('name', $editing?->name) }}" maxlength="120" required>
                    </div>
                    <div class="field">
                        <label>Name (Myanmar)</label>
                        <input class="input" name="name_myanmar" value="{{ old('name_myanmar', $editing?->name_myanmar) }}" maxlength="160" required>
                    </div>
                    <div class="field">
                        <label>Slug</label>
                        <input class="input" name="slug" value="{{ old('slug', $editing?->slug) }}" maxlength="80" placeholder="auto from name">
                    </div>
                    <div class="field">
                        <label>Unit</label>
                        <input class="input" name="unit" value="{{ old('unit', $editing?->unit) }}" maxlength="40" required placeholder="viss, litre, pack, tical">
                    </div>
                    <div class="field">
                        <label>Unit (Myanmar)</label>
                        <input class="input" name="unit_myanmar" value="{{ old('unit_myanmar', $editing?->unit_myanmar) }}" maxlength="60" placeholder="ပိဿာ, လီတာ, ထုပ်">
                    </div>
                    <div class="field">
                        <label>Price currency</label>
                        <input class="input" name="price_currency" value="{{ old('price_currency', $editing?->price_currency) }}" maxlength="3" placeholder="{{ $currency }}" title="Empty means the board currency">
                        <span class="cell-sub">Only for rows quoted in another money, like the world spot in USD.</span>
                    </div>
                    <div class="field">
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="has_sell_price" value="0">
                            <input type="checkbox" name="has_sell_price" value="1" @checked(old('has_sell_price', $editing?->has_sell_price ?? false))>
                            Quoted with a sell side
                        </label>
                        <span class="cell-sub">Gold, currency and fuel show buy and sell together.</span>
                    </div>
                    <div class="field">
                        <label>Position</label>
                        <input class="input" type="number" name="position" value="{{ old('position', $editing?->position ?? 0) }}" min="0" max="9999">
                    </div>
                    <div class="field">
                        <label>Keywords</label>
                        <input class="input" name="keywords" value="{{ old('keywords', $editing?->keywords) }}" maxlength="255" placeholder="Search aliases">
                    </div>
                    <div class="field">
                        <label for="item-barcode">Barcode</label>
                        <input @class(['input', 'is-invalid' => $errors->has('barcode')]) id="item-barcode" name="barcode" value="{{ old('barcode', $editing?->barcode) }}" maxlength="20" inputmode="numeric" placeholder="8, 12, 13 or 14 digits">
                        <p class="cell-sub">The code printed on the pack. Spaces and dashes are ignored and the digits are stored padded to 14, so a 12-digit UPC-A and the 13-digit EAN beside it become one code a camera scan can find. Leave empty for loose produce, and clear the box to remove a code.</p>
                        @if ($editing?->barcode)
                            <p class="cell-sub">Stored as {{ $editing->barcode }}</p>
                        @endif
                        @error('barcode')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label>Description</label>
                        <input class="input" name="description" value="{{ old('description', $editing?->description) }}" maxlength="255">
                    </div>
                    <div class="field" style="grid-column:1/-1;">
                        <label for="item-image">Image</label>
                        <input @class(['input', 'is-invalid' => $errors->has('image')]) id="item-image" type="file" name="image" accept=".jpg,.jpeg,.png,.webp">
                        <p class="cell-sub">JPG, PNG or WebP up to {{ $imageMaxMb }} MB. Shown in the app header beside the item name; uploading replaces the current photo.</p>
                        @if ($editing?->image_url)
                            <img src="{{ $editing->image_url }}" alt="{{ $editing->name }}" style="display:block;max-width:120px;max-height:120px;border-radius:12px;object-fit:cover;margin-top:8px;">
                            <label class="cell-sub" style="display:flex;align-items:center;gap:8px;margin-top:6px;">
                                <input type="hidden" name="remove_image" value="0">
                                <input type="checkbox" name="remove_image" value="1">
                                Remove this image
                            </label>
                        @endif
                        @error('image')<p class="field-error">{{ $message }}</p>@enderror
                    </div>
                    <div class="field">
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_featured" value="0">
                            <input type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $editing?->is_featured ?? false))>
                            Featured item
                        </label>
                    </div>
                    <div class="field">
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_active" value="0">
                            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $editing?->is_active ?? true))>
                            Published
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn" type="submit">{{ $editing ? 'Save changes' : 'Add item' }}</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.prices.items') }}">
                <input class="input" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Search items">
                <select class="select" name="category" onchange="this.form.submit()">
                    <option value="">All categories</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->slug }}" @selected($filters['category'] === $category->slug)>{{ $category->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="">Any status</option>
                    <option value="active" @selected($filters['state'] === 'active')>Published</option>
                    <option value="inactive" @selected($filters['state'] === 'inactive')>Hidden</option>
                </select>
                <select class="select" name="featured" onchange="this.form.submit()">
                    <option value="">Any item</option>
                    <option value="featured" @selected($filters['featured'] === 'featured')>Featured</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="position" @selected($filters['sort'] === 'position')>Catalogue order</option>
                    <option value="name" @selected($filters['sort'] === 'name')>Name</option>
                    <option value="newest" @selected($filters['sort'] === 'newest')>Newest</option>
                </select>
                <button class="btn btn-sm" type="submit">Filter</button>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.items') }}">Reset</a>
            </form>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Category</th>
                        <th>Unit</th>
                        <th>Latest price</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $item)
                        @php($price = $latest[$item->id] ?? null)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $item->name }} @if ($item->is_featured)<span class="badge is-amber">Featured</span>@endif</div>
                                <div class="cell-sub">{{ $item->name_myanmar }} · {{ $item->slug }}</div>
                            </td>
                            <td>{{ $item->category?->name }}</td>
                            <td>{{ $item->unit }}</td>
                            <td>
                                @if ($price)
                                    <div class="cell-main">{{ \App\Modules\Wallet\Support\Money::format($price['price'], $item->priceCurrency() ?? $currency) }}</div>
                                    @if (($price['sell_price'] ?? null) !== null)
                                        <div class="cell-sub">sell {{ \App\Modules\Wallet\Support\Money::format($price['sell_price'], $item->priceCurrency() ?? $currency) }}</div>
                                    @endif
                                    <div class="cell-sub {{ $price['change'] > 0 ? 'is-up' : ($price['change'] < 0 ? 'is-down' : '') }}">
                                        {{ $price['change'] >= 0 ? '+' : '' }}{{ number_format($price['change_percent'], 1) }}% · {{ $price['updated_on'] }}
                                    </div>
                                @else
                                    <span class="cell-sub">No price</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $item->is_active ? 'is-green' : 'is-gray' }}">{{ $item->is_active ? 'Published' : 'Hidden' }}</span>
                            </td>
                            <td class="row-actions">
                                <a class="btn btn-sm btn-muted" href="{{ route('admin.prices.items', ['edit' => $item->id]) }}#item-form">Edit</a>
                                <form method="POST" action="{{ route('admin.prices.items.toggle', $item) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-muted" type="submit">{{ $item->is_active ? 'Hide' : 'Publish' }}</button>
                                </form>
                                <form method="POST" action="{{ route('admin.prices.items.destroy', $item) }}" onsubmit="return confirm('Delete this item and every price entry for it?')">
                                    @csrf
                                    @method('DELETE')
                                    <button class="btn btn-sm btn-muted" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="cell-sub">No items match the filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $items])
        </div>
    </section>
@endsection
