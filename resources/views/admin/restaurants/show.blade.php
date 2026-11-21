@extends('admin.layouts.app')

@section('title', $vendor->name)
@section('heading', 'Restaurants')
@section('subheading', $vendor->name.' · Restaurant oversight')

@section('content')
    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Storefront</h2>
                <div style="display: flex; gap: 8px; align-items: center;">
                    <a class="btn btn-sm" href="{{ route('admin.restaurants.edit', $vendor) }}">Edit profile</a>
                    <a class="btn btn-sm" href="{{ route('restaurants.public', $vendor->slug) }}" target="_blank" rel="noopener">Public page</a>
                    <span class="badge {{ $vendor->accepts_orders ? 'is-green' : 'is-amber' }}">
                        {{ $vendor->accepts_orders ? 'Accepting orders' : 'Paused' }}
                    </span>
                </div>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label>Seller</label>
                        <div class="cell-main">{{ $vendor->name }}</div>
                        <div class="cell-sub mono">{{ $vendor->slug }} · #{{ $vendor->id }}</div>
                    </div>
                    <div class="field">
                        <label>Account mode</label>
                        <div class="cell-main">{{ ucfirst($vendor->vendor_type ?? 'shop') }}</div>
                        <form method="POST" action="{{ route('admin.restaurants.type', $vendor) }}" style="margin-top: 8px;">
                            @csrf
                            <button class="btn btn-sm" type="submit">
                                Switch to {{ $vendor->isRestaurant() ? 'shop' : 'restaurant' }}
                            </button>
                        </form>
                    </div>
                    <div class="field">
                        <label>Commission</label>
                        <div class="cell-main">{{ $vendor->effectiveCommissionRate() }}%</div>
                    </div>
                    <div class="field">
                        <label>Status</label>
                        <div class="cell-main">{{ ucfirst($vendor->status) }}</div>
                    </div>
                </div>

                @if ($vendor->businesses->isNotEmpty())
                    <div class="field" style="margin-top: 14px;">
                        <label>Linked restaurant listing</label>
                        @foreach ($vendor->businesses as $business)
                            <div class="cell-main">{{ $business->name }}</div>
                            <div class="cell-sub">{{ $business->address }} · {{ $business->todayHours() ?? 'Hours not set' }}</div>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Kitchen settings</h2>
            </div>
            <form method="POST" action="{{ route('admin.restaurants.settings', $vendor) }}">
                @csrf
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="accepts_orders">Accepting orders</label>
                            <input type="hidden" name="accepts_orders" value="0">
                            <input id="accepts_orders" type="checkbox" name="accepts_orders" value="1" @checked(old('accepts_orders', $vendor->accepts_orders))>
                        </div>
                        <div class="field">
                            <label for="preparation_minutes">Preparation (minutes)</label>
                            <input class="input" id="preparation_minutes" type="number" name="preparation_minutes" min="0" max="240" value="{{ old('preparation_minutes', $vendor->preparation_minutes) }}">
                        </div>
                        <div class="field">
                            <label for="min_order_amount">Minimum order ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input class="input" id="min_order_amount" type="number" name="min_order_amount" min="0" max="10000000" value="{{ old('min_order_amount', $vendor->min_order_amount) }}">
                        </div>
                        <div class="field">
                            <label for="vendor_type">Account mode</label>
                            <select class="select" id="vendor_type" name="vendor_type">
                                @foreach (\App\Modules\Shop\Models\Vendor::TYPES as $type)
                                    <option value="{{ $type }}" @selected(old('vendor_type', $vendor->vendor_type) === $type)>{{ ucfirst($type) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field">
                            <label for="pickup_enabled">Pickup</label>
                            <input type="hidden" name="pickup_enabled" value="0">
                            <input id="pickup_enabled" type="checkbox" name="pickup_enabled" value="1" @checked(old('pickup_enabled', $vendor->pickup_enabled))>
                        </div>
                        <div class="field">
                            <label for="delivery_enabled">Delivery</label>
                            <input type="hidden" name="delivery_enabled" value="0">
                            <input id="delivery_enabled" type="checkbox" name="delivery_enabled" value="1" @checked(old('delivery_enabled', $vendor->delivery_enabled))>
                        </div>
                        <div class="field">
                            <label for="shipping_fee">Delivery fee ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input class="input" id="shipping_fee" type="number" name="shipping_fee" min="0" max="1000000" value="{{ old('shipping_fee', $vendor->shipping_fee) }}">
                        </div>
                        <div class="field">
                            <label for="free_shipping_threshold">Free delivery over ({{ \App\Modules\Wallet\Support\Money::label($currency) }})</label>
                            <input class="input" id="free_shipping_threshold" type="number" name="free_shipping_threshold" min="0" max="10000000" value="{{ old('free_shipping_threshold', $vendor->free_shipping_threshold) }}">
                        </div>
                        <div class="field">
                            <label for="delivery_minutes">Delivery estimate (minutes)</label>
                            <input class="input" id="delivery_minutes" type="number" name="delivery_minutes" min="1" max="240" value="{{ old('delivery_minutes', $vendor->delivery_minutes) }}" placeholder="Auto: prep + 15">
                        </div>
                        <div class="field">
                            <label for="cuisines">Cuisines (comma separated)</label>
                            <input class="input" id="cuisines" type="text" name="cuisines" value="{{ old('cuisines', implode(', ', $vendor->cuisineList())) }}" placeholder="Burmese, Thai, Drinks">
                        </div>
                        <div class="field">
                            <label for="is_featured">Featured on home</label>
                            <input type="hidden" name="is_featured" value="0">
                            <input id="is_featured" type="checkbox" name="is_featured" value="1" @checked(old('is_featured', $vendor->is_featured))>
                        </div>
                    </div>
                </div>
                <div class="panel-body" style="padding-top: 0;">
                    <button class="btn btn-primary" type="submit">Save settings</button>
                </div>
            </form>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Menu</h2>
            <span class="badge is-gray">{{ $products->count() }} items</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Category</th>
                        <th class="num">Price</th>
                        <th class="num">Prep</th>
                        <th class="num">Options</th>
                        <th>Availability</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($products as $product)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $product->name }}</div>
                                <div class="cell-sub mono">{{ $product->sku }}</div>
                            </td>
                            <td class="cell-sub">{{ $product->category?->name ?? 'Uncategorised' }}</td>
                            <td class="num">{{ number_format((int) $product->effectivePrice()) }}</td>
                            <td class="num">{{ $product->preparation_minutes === null ? '—' : $product->preparation_minutes.' min' }}</td>
                            <td class="num">
                                <a class="panel-link" href="{{ route('admin.restaurants.products.options', [$vendor, $product]) }}">
                                    {{ $product->option_groups_count ?? 0 }} groups
                                </a>
                            </td>
                            <td>
                                <span class="badge {{ $product->is_active ? 'is-green' : 'is-gray' }}">
                                    {{ $product->is_active ? 'Active' : 'Hidden' }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">This restaurant has not added menu items yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Vouchers</h2>
                <a class="panel-link" href="{{ route('admin.coupons.create', ['vendor_id' => $vendor->id]) }}">New coupon</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Discount</th>
                            <th class="num">Uses</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($coupons as $coupon)
                            <tr>
                                <td>
                                    <div class="cell-main mono">{{ $coupon->code }}</div>
                                    <div class="cell-sub">{{ $coupon->name }}</div>
                                </td>
                                <td class="cell-sub">{{ $coupon->label() }}</td>
                                <td class="num">
                                    {{ number_format((int) $coupon->used_count) }}
                                    <div class="cell-sub">{{ $coupon->usage_limit === null ? 'unlimited' : 'of '.number_format((int) $coupon->usage_limit) }}</div>
                                </td>
                                <td>
                                    <span class="badge {{ $coupon->is_active ? 'is-green' : 'is-gray' }}">
                                        {{ $coupon->is_active ? 'Active' : 'Off' }}
                                    </span>
                                    @if ($coupon->ends_at !== null)
                                        <div class="cell-sub">ends {{ $coupon->ends_at->format('d M') }}</div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No vouchers for this restaurant yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reviews</h2>
                <span class="badge is-gray">{{ $reviews->count() }} latest</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Customer</th>
                            <th class="num">Rating</th>
                            <th>Comment</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reviews as $review)
                            <tr>
                                <td>
                                    <div class="cell-main">{{ $review->user?->displayName() ?? 'Deleted account' }}</div>
                                    <div class="cell-sub">{{ $review->business?->name }} · {{ $review->created_at?->format('d M') }}</div>
                                </td>
                                <td class="num">{{ $review->rating }}★</td>
                                <td class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $review->comment, 90) ?: '—' }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.restaurants.reviews.destroy', [$vendor, $review]) }}" onsubmit="return confirm('Remove this review?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Remove</button>
                                    </form>
                                </td>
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
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent kitchen activity</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th class="num">Items</th>
                        <th class="num">Subtotal</th>
                        <th>Timeline</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($shipments as $shipment)
                        <tr>
                            <td>
                                @if ($shipment->order)
                                    <a class="cell-main" href="{{ route('admin.shop.orders.show', $shipment->order) }}">
                                        {{ $shipment->order->number }}
                                    </a>
                                @else
                                    <span class="cell-sub">Order removed</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $shipment->order?->user?->displayName() ?? 'Guest' }}</td>
                            <td>
                                <span class="badge {{ match ($shipment->status) {
                                    'pending' => 'is-amber',
                                    'accepted', 'preparing' => 'is-violet',
                                    'ready' => 'is-blue',
                                    'completed' => 'is-green',
                                    'rejected', 'cancelled' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($shipment->status) }}</span>
                            </td>
                            <td class="num">{{ $shipment->order?->items?->sum('quantity') ?? 0 }}</td>
                            <td class="num">{{ number_format((int) ($shipment->order?->items?->sum('line_total') ?? 0)) }}</td>
                            <td class="cell-sub">
                                {{ $shipment->accepted_at?->format('H:i') ?? '—' }}
                                · {{ $shipment->ready_at?->format('H:i') ?? '—' }}
                                · {{ $shipment->completed_at?->format('H:i') ?? '—' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No kitchen orders yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
