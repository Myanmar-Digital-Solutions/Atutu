@extends('admin.layouts.app')

@php
    $money = fn (?\App\Modules\Cloud\Models\CloudSubscription $s): string => \App\Modules\Wallet\Support\Money::format((int) $s?->price_paid, (string) ($s?->currency ?? 'ATT'));
@endphp

@section('title', 'Storage purchases')
@section('heading', 'Cloud storage')
@section('subheading', 'Every paid or granted window of gigabytes, and the manual actions a support case needs')

@section('content')
    @include('admin.cloud.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">In period</span>
            <span class="stat-value">{{ number_format($counts['current']) }}</span>
            <span class="stat-hint">Windows counted toward an allowance now</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Due to renew</span>
            <span class="stat-value">{{ number_format($counts['due']) }}</span>
            <span class="stat-hint">Auto-renew within the ahead window</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Renewal failing</span>
            <span class="stat-value">{{ number_format($counts['failing']) }}</span>
            <span class="stat-hint">At least one wallet charge did not land</span>
        </div>
        <div class="stat">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($counts['expired']) }}</span>
            <span class="stat-hint">History only — no allowance left</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.cloud.windows') }}">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="">All purchases</option>
                    <option value="current" @selected($status === 'current')>In period</option>
                    <option value="due" @selected($status === 'due')>Due to renew</option>
                    <option value="failing" @selected($status === 'failing')>Renewal failing</option>
                    <option value="cancelled" @selected($status === 'cancelled')>Cancelled</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                    <option value="comped" @selected($status === 'comped')>Granted by staff</option>
                    <option value="refunded" @selected($status === 'refunded')>Refunded</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($status !== '')
                    <a class="btn btn-muted" href="{{ route('admin.cloud.windows') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.cloud.members') }}">Members</a>
        </div>

        @if ($errors->any())
            <div class="panel-body">
                <div class="error-box">{{ $errors->first() }}</div>
            </div>
        @endif

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Bought</th>
                        <th class="num">GB</th>
                        <th class="num">Paid</th>
                        <th>Window</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($subscriptions as $subscription)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($subscription->user)
                                        <a href="{{ route('admin.users.show', $subscription->user_id) }}">{{ $subscription->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">#{{ $subscription->user_id }} · purchase #{{ $subscription->id }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $subscription->plan?->name ?? 'By the gigabyte' }}</div>
                                <div class="cell-sub">{{ $subscription->billing_cycle }} · {{ $subscription->period_days }} days</div>
                            </td>
                            <td class="num">{{ (int) $subscription->gigabytes }}</td>
                            <td class="num">
                                {{ $money($subscription) }}
                                @if ((int) $subscription->renewal_count > 0)
                                    <div class="cell-sub">Renewed {{ number_format($subscription->renewal_count) }}×</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $subscription->starts_at?->format('M j, Y') ?? '—' }}
                                →
                                {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                                @if ($subscription->isInGrace())
                                    <div class="cell-sub">Grace until {{ $subscription->grace_ends_at?->format('M j, Y') }}</div>
                                @endif
                                @if ($subscription->isCurrent())
                                    <div class="cell-sub">{{ $subscription->daysRemaining() }} days left</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $subscription->isCurrent() ? 'is-green' : ($subscription->status === 'expired' ? 'is-gray' : 'is-amber') }}">
                                    {{ ucfirst($subscription->status) }}
                                </span>
                                @if ($subscription->auto_renew)
                                    <span class="badge is-green tiny">Auto-renew</span>
                                @endif
                                @if ($subscription->is_comped)
                                    <span class="badge is-blue tiny">Granted</span>
                                @endif
                                @if ((int) $subscription->renewal_failures > 0 && ! $subscription->isRefunded())
                                    <span class="badge is-red tiny">{{ $subscription->renewal_failures }} failed charges</span>
                                @endif
                                @if ($subscription->isRefunded())
                                    <span class="badge is-red tiny">Refunded</span>
                                @endif
                            </td>
                            <td>
                                <details class="quick-actions">
                                    <summary class="btn btn-sm">Manage</summary>
                                    <div class="quick-actions-body">
                                        <form method="POST" action="{{ route('admin.cloud.windows.extend', $subscription) }}">
                                            @csrf
                                            <input class="input" type="number" name="days" min="1" max="3650" value="30" placeholder="Days">
                                            <button class="btn btn-sm" type="submit">Extend, no charge</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.cloud.windows.auto-renew', $subscription) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">{{ $subscription->auto_renew ? 'Turn off auto-renew' : 'Turn on auto-renew' }}</button>
                                        </form>
                                        @if ($subscription->isCurrent() && ! $subscription->cancelled_at)
                                            <form method="POST" action="{{ route('admin.cloud.windows.cancel', $subscription) }}" onsubmit="return confirm('Stop renewing this window? The member keeps the gigabytes until its end date.');">
                                                @csrf
                                                <button class="btn btn-sm btn-danger" type="submit">Stop renewing</button>
                                            </form>
                                        @endif
                                        @if ($subscription->status !== 'expired' && ! $subscription->isRefunded())
                                            <form method="POST" action="{{ route('admin.cloud.windows.force-expire', $subscription) }}" onsubmit="return confirm('Close this window now? The member\'s over-quota policy applies to their bytes immediately.');">
                                                @csrf
                                                <button class="btn btn-sm btn-danger" type="submit">Close now</button>
                                            </form>
                                        @endif
                                        @if ((int) $subscription->price_paid > 0 && ! $subscription->isRefunded())
                                            <form method="POST" action="{{ route('admin.cloud.windows.refund', $subscription) }}" onsubmit="return confirm('Refund the unused part of this window to the member wallet and close it?');">
                                                @csrf
                                                <input class="input" type="text" name="reason" maxlength="200" placeholder="Refund reason">
                                                <button class="btn btn-sm btn-danger" type="submit">Refund unused</button>
                                            </form>
                                        @endif
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.users.show', $subscription->user_id) }}">Open member</a>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No storage purchases match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $subscriptions])
        </div>
    </section>
@endsection
