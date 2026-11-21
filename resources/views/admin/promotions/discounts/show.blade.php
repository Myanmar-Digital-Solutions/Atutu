@extends('admin.layouts.app')

@section('title', $discount->name)
@section('heading', 'Shop')
@section('subheading', $discount->name.' · Automatic discount detail and matched products')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat {{ $discount->is_active ? 'is-green' : 'is-gray' }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ $discount->is_active ? 'Active' : 'Paused' }}</span>
            <span class="stat-hint">{{ $discount->scopeLabel() }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Value</span>
            <span class="stat-value">{{ $discount->label() }}</span>
            <span class="stat-hint">{{ ucfirst($discount->type) }} discount</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Matched products</span>
            <span class="stat-value">{{ number_format($matchedProducts->count()) }}{{ $matchedProducts->count() >= 50 ? '+' : '' }}</span>
            <span class="stat-hint">In current scope</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Priority</span>
            <span class="stat-value">{{ number_format($discount->priority) }}</span>
            <span class="stat-hint">{{ $discount->ends_at ? 'Ends '.$discount->ends_at->format('M j, Y') : 'No end date' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $discount->label() }}
                        <span class="badge {{ $discount->is_active ? 'is-green' : 'is-gray' }}">{{ $discount->is_active ? 'Active' : 'Paused' }}</span>
                        <span class="badge is-violet">{{ $discount->scopeLabel() }}</span>
                    </div>
                    <div class="profile-sub">
                        Priority {{ $discount->priority }}
                        @if ($discount->category) · {{ $discount->category->name }} @endif
                        @if ($discount->product) · {{ $discount->product->name }} @endif
                        @if ($discount->vendor) · {{ $discount->vendor->name }} @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.discounts.index') }}">Back to discounts</a>
                <a class="btn" href="{{ route('admin.discounts.edit', $discount) }}">Edit</a>
                <form method="POST" action="{{ route('admin.discounts.toggle', $discount) }}">
                    @csrf
                    <button class="btn {{ $discount->is_active ? 'btn-danger' : 'btn-primary' }}" type="submit">{{ $discount->is_active ? 'Pause discount' : 'Activate discount' }}</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Type</div>
                <div class="detail-value">{{ ucfirst($discount->type) }}</div>
            </div>
            <div>
                <div class="detail-label">Minimum spend</div>
                <div class="detail-value">{{ number_format($discount->min_subtotal) }}</div>
            </div>
            <div>
                <div class="detail-label">Max discount</div>
                <div class="detail-value">{{ $discount->max_discount ? number_format($discount->max_discount) : 'None' }}</div>
            </div>
            <div>
                <div class="detail-label">Starts</div>
                <div class="detail-value">{{ $discount->starts_at?->format('M j, Y H:i') ?? 'Immediately' }}</div>
            </div>
            <div>
                <div class="detail-label">Ends</div>
                <div class="detail-value">{{ $discount->ends_at?->format('M j, Y H:i') ?? 'No end' }}</div>
            </div>
            <div>
                <div class="detail-label">Matched products</div>
                <div class="detail-value">{{ number_format($matchedProducts->count()) }}{{ $matchedProducts->count() >= 50 ? '+' : '' }}</div>
            </div>
        </div>

        @if ($discount->description)
            <div style="padding: 0 22px 20px;">
                <div class="detail-label">Description</div>
                <div class="cell-sub" style="margin-top: 4px;">{{ $discount->description }}</div>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Products in scope</h2>
            <span class="badge is-gray">{{ number_format($matchedProducts->count()) }} shown</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Seller</th>
                        <th>Category</th>
                        <th class="num">Price</th>
                        <th class="num">After discount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($matchedProducts as $product)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.shop.products.show', $product) }}">{{ $product->name }}</a></div>
                                <div class="cell-sub mono">{{ $product->sku ?: $product->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $product->vendor?->name ?? 'Platform' }}</td>
                            <td class="cell-sub">{{ $product->category?->name ?? 'Uncategorised' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($product->price, $product->currency) }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format(max(0, $product->price - $discount->discountFor((int) $product->price)), $product->currency) }}</td>
                            <td>
                                @if (! $product->is_active)
                                    <span class="badge is-gray">Hidden</span>
                                @elseif ($product->inStock())
                                    <span class="badge is-green">Live</span>
                                @else
                                    <span class="badge is-amber">Out of stock</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No products match this discount scope yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
