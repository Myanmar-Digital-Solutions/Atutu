@extends('admin.layouts.app')

@php
    $currency = config('atutu.shop.currency', 'MMK');
    $productType = old('product_type', $product->product_type ?? \App\Modules\Shop\Models\Product::TYPE_PHYSICAL);
    $isDigital = in_array($productType, ['music', 'ebook'], true);
    $tagsValue = old('tags', implode(', ', $product->tags ?? []));
    $digitalMaxMb = round(max(1024, (int) config('atutu.shop.digital_max_kb', 102400)) / 1024);
    $imageMaxMb = round(\App\Modules\Shop\Support\ProductImageStorage::MAX_KB / 1024);
    $typeOptions = [
        'physical' => [
            'label' => 'Physical',
            'hint' => 'Stock, shipping and dimensions',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>',
        ],
        'music' => [
            'label' => 'Music',
            'hint' => 'MP3 download, always in stock',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>',
        ],
        'ebook' => [
            'label' => 'eBook',
            'hint' => 'PDF or EPUB download',
            'icon' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2Z"/></svg>',
        ],
    ];
    $royaltyRoles = \App\Modules\Shop\Models\ProductRoyaltySplit::ROLE_LABELS;
    $creditRows = old('credits');
    if ($creditRows === null) {
        $creditRows = $royaltySplits->map(fn ($split) => [
            'role' => $split->role,
            'name' => $split->display_name,
            'user_phone' => $split->user?->phone,
            'publisher_id' => $split->publisher_id,
            'share_percent' => $split->share_bps / 100,
        ])->all();
    }
@endphp

@section('title', $product->exists ? 'Edit product' : 'New product')
@section('heading', 'Shop')
@section('subheading', ($product->exists ? 'Edit product · '.$product->name : 'New product · Add a product to the shop catalog'))

@section('content')
    @include('admin.shop.partials.tabs')

    <form id="product-form"
          method="POST"
          enctype="multipart/form-data"
          data-currency="{{ $currency }}"
          action="{{ $product->exists ? route('admin.shop.products.update', $product) : route('admin.shop.products.store') }}">
        @csrf
        @if ($product->exists)
            @method('PUT')
        @endif

        <div class="product-editor">
            <div class="product-editor-main">
                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Basics</h2>
                        <span class="badge is-gray tiny">{{ $product->exists ? 'Editing #'.$product->id : 'Draft' }}</span>
                    </div>
                    <div class="form-grid">
                        <div class="field full">
                            <label for="name">Product name</label>
                            <input @class(['input', 'is-invalid' => $errors->has('name')]) id="name" type="text" name="name" value="{{ old('name', $product->name) }}" maxlength="160" placeholder="e.g. Handwoven cotton tote" required autofocus>
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="slug">Slug</label>
                            <input @class(['input mono', 'is-invalid' => $errors->has('slug')]) id="slug" type="text" name="slug" value="{{ old('slug', $product->slug) }}" maxlength="180" placeholder="auto-generated">
                            <div class="field-help">
                                <span id="slug-preview">{{ filled(old('slug', $product->slug)) ? 'Slug: '.old('slug', $product->slug) : 'Generated from the name on save' }}</span>
                            </div>
                            @error('slug')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="sku">SKU</label>
                            <input @class(['input mono', 'is-invalid' => $errors->has('sku')]) id="sku" type="text" name="sku" value="{{ old('sku', $product->sku) }}" maxlength="80" placeholder="Optional internal code">
                            @error('sku')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label>Product type</label>
                            <div class="type-picker" role="radiogroup" aria-label="Product type">
                                @foreach ($typeOptions as $value => $option)
                                    <label class="type-option {{ $productType === $value ? 'is-selected' : '' }}">
                                        <input type="radio" name="product_type" value="{{ $value }}" @checked($productType === $value)>
                                        <span class="type-option-icon">{!! $option['icon'] !!}</span>
                                        <span class="type-option-text">
                                            <strong>{{ $option['label'] }}</strong>
                                            <small>{{ $option['hint'] }}</small>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @error('product_type')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="shop_category_id">Category</label>
                            <select @class(['select', 'is-invalid' => $errors->has('shop_category_id')]) id="shop_category_id" name="shop_category_id" style="width: 100%;min-height: 42px;">
                                <option value="">Uncategorised</option>
                                @foreach ($categories as $category)
                                    <option value="{{ $category->id }}" @selected((int) old('shop_category_id', $product->shop_category_id) === $category->id)>{{ $category->name }}</option>
                                @endforeach
                            </select>
                            @error('shop_category_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="item_id">Master item</label>
                            <select @class(['select', 'is-invalid' => $errors->has('item_id')]) id="item_id" name="item_id" style="width: 100%;min-height: 42px;">
                                <option value="">Not linked</option>
                                @foreach ($masterItems as $masterItem)
                                    <option value="{{ $masterItem->id }}"
                                        data-name="{{ $masterItem->name }}"
                                        @selected((int) old('item_id', $product->item_id) === $masterItem->id)>
                                        {{ $masterItem->category?->name }} — {{ $masterItem->name }}@if ($masterItem->name_myanmar !== '') ({{ $masterItem->name_myanmar }})@endif
                                    </option>
                                @endforeach
                            </select>
                            <div class="field-help">Link to the central item catalog (entered once under Market Prices → Items) so prices, shop offers and trade listings share one item.</div>
                            @error('item_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="vendor_id">Seller</label>
                            <select @class(['select', 'is-invalid' => $errors->has('vendor_id')]) id="vendor_id" name="vendor_id" style="width: 100%;min-height: 42px;">
                                <option value="">Platform (no seller)</option>
                                @foreach ($vendors as $vendor)
                                    <option value="{{ $vendor->id }}" @selected((int) old('vendor_id', $product->vendor_id) === $vendor->id)>{{ $vendor->name }}@if ($vendor->status !== \App\Modules\Shop\Models\Vendor::STATUS_ACTIVE) ({{ $vendor->status }})@endif</option>
                                @endforeach
                            </select>
                            <div class="field-help">Sellers settle payouts for their own listings.</div>
                            @error('vendor_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="ebook" @if ($productType !== 'ebook') hidden @endif>
                            <label for="publisher_id">Publisher</label>
                            <select @class(['select', 'is-invalid' => $errors->has('publisher_id')]) id="publisher_id" name="publisher_id" style="width: 100%;min-height: 42px;">
                                <option value="">No publisher</option>
                                @foreach ($publishers as $publisher)
                                    <option value="{{ $publisher->id }}" @selected((int) old('publisher_id', $product->publisher_id) === $publisher->id)>{{ $publisher->name }}@if ($publisher->status !== \App\Modules\Shop\Models\Publisher::STATUS_ACTIVE) ({{ $publisher->status }})@endif</option>
                                @endforeach
                            </select>
                            <div class="field-help">Shown on the eBook. Manage the directory under Shop → Publishers.</div>
                            @error('publisher_id')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Pricing &amp; stock</h2>
                        <span class="badge is-blue tiny">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="price">Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input @class(['input', 'is-invalid' => $errors->has('price')]) id="price" type="number" name="price" value="{{ old('price', $product->price) }}" min="0" step="1" required>
                            @error('price')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="sale_price">Sale price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input @class(['input', 'is-invalid' => $errors->has('sale_price')]) id="sale_price" type="number" name="sale_price" value="{{ old('sale_price', $product->sale_price) }}" min="0" step="1" placeholder="No sale">
                            <div class="field-help">Must be lower than the regular price.</div>
                            @error('sale_price')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="sale_ends_at">Sale ends</label>
                            <input @class(['input', 'is-invalid' => $errors->has('sale_ends_at')]) id="sale_ends_at" type="datetime-local" name="sale_ends_at" value="{{ old('sale_ends_at', $product->sale_ends_at?->format('Y-m-d\TH:i')) }}">
                            <div class="field-help">Leave blank for an open-ended sale.</div>
                            @error('sale_ends_at')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="physical" @if ($isDigital) hidden @endif>
                            <label for="stock_quantity">Stock quantity</label>
                            <input @class(['input', 'is-invalid' => $errors->has('stock_quantity')]) id="stock_quantity" type="number" name="stock_quantity" value="{{ old('stock_quantity', $product->stock_quantity ?? 0) }}" min="0" step="1">
                            <div class="field-help">Units available to ship. 0 marks the product as out of stock.</div>
                            @error('stock_quantity')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full" data-when="digital" @if (! $isDigital) hidden @endif>
                            <div class="field-help">Digital products are always in stock — buyers get access as soon as the order is paid.</div>
                        </div>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Details</h2>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="brand">Brand</label>
                            <input @class(['input', 'is-invalid' => $errors->has('brand')]) id="brand" type="text" name="brand" value="{{ old('brand', $product->brand) }}" maxlength="120" placeholder="Optional">
                            @error('brand')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="physical" @if ($isDigital) hidden @endif>
                            <label for="condition">Condition</label>
                            <select @class(['select', 'is-invalid' => $errors->has('condition')]) id="condition" name="condition" style="width: 100%;min-height: 42px;">
                                @foreach (['new' => 'New', 'used' => 'Used', 'refurbished' => 'Refurbished'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('condition', $product->condition ?? 'new') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('condition')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="tags">Tags</label>
                            <input @class(['input', 'is-invalid' => $errors->has('tags')]) id="tags" type="text" name="tags" value="{{ $tagsValue }}" maxlength="500" placeholder="handmade, cotton, tote">
                            <div class="field-help">Comma separated. Up to 20 tags, used for search and related products.</div>
                            @error('tags')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="description">Description</label>
                            <textarea @class(['input', 'is-invalid' => $errors->has('description')]) id="description" name="description" rows="6" maxlength="5000" placeholder="What the buyer should know">{{ old('description', $product->description) }}</textarea>
                            <div class="field-help"><span id="description-count">0</span> / 5000 characters</div>
                            @error('description')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="physical" @if ($isDigital) hidden @endif>
                            <label for="warranty_info">Warranty</label>
                            <input @class(['input', 'is-invalid' => $errors->has('warranty_info')]) id="warranty_info" type="text" name="warranty_info" value="{{ old('warranty_info', $product->warranty_info) }}" maxlength="255" placeholder="e.g. 6 months manufacturer warranty">
                            @error('warranty_info')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="physical" @if ($isDigital) hidden @endif>
                            <label for="return_policy">Return policy</label>
                            <input @class(['input', 'is-invalid' => $errors->has('return_policy')]) id="return_policy" type="text" name="return_policy" value="{{ old('return_policy', $product->return_policy) }}" maxlength="500" placeholder="e.g. 7 days for damaged items">
                            @error('return_policy')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="panel" data-when="physical" @if ($isDigital) hidden @endif>
                    <div class="panel-head">
                        <h2 class="panel-title">Shipping</h2>
                        <span class="badge is-gray tiny">Optional</span>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="weight_grams">Weight (grams)</label>
                            <input @class(['input', 'is-invalid' => $errors->has('weight_grams')]) id="weight_grams" type="number" name="weight_grams" value="{{ old('weight_grams', $product->weight_grams) }}" min="0" step="1">
                            @error('weight_grams')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="width_cm">Width (cm)</label>
                            <input @class(['input', 'is-invalid' => $errors->has('width_cm')]) id="width_cm" type="number" name="width_cm" value="{{ old('width_cm', $product->width_cm) }}" min="0" step="1">
                            @error('width_cm')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="height_cm">Height (cm)</label>
                            <input @class(['input', 'is-invalid' => $errors->has('height_cm')]) id="height_cm" type="number" name="height_cm" value="{{ old('height_cm', $product->height_cm) }}" min="0" step="1">
                            @error('height_cm')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="length_cm">Length (cm)</label>
                            <input @class(['input', 'is-invalid' => $errors->has('length_cm')]) id="length_cm" type="number" name="length_cm" value="{{ old('length_cm', $product->length_cm) }}" min="0" step="1">
                            @error('length_cm')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="panel" data-when="digital" @if (! $isDigital) hidden @endif>
                    <div class="panel-head">
                        <h2 class="panel-title">Digital delivery</h2>
                        <span class="badge is-violet tiny">Instant access</span>
                    </div>
                    <div class="form-grid">
                        <div class="field full">
                            <label for="digital_file">Upload file</label>
                            <input @class(['input', 'is-invalid' => $errors->has('digital_file')]) id="digital_file" type="file" name="digital_file" accept=".mp3,.pdf,.epub">
                            <div class="field-help" id="digital-help" data-max="{{ $digitalMaxMb }}">MP3 for music, PDF or EPUB for eBooks. Max {{ $digitalMaxMb }} MB.</div>
                            @if ($product->exists && $product->hasDigitalFile())
                                <div class="field-help">
                                    Current file: <strong>{{ $product->digital_file_name }}</strong>
                                    @if ($product->digital_size)
                                        · {{ number_format($product->digital_size / 1048576, 1) }} MB
                                    @endif
                                    — uploading a new file replaces it.
                                </div>
                            @endif
                            @error('digital_file')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-when="music" @if ($productType !== 'music') hidden @endif>
                            <label for="duration_seconds">Track length (seconds)</label>
                            <input @class(['input', 'is-invalid' => $errors->has('duration_seconds')]) id="duration_seconds" type="number" name="duration_seconds" value="{{ old('duration_seconds', $product->duration_seconds) }}" min="0" max="86400" step="1" placeholder="e.g. 215">
                            <div class="field-help">Shown to buyers as the track duration.</div>
                            @error('duration_seconds')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="panel" data-when="ebook" @if ($productType !== 'ebook') hidden @endif>
                    <div class="panel-head">
                        <h2 class="panel-title">Credits &amp; royalties</h2>
                        <span class="badge is-violet tiny">Paid from seller earnings</span>
                    </div>
                    <div class="panel-body">
                        <p class="field-help" style="margin-top:0;">
                            Each share is paid straight to the creator's Atutu wallet when an order is paid.
                            Shares come out of the seller's earnings after the platform commission, so the total cannot exceed 100%.
                            The eBook must be linked to a seller for royalties to run.
                        </p>

                        <div id="credit-rows">
                            @foreach ($creditRows as $index => $row)
                                <div class="credit-row" data-credit-row style="border:1px solid #e5e7eb;border-radius:12px;padding:12px;margin-bottom:12px;">
                                    <div class="form-grid">
                                        <div class="field">
                                            <label>Role</label>
                                            <select class="select" name="credits[{{ $index }}][role]" style="width: 100%;min-height: 42px;">
                                                @foreach ($royaltyRoles as $value => $label)
                                                    <option value="{{ $value }}" @selected(($row['role'] ?? 'author') === $value)>{{ $label }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="field">
                                            <label>Share %</label>
                                            <input class="input" type="number" name="credits[{{ $index }}][share_percent]" value="{{ $row['share_percent'] ?? '' }}" min="0" max="100" step="0.01" placeholder="e.g. 10" data-credit-share>
                                        </div>
                                        <div class="field">
                                            <label>Atutu phone</label>
                                            <input class="input" type="text" name="credits[{{ $index }}][user_phone]" value="{{ $row['user_phone'] ?? '' }}" maxlength="20" placeholder="09xxxxxxxxx">
                                            <div class="field-help">Wallet that receives this share.</div>
                                        </div>
                                        <div class="field">
                                            <label>Publisher</label>
                                            <select class="select" name="credits[{{ $index }}][publisher_id]" style="width: 100%;min-height: 42px;">
                                                <option value="">None</option>
                                                @foreach ($publishers as $publisher)
                                                    <option value="{{ $publisher->id }}" @selected((int) ($row['publisher_id'] ?? 0) === $publisher->id)>{{ $publisher->name }}</option>
                                                @endforeach
                                            </select>
                                            <div class="field-help">Pays the publisher's linked account.</div>
                                        </div>
                                        <div class="field full">
                                            <label>Display name</label>
                                            <input class="input" type="text" name="credits[{{ $index }}][name]" value="{{ $row['name'] ?? '' }}" maxlength="160" placeholder="Shown on the eBook, e.g. Ma Thida">
                                        </div>
                                    </div>
                                    <button type="button" class="btn btn-muted" data-credit-remove>Remove</button>
                                </div>
                            @endforeach
                        </div>

                        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                            <button type="button" class="btn btn-muted" id="credit-add">Add creator</button>
                            <span class="field-help" id="credit-total" style="margin:0;"></span>
                        </div>
                        @foreach ($errors->getBag('default')->messages() as $key => $messages)
                            @if (str_starts_with($key, 'credits'))
                                @foreach ($messages as $message)
                                    <p class="field-error">{{ $message }}</p>
                                @endforeach
                            @endif
                        @endforeach
                    </div>
                </section>

                <template id="credit-row-template">
                    <div class="credit-row" data-credit-row style="border:1px solid #e5e7eb;border-radius:12px;padding:12px;margin-bottom:12px;">
                        <div class="form-grid">
                            <div class="field">
                                <label>Role</label>
                                <select class="select" name="credits[__INDEX__][role]" style="width: 100%;min-height: 42px;">
                                    @foreach ($royaltyRoles as $value => $label)
                                        <option value="{{ $value }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label>Share %</label>
                                <input class="input" type="number" name="credits[__INDEX__][share_percent]" min="0" max="100" step="0.01" placeholder="e.g. 10" data-credit-share>
                            </div>
                            <div class="field">
                                <label>Atutu phone</label>
                                <input class="input" type="text" name="credits[__INDEX__][user_phone]" maxlength="20" placeholder="09xxxxxxxxx">
                                <div class="field-help">Wallet that receives this share.</div>
                            </div>
                            <div class="field">
                                <label>Publisher</label>
                                <select class="select" name="credits[__INDEX__][publisher_id]" style="width: 100%;min-height: 42px;">
                                    <option value="">None</option>
                                    @foreach ($publishers as $publisher)
                                        <option value="{{ $publisher->id }}">{{ $publisher->name }}</option>
                                    @endforeach
                                </select>
                                <div class="field-help">Pays the publisher's linked account.</div>
                            </div>
                            <div class="field full">
                                <label>Display name</label>
                                <input class="input" type="text" name="credits[__INDEX__][name]" maxlength="160" placeholder="Shown on the eBook, e.g. Ma Thida">
                            </div>
                        </div>
                        <button type="button" class="btn btn-muted" data-credit-remove>Remove</button>
                    </div>
                </template>

                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Media</h2>
                    </div>
                    <div class="form-grid">
                        <div class="field full">
                            <label for="image_url">Image URL</label>
                            <input @class(['input', 'is-invalid' => $errors->has('image_url')]) id="image_url" type="url" name="image_url" value="{{ old('image_url', $product->image_url) }}" maxlength="500" placeholder="https://…/photo.jpg">
                            <div class="field-help">Square images (1:1) look best in the app and the storefront.</div>
                            @error('image_url')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field full">
                            <label for="image">Upload image</label>
                            <input @class(['input', 'is-invalid' => $errors->has('image')]) id="image" type="file" name="image" accept=".jpg,.jpeg,.png,.webp">
                            <div class="field-help">JPG, PNG or WebP up to {{ $imageMaxMb }} MB. An upload wins over the URL above and replaces the stored photo.</div>
                            @error('image')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field full" id="image-inline-wrap" @if (! old('image_url', $product->image_url)) hidden @endif>
                            <img class="product-inline-image" id="image-inline" src="{{ old('image_url', $product->image_url) }}" alt="Product image preview">
                        </div>
                    </div>
                </section>
            </div>

            <aside class="product-editor-side">
                <section class="panel preview-panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Customer preview</h2>
                        <span class="badge {{ old('is_active', $product->is_active ?? true) ? 'is-green' : 'is-gray' }} tiny" id="preview-status">{{ old('is_active', $product->is_active ?? true) ? 'Live' : 'Hidden' }}</span>
                    </div>
                    <div class="preview-media">
                        <img id="preview-image" src="{{ old('image_url', $product->image_url) }}" alt="" @if (! old('image_url', $product->image_url)) hidden @endif>
                        <span class="preview-placeholder" id="preview-placeholder" @if (old('image_url', $product->image_url)) hidden @endif>
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>
                        </span>
                        <span class="preview-type" id="preview-type">{{ $typeOptions[$productType]['label'] }}</span>
                    </div>
                    <div class="preview-body">
                        <span class="preview-meta-line" id="preview-category">{{ $categories->firstWhere('id', (int) old('shop_category_id', $product->shop_category_id))?->name ?? 'Uncategorised' }}</span>
                        <h3 class="preview-name" id="preview-name">{{ old('name', $product->name) ?: 'Untitled product' }}</h3>
                        <p class="preview-seller" id="preview-seller">{{ $vendors->firstWhere('id', (int) old('vendor_id', $product->vendor_id))?->name ?? 'Platform product' }}</p>
                        <div class="preview-price" id="preview-price">—</div>
                        <p class="preview-stock" id="preview-stock"></p>
                    </div>
                </section>

                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Visibility</h2>
                    </div>
                    <div class="panel-body">
                        <label class="switch-row" for="is_active">
                            <span class="switch">
                                <input type="hidden" name="is_active" value="0">
                                <input id="is_active" type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $product->is_active ?? true))>
                                <span class="switch-track" aria-hidden="true"></span>
                            </span>
                            <span class="switch-text">
                                <strong>Visible in the shop</strong>
                                <small>Hidden products stay in the catalog but cannot be bought.</small>
                            </span>
                        </label>
                    </div>
                </section>
            </aside>
        </div>

        <div class="product-actions">
            <span class="product-actions-hint" id="dirty-hint" hidden>Unsaved changes</span>
            <a class="btn btn-muted" id="cancel-link" href="{{ route('admin.shop.products.index') }}">Cancel</a>
            <button class="btn btn-primary" type="submit">{{ $product->exists ? 'Save changes' : 'Create product' }}</button>
        </div>
    </form>

    <script>
        (function () {
            const form = document.getElementById('product-form');
            if (!form) return;

            const currency = form.dataset.currency || 'MMK';
            const typeInputs = Array.from(form.querySelectorAll('input[name="product_type"]'));
            const nameInput = form.querySelector('#name');
            const slugInput = form.querySelector('#slug');
            const slugPreview = form.querySelector('#slug-preview');
            const priceInput = form.querySelector('#price');
            const saleInput = form.querySelector('#sale_price');
            const stockInput = form.querySelector('#stock_quantity');
            const categorySelect = form.querySelector('#shop_category_id');
            const vendorSelect = form.querySelector('#vendor_id');
            const itemSelect = form.querySelector('#item_id');

            if (itemSelect) {
                itemSelect.addEventListener('change', () => {
                    const selected = itemSelect.selectedOptions[0];
                    if (selected && selected.dataset.name && nameInput && nameInput.value.trim() === '') {
                        nameInput.value = selected.dataset.name;
                        nameInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                });
            }
            const imageInput = form.querySelector('#image_url');
            const imageFile = form.querySelector('#image');
            const activeInput = form.querySelector('#is_active');
            const descriptionInput = form.querySelector('#description');
            const descriptionCount = form.querySelector('#description-count');
            const digitalFile = form.querySelector('#digital_file');
            const digitalHelp = form.querySelector('#digital-help');
            const dirtyHint = form.querySelector('#dirty-hint');
            const creditRowsEl = form.querySelector('#credit-rows');
            const creditTemplate = form.querySelector('#credit-row-template');
            const creditAdd = form.querySelector('#credit-add');
            const creditTotal = form.querySelector('#credit-total');
            let creditCounter = creditRowsEl ? creditRowsEl.querySelectorAll('[data-credit-row]').length : 0;

            const preview = {
                image: form.querySelector('#preview-image'),
                placeholder: form.querySelector('#preview-placeholder'),
                type: form.querySelector('#preview-type'),
                name: form.querySelector('#preview-name'),
                category: form.querySelector('#preview-category'),
                seller: form.querySelector('#preview-seller'),
                price: form.querySelector('#preview-price'),
                stock: form.querySelector('#preview-stock'),
                status: form.querySelector('#preview-status'),
                inline: form.querySelector('#image-inline'),
                inlineWrap: form.querySelector('#image-inline-wrap'),
            };

            const formatMoney = (value) => {
                if (value === '' || value === null || Number.isNaN(Number(value))) return null;
                return new Intl.NumberFormat('en-US').format(Number(value)) + ' ' + currency;
            };

            const slugify = (value) => value
                .toLowerCase()
                .normalize('NFKD')
                .replace(/[\u0300-\u036f]/g, '')
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '')
                .slice(0, 180);

            const currentType = () => (typeInputs.find((input) => input.checked) || {}).value || 'physical';

            const updateSlug = () => {
                const value = slugInput.value.trim();
                slugPreview.textContent = value === '' ? 'Generated from the name on save' : 'Slug: ' + value;
            };

            let imageObjectUrl = null;

            const setImage = (src) => {
                [preview.image, preview.inline].forEach((img) => {
                    if (!img) return;
                    if (!src) {
                        img.hidden = true;
                        img.removeAttribute('src');
                    } else {
                        img.src = src;
                        img.hidden = false;
                    }
                });
                if (preview.inlineWrap) preview.inlineWrap.hidden = !src;
                if (preview.placeholder) preview.placeholder.hidden = Boolean(src);
            };

            const updateImage = () => {
                const file = imageFile && imageFile.files[0];
                if (file) {
                    if (imageObjectUrl) URL.revokeObjectURL(imageObjectUrl);
                    imageObjectUrl = URL.createObjectURL(file);
                    setImage(imageObjectUrl);
                    return;
                }
                if (imageObjectUrl) {
                    URL.revokeObjectURL(imageObjectUrl);
                    imageObjectUrl = null;
                }
                setImage(imageInput.value.trim());
            };

            const updatePreview = () => {
                const price = formatMoney(priceInput.value);
                const sale = formatMoney(saleInput.value);
                const onSale = sale !== null && price !== null && Number(saleInput.value) < Number(priceInput.value);

                preview.price.textContent = '';
                if (onSale) {
                    const saleEl = document.createElement('strong');
                    saleEl.textContent = sale;
                    const wasEl = document.createElement('s');
                    wasEl.textContent = price;
                    preview.price.append(saleEl, document.createTextNode(' '), wasEl);
                } else if (price !== null) {
                    const priceEl = document.createElement('strong');
                    priceEl.textContent = price;
                    preview.price.append(priceEl);
                } else {
                    preview.price.textContent = '—';
                }

                const name = nameInput.value.trim();
                preview.name.textContent = name === '' ? 'Untitled product' : name;
                preview.category.textContent = categorySelect.value === ''
                    ? 'Uncategorised'
                    : categorySelect.options[categorySelect.selectedIndex].textContent.trim();
                preview.seller.textContent = vendorSelect.value === ''
                    ? 'Platform product'
                    : vendorSelect.options[vendorSelect.selectedIndex].textContent.trim();

                if (currentType() !== 'physical') {
                    preview.stock.textContent = 'Digital download · always available';
                } else {
                    const stock = stockInput.value === '' ? 0 : Number(stockInput.value);
                    preview.stock.textContent = stock > 0 ? stock.toLocaleString('en-US') + ' in stock' : 'Out of stock';
                }

                preview.status.textContent = activeInput.checked ? 'Live' : 'Hidden';
                preview.status.className = 'badge tiny ' + (activeInput.checked ? 'is-green' : 'is-gray');
            };

            const updateCreditTotal = () => {
                const total = Array.from(form.querySelectorAll('[data-credit-share]')).reduce((sum, input) => {
                    const value = Number(input.value);
                    return sum + (Number.isFinite(value) ? value : 0);
                }, 0);
                if (!creditTotal) return;
                const seller = Math.max(0, 100 - total);
                creditTotal.textContent = 'Creators ' + (Math.round(total * 100) / 100)
                    + '% · Seller keeps ' + (Math.round(seller * 100) / 100)
                    + '%' + (total > 100 ? ' — shares cannot exceed 100%.' : '');
                creditTotal.style.color = total > 100 ? '#b91c1c' : '';
            };

            if (creditAdd && creditTemplate && creditRowsEl) {
                creditAdd.addEventListener('click', () => {
                    creditRowsEl.insertAdjacentHTML(
                        'beforeend',
                        creditTemplate.innerHTML.replaceAll('__INDEX__', String(creditCounter++)),
                    );
                    updateCreditTotal();
                });

                creditRowsEl.addEventListener('click', (event) => {
                    const remove = event.target.closest('[data-credit-remove]');
                    if (!remove) return;
                    const row = remove.closest('[data-credit-row]');
                    if (row) row.remove();
                    updateCreditTotal();
                });

                creditRowsEl.addEventListener('input', updateCreditTotal);
                creditRowsEl.addEventListener('change', updateCreditTotal);
                updateCreditTotal();
            }

            const applyType = () => {
                const type = currentType();
                const digital = type !== 'physical';
                const allowed = digital
                    ? ['digital'].concat(type === 'music' ? ['music'] : [], type === 'ebook' ? ['ebook'] : [])
                    : ['physical'];

                form.querySelectorAll('[data-when]').forEach((el) => {
                    el.hidden = !el.dataset.when.split(' ').some((token) => allowed.includes(token));
                });

                typeInputs.forEach((input) => {
                    input.closest('.type-option').classList.toggle('is-selected', input.checked);
                });

                preview.type.textContent = type === 'music' ? 'Music' : (type === 'ebook' ? 'eBook' : 'Physical');

                if (digitalFile) {
                    digitalFile.accept = type === 'music' ? '.mp3' : (type === 'ebook' ? '.pdf,.epub' : '');
                    if (!digital && digitalFile.value !== '') digitalFile.value = '';
                }
                if (digitalHelp && digital) {
                    const max = digitalHelp.dataset.max;
                    digitalHelp.textContent = type === 'music'
                        ? 'MP3 file. Max ' + max + ' MB.'
                        : 'PDF or EPUB file. Max ' + max + ' MB.';
                }

                updatePreview();
            };

            typeInputs.forEach((input) => input.addEventListener('change', applyType));

            let slugTouched = slugInput.value.trim() !== '';
            nameInput.addEventListener('input', () => {
                if (!slugTouched) slugInput.value = slugify(nameInput.value);
                updateSlug();
                updatePreview();
            });
            slugInput.addEventListener('input', () => {
                slugTouched = slugInput.value.trim() !== '';
                updateSlug();
            });

            [priceInput, saleInput, stockInput, categorySelect, vendorSelect, activeInput].forEach((el) => {
                el.addEventListener('input', updatePreview);
                el.addEventListener('change', updatePreview);
            });

            imageInput.addEventListener('input', updateImage);
            imageFile.addEventListener('change', updateImage);
            preview.image.addEventListener('error', () => {
                preview.image.hidden = true;
                if (preview.placeholder) preview.placeholder.hidden = false;
            });
            preview.inline.addEventListener('error', () => {
                preview.inline.hidden = true;
                preview.inlineWrap.hidden = true;
            });

            const countDescription = () => {
                if (descriptionCount) descriptionCount.textContent = descriptionInput.value.length.toLocaleString('en-US');
            };
            descriptionInput.addEventListener('input', countDescription);

            let dirty = false;
            const markDirty = (event) => {
                if (event.target.closest('.product-actions')) return;
                dirty = true;
                if (dirtyHint) dirtyHint.hidden = false;
            };
            form.addEventListener('input', markDirty);
            form.addEventListener('change', markDirty);
            form.addEventListener('submit', () => { dirty = false; });
            window.addEventListener('beforeunload', (event) => {
                if (!dirty) return;
                event.preventDefault();
                event.returnValue = '';
            });

            form.querySelector('#cancel-link').addEventListener('click', (event) => {
                if (dirty && !window.confirm('Discard unsaved changes?')) event.preventDefault();
            });

            applyType();
            updateSlug();
            updateImage();
            updatePreview();
            countDescription();
        })();
    </script>
@endsection
