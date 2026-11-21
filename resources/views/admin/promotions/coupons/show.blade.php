@extends('admin.layouts.app')

@section('title', 'Coupon '.$coupon->code)
@section('heading', 'Shop')
@section('subheading', 'Coupon '.$coupon->code.' · '.$coupon->name)

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Redemptions</span>
            <span class="stat-value">{{ number_format($stats['redemptions']) }}</span>
            <span class="stat-hint">Orders that used this code</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Discount given</span>
            <span class="stat-value">{{ number_format($stats['discount_given']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }} total</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Unique customers</span>
            <span class="stat-value">{{ number_format($stats['unique_users']) }}</span>
            <span class="stat-hint">Per-user limit {{ $coupon->per_user_limit }}</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Remaining uses</span>
            <span class="stat-value">{{ $stats['remaining'] === null ? '∞' : number_format($stats['remaining']) }}</span>
            <span class="stat-hint">{{ $coupon->usage_limit ? number_format($coupon->usage_limit).' issued' : 'Unlimited' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Value</span>
            <span class="stat-value">{{ $coupon->label() }}</span>
            <span class="stat-hint">{{ $coupon->min_subtotal > 0 ? 'Min spend '.number_format($coupon->min_subtotal) : 'No minimum' }}</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ $coupon->is_active ? 'Active' : 'Paused' }}</span>
            <span class="stat-hint">{{ $coupon->ends_at ? 'Ends '.$coupon->ends_at->format('M j, Y') : 'No end date' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name mono">
                        {{ $coupon->code }}
                        <span class="badge {{ $coupon->is_active ? 'is-green' : 'is-gray' }}">{{ $coupon->is_active ? 'Active' : 'Paused' }}</span>
                        <span class="badge is-violet">{{ $coupon->scopeLabel() }}</span>
                        <span class="badge {{ $coupon->isVendorIssued() ? 'is-amber' : 'is-blue' }}">{{ $coupon->isVendorIssued() ? 'Vendor issued' : 'Platform issued' }}</span>
                        @if ($coupon->members_only)
                            <span class="badge is-violet">Members only</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $coupon->name }} · {{ $coupon->label() }}
                        @if ($coupon->category) · {{ $coupon->category->name }} @endif
                        @if ($coupon->product) · {{ $coupon->product->name }} @endif
                        @if ($coupon->vendor) · {{ $coupon->vendor->name }} @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.coupons.index') }}">Back to coupons</a>
                <a class="btn" href="{{ route('admin.coupons.edit', $coupon) }}">Edit</a>
                <form method="POST" action="{{ route('admin.coupons.duplicate', $coupon) }}">
                    @csrf
                    <button class="btn" type="submit">Duplicate</button>
                </form>
                <form method="POST" action="{{ route('admin.coupons.toggle', $coupon) }}">
                    @csrf
                    <button class="btn {{ $coupon->is_active ? 'btn-danger' : 'btn-primary' }}" type="submit">{{ $coupon->is_active ? 'Pause coupon' : 'Activate coupon' }}</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Type</div>
                <div class="detail-value">{{ ucfirst($coupon->type) }}</div>
            </div>
            <div>
                <div class="detail-label">Max discount</div>
                <div class="detail-value">{{ $coupon->max_discount ? number_format($coupon->max_discount) : 'None' }}</div>
            </div>
            <div>
                <div class="detail-label">Minimum spend</div>
                <div class="detail-value">{{ number_format($coupon->min_subtotal) }}</div>
            </div>
            <div>
                <div class="detail-label">Starts</div>
                <div class="detail-value">{{ $coupon->starts_at?->format('M j, Y H:i') ?? 'Immediately' }}</div>
            </div>
            <div>
                <div class="detail-label">Ends</div>
                <div class="detail-value">{{ $coupon->ends_at?->format('M j, Y H:i') ?? 'No end' }}</div>
            </div>
            <div>
                <div class="detail-label">Issued by</div>
                <div class="detail-value">
                    {{ $coupon->isVendorIssued() ? 'Vendor' : 'Platform' }}
                    @if ($coupon->creator) · {{ $coupon->creator->displayName() }} @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $coupon->created_at?->format('M j, Y') }}</div>
            </div>
        </div>

        @if ($coupon->description)
            <div style="padding: 0 22px 20px;">
                <div class="detail-label">Description</div>
                <div class="cell-sub" style="margin-top: 4px;">{{ $coupon->description }}</div>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Redemption history</h2>
            <span class="badge is-gray">{{ number_format($redemptions->total()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th>Order</th>
                        <th class="num">Discount</th>
                        <th>Redeemed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($redemptions as $redemption)
                        <tr>
                            <td>
                                @if ($redemption->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $redemption->user) }}">{{ $redemption->user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $redemption->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td>
                                @if ($redemption->order)
                                    <div class="cell-main"><a href="{{ route('admin.shop.orders.show', $redemption->order) }}">{{ $redemption->order->number }}</a></div>
                                    <div class="cell-sub">{{ $redemption->order->status }} · {{ \App\Modules\Wallet\Support\Money::format($redemption->order->total, $redemption->order->currency) }}</div>
                                @else
                                    <span class="cell-sub">Order removed</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($redemption->discount_amount) }}</td>
                            <td class="cell-sub">{{ $redemption->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">This coupon has not been redeemed yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $redemptions])
        </div>
    </section>
@endsection
