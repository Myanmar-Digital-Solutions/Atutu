@extends('admin.layouts.app')

@section('title', $product->name)
@section('heading', 'Shop')
@section('subheading', $product->name.' · Product detail, storefront health and sales')

@section('content')
    @include('admin.shop.partials.tabs')

    @php
        $units = (int) ($sales->units ?? 0);
        $gross = (int) ($sales->gross ?? 0);
        $earnings = (int) ($sales->earnings ?? 0);
        $avgRating = $product->reviews->isNotEmpty() ? round((float) $product->reviews->avg('rating'), 1) : null;
        $currency = $product->currency ?: config('atutu.shop.currency', 'MMK');
        $unitsTotal = (int) collect($unitsSeries)->sum('value');
        $revenueTotal = (int) collect($revenueSeries)->sum('value');
        $stockBadge = match (true) {
            $product->stock_quantity <= 0 => ['Out of stock', 'is-red'],
            $product->stock_quantity <= 5 => ['Low stock', 'is-amber'],
            default => ['Healthy', 'is-green'],
        };
    @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                @if ($product->image_url)
                    <img class="thumb-lg" src="{{ $product->image_url }}" alt="" style="width: 76px; height: 76px; object-fit: cover; flex: 0 0 76px;">
                @else
                    <span class="thumb-lg" style="width: 76px; height: 76px; flex: 0 0 76px; display: grid; place-items: center; font-size: 26px; font-weight: 700; color: #64748b;">{{ mb_strtoupper(mb_substr($product->name, 0, 1)) }}</span>
                @endif
                <div>
                    <div class="profile-name">
                        {{ $product->name }}
                        <span class="badge {{ $product->is_active ? 'is-green' : 'is-gray' }}">{{ $product->is_active ? 'Live' : 'Hidden' }}</span>
                        <span class="badge {{ $stockBadge[1] }}">{{ $stockBadge[0] }}</span>
                    </div>
                    <div class="profile-sub">
                        {{ \App\Modules\Wallet\Support\Money::format($product->price, $currency) }} · SKU <span class="mono">{{ $product->sku ?: '—' }}</span> · {{ $product->category?->name ?? 'Uncategorised' }}
                    </div>
                    <div class="profile-sub">
                        @if ($product->vendor)
                            Sold by <a href="{{ route('admin.vendors.show', $product->vendor) }}">{{ $product->vendor->name }}</a>
                        @else
                            Sold by the platform
                        @endif
                        · Listed {{ $product->created_at?->format('M j, Y') }}
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn btn-primary" href="{{ route('admin.shop.products.edit', $product) }}">Edit product</a>
                <form method="POST" action="{{ route('admin.shop.products.toggle', $product) }}">
                    @csrf
                    <button class="btn {{ $product->is_active ? 'btn-muted' : 'btn-success' }}" type="submit">
                        {{ $product->is_active ? 'Hide from app' : 'Publish to app' }}
                    </button>
                </form>
                <form method="POST" action="{{ route('admin.shop.products.duplicate', $product) }}">
                    @csrf
                    <button class="btn" type="submit">Duplicate</button>
                </form>
                <form method="POST" action="{{ route('admin.shop.products.destroy', $product) }}" onsubmit="return confirm('Remove this product from the catalog?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>
        @if ($product->description)
            <div class="panel-note" style="white-space: pre-wrap;">{{ $product->description }}</div>
        @endif
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Units sold</span>
            <span class="stat-value">{{ number_format($units) }}</span>
            <span class="stat-hint">All order lines</span>
        </div>
        <div class="stat">
            <span class="stat-label">Orders</span>
            <span class="stat-value">{{ number_format($insights['orders']) }}</span>
            <span class="stat-hint">Distinct orders</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Gross sales</span>
            <span class="stat-value">{{ number_format($gross) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} incl. commission</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Avg order value</span>
            <span class="stat-value">{{ $insights['aov'] !== null ? number_format($insights['aov']) : '—' }}</span>
            <span class="stat-hint">{{ $insights['aov'] !== null ? \App\Modules\Wallet\Support\Money::label($currency).' per order' : 'No sales yet' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Seller earnings</span>
            <span class="stat-value">{{ number_format($earnings) }}</span>
            <span class="stat-hint">Credited to vendor wallet</span>
        </div>
        <div class="stat">
            <span class="stat-label">Stock</span>
            <span class="stat-value">{{ number_format($product->stock_quantity) }}</span>
            <span class="stat-hint">{{ $product->inStock() ? 'Available to buy' : 'Out of stock' }}</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rating</span>
            <span class="stat-value">{{ $avgRating !== null ? $avgRating : '—' }}</span>
            <span class="stat-hint">{{ number_format($product->reviews->count()) }} reviews</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Quick actions</h2>
                <span class="badge is-gray">Changes go live instantly</span>
            </div>
            <div class="panel-body">
                <div class="field-grid">
                    <form method="POST" action="{{ route('admin.shop.products.price', $product) }}">
                        @csrf
                        <div class="field">
                            <label for="quick-price">Price ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input class="input" id="quick-price" type="number" name="price" min="0" max="1000000000" value="{{ $product->price }}" required>
                            <p class="help">Buyers see the new price immediately.</p>
                        </div>
                        <button class="btn btn-primary" type="submit">Save price</button>
                    </form>

                    <form method="POST" action="{{ route('admin.shop.products.stock', $product) }}">
                        @csrf
                        <div class="field">
                            <label for="quick-stock">Stock on hand</label>
                            <input class="input" id="quick-stock" type="number" name="stock_quantity" min="0" max="1000000" value="{{ $product->stock_quantity }}" required>
                            <p class="help">Zero pauses checkout for this product.</p>
                        </div>
                        <button class="btn btn-primary" type="submit">Update stock</button>
                    </form>
                </div>
                @error('price')
                    <p class="help" style="color: #b42318;">{{ $message }}</p>
                @enderror
                @error('stock_quantity')
                    <p class="help" style="color: #b42318;">{{ $message }}</p>
                @enderror
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Stock &amp; margin</h2>
                <span class="badge {{ $stockBadge[1] }}">{{ $stockBadge[0] }}</span>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Days of cover</div>
                        <div class="detail-value">{{ $insights['days_of_cover'] !== null ? number_format($insights['days_of_cover']).' days' : '—' }}</div>
                        <div class="cell-sub">Based on 30-day velocity</div>
                    </div>
                    <div>
                        <div class="detail-label">Units sold · 30 days</div>
                        <div class="detail-value">{{ number_format($insights['units_30d']) }}</div>
                        <div class="cell-sub">{{ number_format($insights['units_30d'] / 30, 1) }} units / day</div>
                    </div>
                    <div>
                        <div class="detail-label">Stock value</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($insights['stock_value'], $currency) }}</div>
                        <div class="cell-sub">Stock × price</div>
                    </div>
                    <div>
                        <div class="detail-label">Commission rate</div>
                        <div class="detail-value">{{ $insights['commission_rate'] }}%</div>
                        <div class="cell-sub">{{ $product->vendor ? 'Seller effective rate' : 'Platform default' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Platform fee / unit</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($insights['commission_per_unit'], $currency) }}</div>
                        <div class="cell-sub">Kept by the platform</div>
                    </div>
                    <div>
                        <div class="detail-label">Seller net / unit</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($insights['net_per_unit'], $currency) }}</div>
                        <div class="cell-sub">Before shipping</div>
                    </div>
                    <div>
                        <div class="detail-label">Last sale</div>
                        <div class="detail-value">{{ $insights['last_sale_at']?->format('M j, Y') ?? 'Never' }}</div>
                        <div class="cell-sub">{{ $insights['last_sale_at']?->diffForHumans() ?? 'No sales recorded' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Low stock alert</div>
                        <div class="detail-value">5 units</div>
                        <div class="cell-sub">{{ $product->stock_quantity <= 5 ? 'Threshold reached' : 'Threshold not reached' }}</div>
                    </div>
                </div>

                @if ($product->stock_quantity <= 5)
                    <div class="notice" style="margin-top: 16px;">
                        Restock soon — {{ number_format($product->stock_quantity) }} units left with 30-day sales of {{ number_format($insights['units_30d']) }}.
                    </div>
                @endif
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Units sold · 14 days</h2>
                <span class="badge is-gray">{{ number_format($unitsTotal) }} units</span>
            </div>
            <div class="panel-body">
                @if ($unitsTotal > 0)
                    @include('admin.partials.chart', ['series' => $unitsSeries, 'label' => 'Units sold'])
                @else
                    <div class="empty">No units sold in the last 14 days.</div>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Revenue · 14 days</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::format($revenueTotal, $currency) }}</span>
            </div>
            <div class="panel-body">
                @if ($revenueTotal > 0)
                    @include('admin.partials.chart', ['series' => $revenueSeries, 'label' => 'Revenue'])
                @else
                    <div class="empty">No revenue in the last 14 days.</div>
                @endif
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Rating breakdown</h2>
                <span class="badge is-gray">{{ number_format($product->reviews->count()) }} reviews</span>
            </div>
            <div class="panel-body">
                @if ($product->reviews->isEmpty())
                    <div class="empty">No reviews yet.</div>
                @else
                    <div class="detail-grid" style="padding: 0 0 16px;">
                        <div>
                            <div class="detail-label">Average rating</div>
                            <div class="detail-value">{{ $avgRating }} / 5</div>
                        </div>
                        <div>
                            <div class="detail-label">Five-star share</div>
                            <div class="detail-value">{{ (int) round($product->reviews->where('rating', 5)->count() / $product->reviews->count() * 100) }}%</div>
                        </div>
                    </div>
                    @include('admin.partials.bar-list', ['items' => $ratingDistribution])
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">More in {{ $product->category?->name ?? 'this category' }}</h2>
                <span class="badge is-gray">{{ number_format($related->count()) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($related as $peer)
                    @php
                        $peerBadge = match (true) {
                            ! $peer->is_active => ['Hidden', 'is-gray'],
                            $peer->stock_quantity <= 0 => ['Out of stock', 'is-red'],
                            $peer->stock_quantity <= 5 => ['Low stock', 'is-amber'],
                            default => ['Live', 'is-green'],
                        };
                    @endphp
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.shop.products.show', $peer) }}">{{ $peer->name }}</a>
                            </div>
                            <div class="cell-sub mono">{{ $peer->sku ?: $peer->slug }} · {{ \App\Modules\Wallet\Support\Money::format($peer->price, $peer->currency) }}</div>
                        </div>
                        <span class="badge {{ $peerBadge[1] }} tiny">{{ $peerBadge[0] }}</span>
                    </div>
                @empty
                    <div class="empty">No other products in this category.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Catalog details</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.products.index') }}">All products</a>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Product ID</div>
                        <div class="detail-value mono">#{{ $product->id }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Slug</div>
                        <div class="detail-value mono">{{ $product->slug }}</div>
                    </div>
                    <div>
                        <div class="detail-label">SKU</div>
                        <div class="detail-value mono">{{ $product->sku ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Category</div>
                        <div class="detail-value">{{ $product->category?->name ?? 'Uncategorised' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Seller</div>
                        <div class="detail-value">
                            @if ($product->vendor)
                                <a href="{{ route('admin.vendors.show', $product->vendor) }}">{{ $product->vendor->name }}</a>
                            @else
                                Platform
                            @endif
                        </div>
                    </div>
                    <div>
                        <div class="detail-label">Currency</div>
                        <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Created</div>
                        <div class="detail-value">{{ $product->created_at?->format('M j, Y H:i') }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Updated</div>
                        <div class="detail-value">{{ $product->updated_at?->diffForHumans() }}</div>
                    </div>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Payout breakdown</h2>
                <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::label($currency) }}</span>
            </div>
            <div class="panel-body">
                @if ($payoutBreakdown === [])
                    <div class="empty">No sales to break down.</div>
                @else
                    @include('admin.partials.bar-list', ['items' => $payoutBreakdown])
                    <p class="help" style="margin-top: 12px;">Gross line value by payout state across every sale of this product.</p>
                @endif
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent sales</h2>
            <span class="badge is-gray">{{ number_format($recentSales->count()) }} lines</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th class="num">Qty</th>
                        <th class="num">Unit price</th>
                        <th class="num">Line total</th>
                        <th class="num">Commission</th>
                        <th class="num">Seller net</th>
                        <th>Payout</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentSales as $line)
                        <tr>
                            <td>
                                @if ($line->order)
                                    <div class="cell-main"><a href="{{ route('admin.shop.orders.show', $line->order) }}">{{ $line->order->number }}</a></div>
                                    <div class="cell-sub">{{ $line->order->status }} · {{ $line->order->payment_status }}</div>
                                @else
                                    <span class="cell-sub">Order removed</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($line->quantity) }}</td>
                            <td class="num">{{ number_format($line->unit_price) }}</td>
                            <td class="num">{{ number_format($line->line_total) }}</td>
                            <td class="num">{{ number_format($line->commission_amount) }}</td>
                            <td class="num">{{ number_format($line->vendor_amount) }}</td>
                            <td>
                                <span class="badge {{ $line->payout_status === 'credited' ? 'is-green' : ($line->payout_status === 'reversed' ? 'is-red' : 'is-amber') }}">
                                    {{ ucfirst($line->payout_status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $line->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">This product has no sales yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Customer reviews</h2>
            <span class="badge is-gray">{{ number_format($product->reviews->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th class="num">Rating</th>
                        <th>Comment</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($product->reviews->sortByDesc('id')->take(20) as $review)
                        <tr>
                            <td>
                                @if ($review->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $review->user) }}">{{ $review->user->displayName() }}</a></div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">{{ str_repeat('★', max(0, min(5, (int) $review->rating))) }}<span class="cell-sub"> {{ $review->rating }}/5</span></td>
                            <td class="cell-sub">{{ $review->comment ?: '—' }}</td>
                            <td class="cell-sub">{{ $review->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No reviews yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <p><a class="btn" href="{{ route('admin.shop.products.index') }}">← Back to catalog</a></p>
@endsection
