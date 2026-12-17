@extends('suite.layouts.app')

@php
    use App\Modules\Suite\Models\SuiteMember;
    use App\Modules\Suite\Support\SuiteApps;
    use App\Modules\Wallet\Support\Money;

    $canBill = $member->atLeast(SuiteMember::ROLE_ADMIN);
    $licensed = (bool) ($billing['licensed'] ?? false);
    $paywall = (bool) ($billing['paywall'] ?? true);
    $plans = $billing['plans'] ?? [];
    $plan = $billing['plan'] ?? null;
    $periods = ['monthly' => 'month', 'quarterly' => 'quarter', 'yearly' => 'year'];
    $wallet = Money::format($balance, Money::walletCode());
    $ends = isset($billing['period_end']) ? \Illuminate\Support\Carbon::parse($billing['period_end'])->format('j M Y') : null;
@endphp

@section('title', 'Plans and billing')

@section('chips')
    <span class="suite-chip {{ $licensed ? 'is-ok' : 'is-warn' }}">
        {{ $licensed ? ($plan['name'] ?? 'A suite plan') : 'No plan in use' }}
    </span>
    <span class="suite-chip">{{ number_format($seats['used']) }} / {{ number_format($seats['allowed']) }} seats</span>
@endsection

@section('content')
    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Plan in use</span>
            <span class="stat-value">{{ $licensed ? ($plan['name'] ?? 'A suite plan') : 'None' }}</span>
            <span class="stat-hint">
                @if ($licensed)
                    {{ ucfirst((string) ($billing['status'] ?? '')) }} ·
                    {{ count($plan['apps'] ?? []) }} app{{ count($plan['apps'] ?? []) === 1 ? '' : 's' }} it sells
                @else
                    {{ $paywall ? 'Apps stay closed without one' : 'The paywall is switched off here' }}
                @endif
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Seats used</span>
            <span class="stat-value">{{ number_format($seats['used']) }} / {{ number_format($seats['allowed']) }}</span>
            <span class="stat-progress">
                <i style="width: {{ $seats['allowed'] > 0 ? min(100, (int) round($seats['used'] / $seats['allowed'] * 100)) : 100 }}%"></i>
            </span>
        </div>
        <div class="stat">
            <span class="stat-label">Wallet</span>
            <span class="stat-value">{{ $wallet }}</span>
            <span class="stat-hint">Money a plan is debited from</span>
        </div>
        <div class="stat">
            <span class="stat-label">Runs until</span>
            <span class="stat-value">{{ $ends ?: '—' }}</span>
            <span class="stat-hint">{{ $licensed ? ucfirst((string) ($plan['billing_period'] ?? 'period')) : 'Nothing to renew' }}</span>
        </div>
    </div>

    @if (! $paywall)
        <div class="panel">
            <div class="panel-head">
                <h2 class="panel-title">This Atutu runs with the paywall switched off</h2>
                <span class="panel-sub mono">ATUTU_SUITE_REQUIRE_PAID_PLAN=false</span>
            </div>
            <div class="panel-body">
                <p class="suite-lede">
                    Every workspace opens every app it switches on, plan or not. Turning the switch back on
                    makes a paid plan the only thing that opens one — a plan states which apps it sells.
                </p>
            </div>
        </div>
    @endif

    @if ($licensed)
        <div class="panel">
            <div class="panel-head">
                <h2 class="panel-title">What this workspace pays for</h2>
                <span class="badge {{ $billing['status'] === 'active' ? 'is-green' : 'is-amber' }}">
                    {{ ucfirst((string) $billing['status']) }}
                </span>
            </div>
            <div class="panel-body">
                <p class="suite-lede">
                    {{ $plan['name'] ?? 'The plan' }}
                    @if ($ends) runs until {{ $ends }} · @endif
                    @if (isset($billing['price_paid']))
                        {{ Money::format((int) $billing['price_paid'], (string) $billing['currency']) }} paid so far
                    @endif
                </p>
                <div class="plan-apps">
                    @foreach (($plan['apps'] ?? []) as $appKey)
                        <span class="plan-app">{{ SuiteApps::name($appKey) }}</span>
                    @endforeach
                </div>
                @if ($canBill)
                    <div class="panel-toolbar">
                        <form method="POST" action="{{ route('suite.subscription.renew') }}">
                            @csrf
                            <button class="btn btn-primary btn-sm" type="submit">
                                Renew for {{ Money::format((int) ($plan['price'] ?? 0), (string) ($plan['currency'] ?? 'MMK')) }}
                            </button>
                        </form>
                        <form method="POST" action="{{ route('suite.subscription.cancel') }}"
                              onsubmit="return confirm('Close the apps this plan sells from now on?');">
                            @csrf
                            <button class="btn btn-danger btn-sm" type="submit">Cancel the plan</button>
                        </form>
                    </div>
                @else
                    <p class="panel-note">Only an admin or the owner can spend the business’s money on a plan.</p>
                @endif
            </div>
        </div>
    @endif

    <div class="panel">
        <div class="panel-head">
            <h2 class="panel-title">{{ $licensed ? 'Move to another plan' : 'Plans on sale' }}</h2>
            <span class="panel-sub">
                {{ $paywall ? 'A plan is what opens an app' : 'Apps open on the switch alone here' }}
            </span>
        </div>
        <div class="panel-body">
            @if (! $licensed && $paywall)
                <p class="suite-lede">
                    The Business Suite is a paid product. Subscribing debits your own wallet for one period and
                    opens the apps that plan sells — records already written stay where they are.
                </p>
            @endif

            @if ($plans === [])
                <p class="panel-note">No plan is on sale, so the platform puts workspaces on one from its console.</p>
            @else
                <div class="plan-grid">
                    @foreach ($plans as $option)
                        @php
                            $current = $licensed && (int) $option['id'] === (int) ($plan['id'] ?? 0);
                            $short = $canBill && $option['is_public'] && (int) $option['price'] > $balance;
                        @endphp
                        <div class="plan-card {{ $current ? 'is-current' : '' }}">
                            <header>
                                <h3>{{ $option['name'] }}</h3>
                                @if ($current)
                                    <span class="badge is-green">In use</span>
                                @elseif (! $option['is_public'])
                                    <span class="badge is-gray">Not on sale</span>
                                @endif
                            </header>
                            <div class="plan-price">
                                {{ Money::format((int) $option['price'], (string) $option['currency']) }}
                                <small>/ {{ $periods[$option['billing_period']] ?? 'month' }}</small>
                            </div>
                            @if (! empty($option['description']))
                                <p>{{ $option['description'] }}</p>
                            @endif
                            <div class="plan-apps">
                                @foreach (($option['apps'] ?? []) as $appKey)
                                    <span class="plan-app">{{ SuiteApps::name($appKey) }}</span>
                                @endforeach
                            </div>
                            <p>
                                {{ $option['seat_limit'] ? $option['seat_limit'].' seats' : 'Seats as the platform sets them' }}
                            </p>
                            @if ($canBill)
                                <form method="POST" action="{{ route('suite.plans.subscribe', ['plan' => $option['id']]) }}">
                                    @csrf
                                    <button class="btn btn-block {{ $current || ! $option['is_public'] ? 'btn-ghost' : 'btn-primary' }}"
                                            type="submit"
                                            @disabled($current || ! $option['is_public'])>
                                        @if ($current)
                                            This plan is in use
                                        @elseif ($short)
                                            Wallet short — top up first
                                        @else
                                            Subscribe for {{ Money::format((int) $option['price'], (string) $option['currency']) }}
                                        @endif
                                    </button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>

                @if (! $canBill)
                    <p class="panel-note">You can read the bill but not change it — that takes an admin seat.</p>
                @endif
            @endif
        </div>
    </div>

    @if (($billing['invoices'] ?? []) !== [])
        <div class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Billed for this workspace</h2>
                <span class="panel-sub">Newest first</span>
            </div>
            <div class="panel-body panel-body-flush">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Number</th>
                        <th scope="col">For</th>
                        <th scope="col">Issued</th>
                        <th scope="col">Through</th>
                        <th scope="col">Total</th>
                        <th scope="col">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($billing['invoices'] as $invoice)
                        <tr>
                            <td><span class="mono">{{ $invoice['number'] }}</span></td>
                            <td><span class="cell-main">{{ $invoice['issue_date'] ? \Illuminate\Support\Carbon::parse($invoice['issue_date'])->format('M Y') : '—' }}</span></td>
                            <td><span class="cell-sub">{{ $invoice['issue_date'] }}</span></td>
                            <td><span class="cell-sub">{{ $invoice['period_end'] }}</span></td>
                            <td><span class="cell-main">{{ Money::format((int) $invoice['total'], (string) $invoice['currency']) }}</span></td>
                            <td>
                                <span class="badge {{ $invoice['status'] === 'paid' ? 'is-green' : 'is-amber' }}">
                                    {{ ucfirst((string) $invoice['status']) }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
