@extends('admin.layouts.app')

@section('title', 'Dashboard')
@section('heading', 'Dashboard')
@section('subheading', 'Live overview of activity inside Atutu')

@section('content')
    @php($money = fn (int $value): string => \App\Modules\Wallet\Support\Money::format($value, $profit['currency']))

    <div class="kpi-grid">
        @foreach ($kpis as $kpi)
            <article class="kpi-card {{ $kpi['tone'] }}">
                <div class="kpi-top">
                    <span class="kpi-name">{{ $kpi['label'] }}</span>
                    <span class="kpi-move {{ $kpi['delta'] > 0 ? 'is-up' : ($kpi['delta'] < 0 ? 'is-down' : 'is-flat') }}">
                        {{ $kpi['delta'] > 0 ? '+' : ($kpi['delta'] < 0 ? '−' : '') }}{{ number_format(abs($kpi['delta'])) }}
                    </span>
                </div>
                <strong class="kpi-number">{{ $kpi['value'] }}</strong>
                @include('admin.partials.sparkline', ['points' => $kpi['spark']])
                <span class="kpi-foot">{{ $kpi['hint'] }} · {{ $kpi['compare'] }}</span>
            </article>
        @endforeach
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Profit for Atutu · {{ $profit['ranges'][$profit['range']] }}</h2>
                <p class="panel-sub">{{ $profit['window'] }} of fees, commissions, memberships, suite plans and posting fees, net of reversals</p>
            </div>
            <nav class="tabs" aria-label="Profit range">
                @foreach ($profit['ranges'] as $rangeKey => $rangeLabel)
                    <a class="tab {{ $profit['range'] === $rangeKey ? 'is-active' : '' }}"
                        href="{{ route('admin.dashboard', ['profit' => $rangeKey]) }}"
                        @if ($profit['range'] === $rangeKey) aria-current="true" @endif>
                        {{ $rangeLabel }}
                    </a>
                @endforeach
            </nav>
            <span class="badge is-green">{{ $money($profit['total']) }}</span>
        </div>
        <div class="panel-body">
            @if ($profit['entries'] === 0 && $profit['lifetime'] === 0)
                <div class="empty">Nothing booked into platform revenue yet.</div>
            @else
                @include('admin.partials.area-chart', [
                    'series' => $profit['series']->all(),
                    'tone' => 'is-profit',
                    'aria' => 'Profit for Atutu, '.$profit['window'].': '.$money($profit['total']).' total',
                ])
                @php($below = $profit['series']->filter(fn (array $point): bool => $point['value'] < 0))
                @if ($below->isNotEmpty())
                    <p class="chart-note is-negative">
                        {{ $below->count() }} of {{ $profit['series']->count() }} {{ $profit['per'] }}s painted below the
                        axis · {{ $money((int) $below->sum('value')) }}
                    </p>
                @endif
            @endif
        </div>
        <div class="panel-foot kpi-row">
            <div class="kpi">
                <span class="kpi-label">Window total</span>
                <span class="kpi-value">{{ $money($profit['total']) }}</span>
            </div>
            <div class="kpi">
                <span class="kpi-label">Previous window</span>
                <span class="kpi-value">
                    {{ $money($profit['previous']) }}
                    @if ($profit['delta'] !== null)
                        <span class="kpi-delta {{ $profit['delta'] >= 0 ? 'is-up' : 'is-down' }}">
                            {{ $profit['delta'] >= 0 ? '+' : '' }}{{ number_format($profit['delta']) }}%
                        </span>
                    @endif
                </span>
            </div>
            <div class="kpi">
                <span class="kpi-label">This month</span>
                <span class="kpi-value">{{ $money($profit['month_to_date']) }}</span>
            </div>
            <div class="kpi">
                <span class="kpi-label">Average per {{ $profit['per'] }}</span>
                <span class="kpi-value">{{ $money($profit['average']) }}</span>
            </div>
            <div class="kpi">
                <span class="kpi-label">Lifetime profit</span>
                <span class="kpi-value">{{ $money($profit['lifetime']) }}</span>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Needs your attention</h2>
                <p class="panel-sub">
                    @if ($waiting > 0)
                        {{ number_format($waiting) }} {{ Str::plural('item', $waiting) }} waiting on a person
                        @if ($waiting_money > 0)
                            · {{ $money($waiting_money) }} of member money held up
                        @endif
                    @else
                        Every review queue is empty
                    @endif
                </p>
            </div>
            <div class="panel-head-side">
                <a class="badge {{ $stats['active_calls'] > 0 ? 'is-red' : 'is-gray' }}" href="{{ route('admin.calls.live') }}">
                    Live calls · {{ number_format($stats['active_calls']) }}
                </a>
                @if ($stats['banned_users'] > 0)
                    <a class="badge is-gray" href="{{ route('admin.users.banned') }}">{{ number_format($stats['banned_users']) }} banned</a>
                @endif
            </div>
        </div>
        <div class="panel-body">
            @if ($queues === [])
                <div class="all-clear">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"
                        stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8.5 12 2.2 2.2 4.8-4.8"/></svg>
                    <div>
                        <strong>Nothing is waiting.</strong>
                        <span>Top-ups, payouts, reports, listings and reviews are all clear.</span>
                    </div>
                </div>
            @else
                <div class="queue-grid">
                    @foreach ($queues as $queue)
                        <a class="queue" href="{{ $queue['href'] }}">
                            <x-admin-icon :name="$queue['icon']" class="queue-icon" />
                            <span class="queue-count">{{ number_format($queue['count']) }}</span>
                            <span class="queue-label">{{ $queue['label'] }}</span>
                            <span class="queue-hint">
                                {{ $queue['hint'] }}
                                @if ($queue['amount'] > 0)
                                    <em>{{ $money($queue['amount']) }}</em>
                                @endif
                            </span>
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Where the profit came from</h2>
                <a class="panel-link" href="{{ route('admin.wallets.index') }}">Wallets</a>
            </div>
            <div class="panel-body">
                @if ($sources === [])
                    <div class="empty">No revenue booked in {{ strtolower($profit['window']) }}.</div>
                @else
                    <div class="bar-list">
                        @foreach ($sources as $source)
                            <div class="bar-row">
                                <span class="bar-label" title="{{ $source['label'] }}">{{ $source['label'] }}</span>
                                <div class="bar-track">
                                    <div class="bar-fill is-profit" style="width: {{ max(2, $source['share']) }}%"></div>
                                </div>
                                <span class="bar-value">{{ $money($source['value']) }} · {{ $source['share'] }}%</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
            <div class="panel-foot">
                <span class="panel-sub">Net of reversals, {{ strtolower($profit['window']) }}. Full ledger lives under Wallets.</span>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New members</h2>
                <span class="badge is-violet">{{ $growth['installs'] }} installs · {{ $growth['orders'] }} orders</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.area-chart', [
                    'series' => $growth['series'],
                    'aria' => 'New members over the last 14 days',
                ])
            </div>
            <div class="panel-foot kpi-row">
                <div class="kpi">
                    <span class="kpi-label">Placed in 14 days</span>
                    <span class="kpi-value">{{ $money($growth['volume']) }}</span>
                </div>
                <div class="kpi">
                    <span class="kpi-label">Shop orders</span>
                    <span class="kpi-value">{{ number_format($growth['orders']) }}</span>
                </div>
                <div class="kpi">
                    <span class="kpi-label">Members total</span>
                    <span class="kpi-value">{{ number_format($stats['users']) }}</span>
                </div>
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Newest members</h2>
                <a class="panel-link" href="{{ route('admin.users.index') }}">View all</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentUsers as $user)
                    <div class="list-row">
                        <x-admin-avatar :user="$user" />
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.users.show', $user) }}">{{ $user->displayName() }}</a>
                                @if ($user->isBanned())
                                    <span class="badge is-red tiny">Banned</span>
                                @endif
                            </div>
                            <div class="cell-sub">{{ $user->phone }} · joined {{ $user->created_at?->diffForHumans() }}</div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $user->last_seen_at?->diffForHumans() ?? 'Never online' }}</span>
                    </div>
                @empty
                    <div class="empty">No members yet.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent calls</h2>
                <a class="panel-link" href="{{ route('admin.calls.history') }}">View all</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentCalls as $call)
                    <div class="list-row">
                        <x-admin-avatar :user="$call->caller" />
                        <div class="list-main">
                            <div class="cell-main">
                                {{ $call->caller?->displayName() }}
                                <span class="muted" style="color: var(--muted); font-weight: 500;">→</span>
                                {{ $call->callee?->displayName() }}
                            </div>
                            <div class="cell-sub">{{ $call->created_at->format('M j, H:i') }}{{ $call->ended_reason ? ' · '.str_replace('_', ' ', $call->ended_reason) : '' }}</div>
                        </div>
                        @if ($call->isActive())
                            <span class="badge is-green">Active</span>
                        @elseif ($call->isRinging())
                            <span class="badge is-amber">Ringing</span>
                        @else
                            <span class="badge is-gray">Ended</span>
                        @endif
                    </div>
                @empty
                    <div class="empty">No calls yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Latest messages</h2>
            <a class="panel-link" href="{{ route('admin.conversations.index') }}">Browse chats</a>
        </div>
        <div class="panel-body flush">
            @forelse ($recentMessages as $message)
                <div class="list-row">
                    <x-admin-avatar :user="$message->sender" size="sm" />
                    <div class="list-main">
                        <div class="cell-main">
                            {{ $message->sender?->displayName() }}
                            <span class="cell-sub" style="margin: 0; font-weight: 500;">· chat #{{ $message->conversation_id }}</span>
                        </div>
                        <div class="cell-sub">{{ \Illuminate\Support\Str::limit($message->body, 90) }}</div>
                    </div>
                    <span class="cell-sub" style="margin: 0;">{{ $message->created_at?->diffForHumans(short: true) }}</span>
                </div>
            @empty
                <div class="empty">No messages yet.</div>
            @endforelse
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Jump into a desk</h2>
            <span class="panel-sub">Counts are the whole record set, not the window above.</span>
        </div>
        <div class="panel-body">
            <div class="desk-grid">
                @foreach ($desks as $desk)
                    <a class="desk" href="{{ $desk['href'] }}">
                        <x-admin-icon :name="$desk['icon']" class="desk-icon" />
                        <span class="desk-label">{{ $desk['label'] }}</span>
                        <span class="desk-count">{{ number_format($desk['count']) }} <small>{{ $desk['hint'] }}</small></span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>
@endsection
