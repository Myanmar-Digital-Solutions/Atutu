@extends('partner.layouts.app')

@section('title', 'Menu & options')
@section('heading', 'Menu &amp; options')
@section('subheading', $restaurant->name.' · '.$products->count().' dishes · '.$categories->count().' sections')

@section('content')
    <div class="grid-2">
        <section class="panel menu-add-panel">
            <div class="panel-head">
                <h2 class="panel-title">Add a dish</h2>
                <span class="badge is-gray">Goes live immediately</span>
            </div>
            <form method="POST" action="{{ route('partner.menu.dishes.store') }}">
                @csrf
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="dish-name">Dish name</label>
                            <input class="input" id="dish-name" name="name" maxlength="120" required value="{{ old('name') }}" placeholder="Mohinga">
                        </div>
                        <div class="field">
                            <label for="dish-price">Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input class="input" id="dish-price" name="price" type="number" min="0" max="100000000" required value="{{ old('price') }}">
                        </div>
                        <div class="field">
                            <label for="dish-category">Section</label>
                            <select class="select" id="dish-category" name="category_id">
                                <option value="">Uncategorised</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" @selected((int) old('category_id') === $category->id)>{{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="dish-item">Catalog item</label>
                            <select class="select" id="dish-item" name="item_id">
                                <option value="">Not linked</option>
                                @foreach ($masterItems as $masterItem)
                                    <option value="{{ $masterItem->id }}" @selected((int) old('item_id') === $masterItem->id)>{{ $masterItem->category?->name }} — {{ $masterItem->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="dish-prep">Prep minutes</label>
                            <input class="input" id="dish-prep" name="preparation_minutes" type="number" min="0" max="240" value="{{ old('preparation_minutes') }}" placeholder="12">
                        </div>
                        <div class="field">
                            <label for="dish-description">Description</label>
                            <input class="input" id="dish-description" name="description" maxlength="1000" value="{{ old('description') }}" placeholder="Rice noodles in fish broth">
                        </div>
                        <div class="field">
                            <label>Flags</label>
                            <label class="check"><input type="checkbox" name="is_featured" value="1" @checked(old('is_featured'))> Bestseller badge</label>
                            <label class="check"><input type="checkbox" name="is_active" value="1" checked> Visible to customers</label>
                        </div>
                    </div>
                </div>
                <div class="panel-body" style="padding-top: 0;">
                    <button class="btn btn-primary" type="submit">Add dish</button>
                </div>
            </form>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Menu sections</h2>
            </div>
            <div class="panel-body">
                <form class="inline-form" method="POST" action="{{ route('partner.menu.categories.store') }}">
                    @csrf
                    <div class="field" style="flex:1;">
                        <label for="category-name">New section</label>
                        <input class="input" id="category-name" name="name" maxlength="80" required placeholder="Noodles, Drinks, Desserts">
                    </div>
                    <button class="btn btn-sm" type="submit">Add</button>
                </form>
                <div class="cell-sub" style="margin-top: 12px;">{{ $categories->pluck('name')->implode(' · ') ?: 'No sections yet. Dishes fall under “More items”.' }}</div>
            </div>
        </section>
    </div>

    @php
        $sections = $categories->map(fn ($category) => [
            'name' => $category->name,
            'items' => $products->where('shop_category_id', $category->id),
        ]);
        if ($uncategorized->isNotEmpty()) {
            $sections->push(['name' => 'More items', 'items' => $uncategorized]);
        }
    @endphp

    @forelse ($sections as $section)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">{{ $section['name'] }}</h2>
                <span class="badge is-gray">{{ $section['items']->count() }} item{{ $section['items']->count() === 1 ? '' : 's' }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Dish</th>
                            <th class="num">Price</th>
                            <th class="num">Options</th>
                            <th>Availability</th>
                            <th>Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($section['items'] as $product)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $product->name }}</div>
                                    <div class="cell-sub">
                                        {{ \Illuminate\Support\Str::limit($product->description, 70) ?: 'No description' }}
                                        @if ($product->is_featured)
                                            · <span class="badge tiny is-amber">Bestseller</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="num">{{ number_format((int) $product->effectivePrice()) }}</td>
                                <td class="num">
                                    {{ $product->option_groups_count }}
                                </td>
                                <td>
                                    <span class="badge {{ $product->is_active ? 'is-green' : 'is-gray' }}">
                                        {{ $product->is_active ? 'Live' : 'Hidden' }}
                                    </span>
                                </td>
                                <td>
                                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                                        <a class="btn btn-sm" href="{{ route('partner.menu.options', $product) }}">Options</a>
                                        <form method="POST" action="{{ route('partner.menu.dishes.toggle', $product) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-ghost" type="submit">{{ $product->is_active ? 'Hide' : 'Show' }}</button>
                                        </form>
                                    </div>
                                    <details class="dish-details">
                                        <summary>Edit details</summary>
                                        <form method="POST" action="{{ route('partner.menu.dishes.update', $product) }}">
                                            @csrf
                                            @method('PUT')
                                            <div class="form-grid">
                                                <div class="field">
                                                    <label>Name</label>
                                                    <input class="input" name="name" maxlength="120" required value="{{ $product->name }}">
                                                </div>
                                                <div class="field">
                                                    <label>Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                                                    <input class="input" name="price" type="number" min="0" max="100000000" required value="{{ (int) $product->price }}">
                                                </div>
                                                <div class="field">
                                                    <label>Section</label>
                                                    <select class="select" name="category_id">
                                                        <option value="">Uncategorised</option>
                                                        @foreach ($categories as $category)
                                                            <option value="{{ $category->id }}" @selected((int) $product->shop_category_id === $category->id)>{{ $category->name }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Prep minutes</label>
                                                    <input class="input" name="preparation_minutes" type="number" min="0" max="240" value="{{ $product->preparation_minutes }}">
                                                </div>
                                                <div class="field" style="grid-column: 1 / -1;">
                                                    <label>Description</label>
                                                    <input class="input" name="description" maxlength="1000" value="{{ $product->description }}">
                                                </div>
                                                <div class="field">
                                                    <label>Flags</label>
                                                    <label class="check"><input type="checkbox" name="is_featured" value="1" @checked($product->is_featured)> Bestseller</label>
                                                    <label class="check"><input type="checkbox" name="is_active" value="1" @checked($product->is_active)> Visible</label>
                                                </div>
                                            </div>
                                            <button class="btn btn-primary btn-sm" type="submit" style="margin-top: 10px;">Save dish</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body empty" style="padding: 32px 20px; text-align: center;">
                No dishes yet. Add your first dish above, then give it size/extras option groups.
            </div>
        </section>
    @endforelse
@endsection
