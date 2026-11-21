@extends('admin.layouts.app')

@section('title', 'Order '.$order->number)
@section('heading', 'Shop')
@section('subheading', 'Order '.$order->number.' · Placed '.($order->placed_at?->format('M j, Y H:i') ?? $order->created_at?->format('M j, Y H:i')))

@section('content')
    @include('admin.shop.partials.tabs')

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ \App\Modules\Wallet\Support\Money::format($order->total, $order->currency) }}
                        <span class="badge is-gray">{{ ucfirst($order->status) }}</span>
                        <span class="badge {{ $order->payment_status === 'paid' ? 'is-green' : ($order->payment_status === 'refunded' ? 'is-violet' : 'is-amber') }}">
                            {{ ucfirst($order->payment_status) }}
                        </span>
                    </div>
                    <div class="profile-sub">
                        {{ $order->items->sum('quantity') }} items ·
                        <a href="{{ route('admin.users.show', $order->user_id) }}">{{ $order->user?->displayName() ?? 'Deleted member' }}</a>
                        · {{ $order->user?->phone }}
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.shop.orders.index') }}">Back to orders</a>
                <button class="btn" type="button" onclick="window.print()">Print</button>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Subtotal</div>
                <div class="detail-value">{{ number_format($order->subtotal) }}</div>
            </div>
            <div>
                <div class="detail-label">Shipping fee</div>
                <div class="detail-value">{{ number_format($order->shipping_fee) }}</div>
            </div>
            <div>
                <div class="detail-label">Payment method</div>
                <div class="detail-value">{{ $order->paymentMethod?->label() ?? 'Wallet balance' }}</div>
            </div>
            <div>
                <div class="detail-label">Paid at</div>
                <div class="detail-value">{{ $order->paid_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Cancelled at</div>
                <div class="detail-value">{{ $order->cancelled_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>

        @if ($order->note)
            <div style="padding: 0 22px 20px;">
                <div class="detail-label">Customer note</div>
                <div class="cell-sub" style="margin-top: 4px;">{{ $order->note }}</div>
            </div>
        @endif
    </section>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Order total</span>
            <span class="stat-value">{{ number_format($order->total) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($order->currency) }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Discount</span>
            <span class="stat-value">{{ number_format($order->discount_total) }}</span>
            <span class="stat-hint">{{ $order->coupon_code ?: 'No coupon' }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Points used</span>
            <span class="stat-value">{{ number_format($order->points_discount) }}</span>
            <span class="stat-hint">Loyalty value redeemed</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Customer lifetime</span>
            <span class="stat-value">{{ number_format($customerSpent) }}</span>
            <span class="stat-hint">{{ number_format($customerOrders) }} orders</span>
        </div>
        <div class="stat">
            <span class="stat-label">Items</span>
            <span class="stat-value">{{ number_format($order->items->sum('quantity')) }}</span>
            <span class="stat-hint">{{ number_format($order->items->count()) }} order lines</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Shipping</span>
            <span class="stat-value">{{ number_format($order->shipping_fee) }}</span>
            <span class="stat-hint">{{ $order->paymentMethod?->label() ?? 'Wallet balance' }}</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Items</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Seller</th>
                            <th class="num">Qty</th>
                            <th class="num">Unit</th>
                            <th class="num">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($order->items as $item)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        @if ($item->product)
                                            <a href="{{ route('admin.shop.products.show', $item->product) }}">{{ $item->name }}</a>
                                        @else
                                            {{ $item->name }}
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ $item->sku ?: '—' }}</div>
                                </td>
                                <td class="cell-sub">
                                    @if ($item->vendor)
                                        <a href="{{ route('admin.vendors.show', $item->vendor) }}">{{ $item->vendor->name }}</a>
                                    @else
                                        Platform
                                    @endif
                                    @if ($item->vendor_id)
                                        <div class="cell-sub mono">{{ $item->payout_status }} · {{ number_format($item->commission_amount) }} fee</div>
                                    @endif
                                </td>
                                <td class="num">{{ number_format($item->quantity) }}</td>
                                <td class="num">{{ number_format($item->unit_price) }}</td>
                                <td class="num">{{ number_format($item->line_total) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Shipping address</h2>
            </div>
            <div class="panel-body">
                @php($address = $order->shipping_address ?? [])
                <div class="cell-main">{{ data_get($address, 'name', '—') }}</div>
                <div class="cell-sub mono">{{ data_get($address, 'phone', '—') }}</div>
                <div class="cell-sub" style="margin-top: 8px; white-space: pre-wrap;">{{ data_get($address, 'address', '—') }}</div>
                @if (data_get($address, 'city') || data_get($address, 'region'))
                    <div class="cell-sub">{{ trim(data_get($address, 'city').' '.data_get($address, 'region')) }}</div>
                @endif
                @if (data_get($address, 'postal_code'))
                    <div class="cell-sub mono">{{ data_get($address, 'postal_code') }}</div>
                @endif
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Vendor payouts</h2>
                <span class="badge is-gray">{{ number_format($vendorTotals->count()) }} sellers</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Seller</th>
                            <th class="num">Gross</th>
                            <th class="num">Commission</th>
                            <th class="num">Payout</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($vendorTotals as $vendorId => $row)
                            <tr>
                                <td>
                                    @if ($vendorId)
                                        <a href="{{ route('admin.vendors.show', $vendorId) }}">{{ $row['names'] ?: 'Vendor #'.$vendorId }}</a>
                                    @else
                                        <span class="badge is-gray">Platform</span>
                                    @endif
                                </td>
                                <td class="num">{{ number_format($row['gross']) }}</td>
                                <td class="num">{{ number_format($row['commission']) }}</td>
                                <td class="num">{{ number_format($row['payout']) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">No seller lines on this order.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent payments</h2>
                <a class="btn btn-sm" href="{{ route('admin.payments.transactions', ['q' => $order->user?->phone]) }}">All payments</a>
            </div>
            <div class="panel-body flush">
                @forelse ($payments as $payment)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.payments.show', $payment) }}">{{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}</a>
                                <span class="badge {{ $payment->status === 'succeeded' ? 'is-green' : ($payment->status === 'failed' ? 'is-red' : ($payment->status === 'refunded' ? 'is-violet' : 'is-amber')) }} tiny">{{ ucfirst($payment->status) }}</span>
                            </div>
                            <div class="cell-sub">{{ $payment->gateway ?: 'wallet' }} · {{ $payment->description ?: 'No description' }}</div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $payment->created_at?->format('M j, Y') }}</span>
                    </div>
                @empty
                    <div class="empty">No payments recorded for this customer.</div>
                @endforelse
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Timeline</h2>
        </div>
        <div class="panel-body flush">
            @forelse ($order->events->sortByDesc('id') as $event)
                <div class="list-row">
                    <div class="list-main">
                        <div class="cell-main">{{ ucfirst($event->status) }}</div>
                        <div class="cell-sub">{{ $event->note ?: 'No note' }}</div>
                    </div>
                    <span class="cell-sub" style="margin: 0;">
                        {{ $event->actor?->displayName() ?? 'System' }} · {{ $event->created_at?->format('M j, H:i') }}
                    </span>
                </div>
            @empty
                <div class="empty">No order events recorded.</div>
            @endforelse
        </div>
    </section>

    @if (! in_array($order->status, [\App\Modules\Shop\Models\Order::STATUS_CANCELLED, \App\Modules\Shop\Models\Order::STATUS_REFUNDED], true))
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Update status</h2>
            </div>
            <form method="POST" action="{{ route('admin.shop.orders.status', $order) }}" onsubmit="return confirm('Update this order?');">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="status">New status</label>
                        <select class="select" id="status" name="status" style="width: 100%; min-height: 42px;" required>
                            @foreach ([\App\Modules\Shop\Models\Order::STATUS_PROCESSING, \App\Modules\Shop\Models\Order::STATUS_SHIPPED, \App\Modules\Shop\Models\Order::STATUS_COMPLETED, \App\Modules\Shop\Models\Order::STATUS_CANCELLED] as $option)
                                @if ($option !== \App\Modules\Shop\Models\Order::STATUS_CANCELLED || $order->canBeCancelled())
                                    <option value="{{ $option }}">{{ ucfirst($option) }}</option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="note">Note</label>
                        <input class="input" id="note" type="text" name="note" maxlength="500" placeholder="Optional note for the timeline">
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Save status</button>
                </div>
            </form>
            @if ($order->canBeCancelled())
                <div class="panel-body">
                    <div class="notice">Cancelling restores stock and refunds the customer's wallet or gateway payment automatically.</div>
                </div>
            @endif
        </section>
    @endif
@endsection
