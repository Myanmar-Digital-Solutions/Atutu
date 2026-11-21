@extends('partner.layouts.app')

@section('title', 'Order queue')
@section('heading', 'Order queue')
@section('subheading', $restaurant->name.' · live kitchen board')

@section('content')
    <section class="stat-grid partner-stats" style="margin-bottom: 14px;">
        <div class="stat is-amber">
            <span class="stat-label">New</span>
            <span class="stat-value">{{ $counts['pending'] ?? 0 }}</span>
            <span class="stat-hint">Waiting for accept</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Accepted</span>
            <span class="stat-value">{{ $counts['accepted'] ?? 0 }}</span>
            <span class="stat-hint">Queued to cook</span>
        </div>
        <div class="stat">
            <span class="stat-label">Preparing</span>
            <span class="stat-value">{{ $counts['preparing'] ?? 0 }}</span>
            <span class="stat-hint">On the line</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Ready</span>
            <span class="stat-value">{{ $counts['ready'] ?? 0 }}</span>
            <span class="stat-hint">Awaiting handover</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Completed today</span>
            <span class="stat-value">{{ $counts['completed_today'] ?? 0 }}</span>
            <span class="stat-hint">All done</span>
        </div>
    </section>

    <div class="accept-toggle">
        <div>
            <strong>{{ $restaurant->accepts_orders ? 'Kitchen is open' : 'Kitchen is paused' }}</strong>
            <div class="cell-sub">
                @if ($restaurant->accepts_orders)
                    New paid orders appear here automatically.
                @else
                    Customers can browse the menu but cannot order until you reopen.
                @endif
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:14px;">
            <label class="auto-refresh">
                <input id="auto-refresh" type="checkbox" checked>
                Auto-refresh
            </label>
            <form method="POST" action="{{ route('partner.accepting') }}">
                @csrf
                <button class="btn {{ $restaurant->accepts_orders ? 'btn-danger' : 'btn-success' }} btn-sm" type="submit">
                    {{ $restaurant->accepts_orders ? 'Pause kitchen' : 'Reopen kitchen' }}
                </button>
            </form>
        </div>
    </div>

    @php
        $tabs = [
            'active' => 'Active',
            'pending' => 'New',
            'accepted' => 'Accepted',
            'preparing' => 'Preparing',
            'ready' => 'Ready',
            'all' => 'All statuses',
        ];
    @endphp
    <nav class="partner-tabs" aria-label="Queue filter">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('partner.dashboard', ['status' => $key]) }}" class="{{ $status === $key ? 'is-active' : '' }}">
                {{ $label }}
                @if (isset($counts[$key]))
                    <span class="badge is-gray">{{ $counts[$key] }}</span>
                @endif
            </a>
        @endforeach
    </nav>

    @if ($queue->isEmpty())
        <section class="panel">
            <div class="panel-body empty" style="padding: 36px 20px; text-align: center;">
                No orders in this view. New paid orders land here the moment they are placed.
            </div>
        </section>
    @else
        <div class="kitchen-queue">
            @foreach ($queue as $order)
                <article class="kitchen-card {{ $order['waiting_minutes'] >= 15 ? 'is-late' : '' }}">
                    <div class="kitchen-head">
                        <div>
                            <strong>#{{ $order['number'] }}</strong>
                            <div class="cell-sub">
                                {{ $order['fulfillment_type'] === 'pickup' ? 'Pickup' : 'Delivery' }}
                                @if ($order['customer'] ?? null)
                                    · {{ $order['customer']['name'] }}
                                @endif
                                @if ($order['contact_phone'] ?? null)
                                    · <span class="mono">{{ $order['contact_phone'] }}</span>
                                @endif
                            </div>
                        </div>
                        <div class="kitchen-badges">
                            <span class="badge {{ match ($order['status']) {
                                'pending' => 'is-amber',
                                'accepted', 'preparing' => 'is-violet',
                                'ready' => 'is-blue',
                                'completed' => 'is-green',
                                'rejected' => 'is-red',
                                default => 'is-gray',
                            } }}">{{ ucfirst($order['status']) }}</span>
                            <span class="kitchen-wait {{ $order['waiting_minutes'] >= 15 ? 'is-late' : '' }}">
                                {{ $order['waiting_minutes'] }} min
                            </span>
                        </div>
                    </div>

                    <div class="kitchen-items">
                        @foreach ($order['items'] as $item)
                            <div class="kitchen-item">
                                <span class="kitchen-item-qty">×{{ $item['quantity'] }}</span>
                                <span class="kitchen-item-name">
                                    {{ $item['name'] }}
                                    @if ($item['variant_name'])
                                        <span class="cell-sub">{{ $item['variant_name'] }}</span>
                                    @endif
                                    @if ($item['option_label'])
                                        <span class="cell-sub">{{ $item['option_label'] }}</span>
                                    @endif
                                </span>
                                <span class="kitchen-item-price">{{ number_format($item['line_total']) }}</span>
                            </div>
                        @endforeach
                    </div>

                    @if ($order['note'])
                        <p class="kitchen-note">{{ $order['note'] }}</p>
                    @endif

                    @if ($order['shipping_address'])
                        <div class="cell-sub">
                            {{ is_array($order['shipping_address'])
                                ? implode(', ', array_filter([$order['shipping_address']['address'] ?? null, $order['shipping_address']['city'] ?? null]))
                                : $order['shipping_address'] }}
                        </div>
                    @endif

                    @if (in_array($order['status'], ['pending', 'accepted', 'preparing', 'ready'], true))
                        <div class="kitchen-actions">
                            @if ($order['status'] === 'pending')
                                <form method="POST" action="{{ route('partner.orders.status', $order['order_id']) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="accepted">
                                    <button class="btn btn-primary btn-sm" type="submit">Accept order</button>
                                </form>
                            @elseif ($order['status'] === 'accepted')
                                <form method="POST" action="{{ route('partner.orders.status', $order['order_id']) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="preparing">
                                    <button class="btn btn-primary btn-sm" type="submit">Start preparing</button>
                                </form>
                            @elseif ($order['status'] === 'preparing')
                                <form method="POST" action="{{ route('partner.orders.status', $order['order_id']) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="ready">
                                    <button class="btn btn-success btn-sm" type="submit">Mark ready</button>
                                </form>
                            @elseif ($order['status'] === 'ready')
                                <form method="POST" action="{{ route('partner.orders.status', $order['order_id']) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="completed">
                                    <button class="btn btn-success btn-sm" type="submit">Complete</button>
                                </form>
                            @endif
                        </div>

                        @if ($order['status'] === 'pending')
                            <details class="kitchen-reject">
                                <summary>Reject order</summary>
                                <form method="POST" action="{{ route('partner.orders.reject', $order['order_id']) }}">
                                    @csrf
                                    <input class="input" name="reason" maxlength="255" placeholder="Reason (customer will be refunded)" required>
                                    <button class="btn btn-danger btn-sm" type="submit">Reject</button>
                                </form>
                            </details>
                        @endif
                    @endif
                </article>
            @endforeach
        </div>
    @endif

    <script>
        (() => {
            const KEY = 'partner.autorefresh';
            const box = document.getElementById('auto-refresh');
            if (!box) return;
            box.checked = localStorage.getItem(KEY) !== 'off';
            box.addEventListener('change', () => localStorage.setItem(KEY, box.checked ? 'on' : 'off'));
            if (box.checked) setTimeout(() => window.location.reload(), 30000);
        })();
    </script>
@endsection
