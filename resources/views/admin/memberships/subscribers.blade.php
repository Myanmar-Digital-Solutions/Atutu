@extends('admin.layouts.app')

@section('title', 'Membership subscribers')
@section('heading', 'Memberships')
@section('subheading', 'Active, cancelled and expired memberships')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Current members</span>
            <span class="stat-value">{{ number_format($stats['current']) }}</span>
            <span class="stat-hint">{{ number_format($stats['auto_renew']) }} auto-renew · {{ number_format($stats['in_grace']) }} in grace</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">On trial</span>
            <span class="stat-value">{{ number_format($stats['trials']) }}</span>
            <span class="stat-hint">Free days before the paid period</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring ≤ 7 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_7d']) }}</span>
            <span class="stat-hint">Renewal opportunities</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">All membership payments</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Average paid</span>
            <span class="stat-value">{{ number_format($stats['avg']) }}</span>
            <span class="stat-hint">Per subscription</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Set to cancel</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">End after paid period</span>
        </div>
        <div class="stat">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired']) }}</span>
            <span class="stat-hint">No longer active</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">New subscriptions</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.subscribers.export', request()->query()) }}">Export CSV</a>
        </div>
        <div class="panel-body">
            @include('admin.partials.chart', ['series' => $series, 'label' => 'Subscriptions'])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Grant a membership</h2>
            <span class="help">Comped plans never charge the wallet and are recorded in the audit trail.</span>
        </div>
        <form method="POST" action="{{ route('admin.memberships.subscriptions.grant') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="grant-user">Member ID</label>
                    <input class="input mono" id="grant-user" type="number" name="user_id" min="1" required>
                    <div class="cell-sub">The member receives the plan immediately.</div>
                </div>
                <div class="field">
                    <label for="grant-plan">Plan</label>
                    <select class="select" id="grant-plan" name="membership_plan_id" required>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}" @selected($planFilter === $plan->id)>{{ $plan->name }}{{ $plan->is_active ? '' : ' (paused)' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="grant-cycle">Billing cycle</label>
                    <select class="select" id="grant-cycle" name="billing_cycle" required>
                        <option value="monthly">Monthly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </div>
                <div class="field">
                    <label for="grant-days">Days</label>
                    <input class="input" id="grant-days" type="number" name="days" min="1" max="3650" placeholder="Use plan period">
                    <div class="cell-sub">Leave blank to use the plan's period for the chosen cycle.</div>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Grant membership</button>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.memberships.subscribers') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search name, member or subscription id">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Current</option>
                    <option value="cancelled" @selected($status === 'cancelled')>Set to cancel</option>
                    <option value="expired" @selected($status === 'expired')>Expired</option>
                </select>
                <select class="select" name="plan" onchange="this.form.submit()">
                    <option value="0">All plans</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->id }}" @selected($planFilter === $plan->id)>{{ $plan->name }}</option>
                    @endforeach
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="paid" @selected($sort === 'paid')>Highest paid</option>
                    <option value="ending" @selected($sort === 'ending')>Ending soon</option>
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all' || $planFilter > 0 || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.memberships.subscribers') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.memberships.plans') }}">Plans</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Paid</th>
                        <th>Period</th>
                        <th>Status</th>
                        <th>Actions</th>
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
                                <div class="cell-sub mono">#{{ $subscription->user_id }} · sub #{{ $subscription->id }}</div>
                            </td>
                            <td>
                                <div class="cell-main">
                                    @if ($subscription->plan)
                                        <a href="{{ route('admin.memberships.show', $subscription->plan) }}">{{ $subscription->plan->name }}</a>
                                    @else
                                        Removed plan
                                    @endif
                                </div>
                                @if ($subscription->plan)
                                    <div class="cell-sub">{{ $subscription->plan->discount_percent }}% off · {{ $subscription->plan->points_multiplier }}× points</div>
                                @endif
                            </td>
                            <td class="num">
                                {{ \App\Modules\Wallet\Support\Money::format($subscription->price_paid, $subscription->currency) }}
                                @if ((int) $subscription->renewal_count > 0)
                                    <div class="cell-sub">Renewed {{ number_format($subscription->renewal_count) }}×</div>
                                @endif
                                @if ((int) $subscription->proration_credit > 0)
                                    <div class="cell-sub">+{{ number_format($subscription->proration_credit) }} proration credit</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                {{ $subscription->starts_at?->format('M j, Y') ?? '—' }}
                                →
                                {{ $subscription->ends_at?->format('M j, Y') ?? '—' }}
                                @if ($subscription->is_trial && $subscription->trial_ends_at)
                                    <div class="cell-sub">Trial ends {{ $subscription->trial_ends_at->format('M j, Y') }}</div>
                                @endif
                                @if ($subscription->isInGrace())
                                    <div class="cell-sub">Grace until {{ $subscription->grace_ends_at?->format('M j, Y') }}</div>
                                @endif
                                @if ($subscription->cancelled_at && ! $subscription->isRefunded())
                                    <div class="cell-sub">Cancels after this period</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $subscription->isCurrent() ? 'is-green' : ($subscription->status === 'expired' ? 'is-gray' : 'is-amber') }}">
                                    {{ ucfirst($subscription->status) }}
                                </span>
                                @if ($subscription->auto_renew)
                                    <span class="badge is-green tiny">Auto-renew</span>
                                @endif
                                @if ($subscription->is_trial)
                                    <span class="badge is-amber tiny">Trial</span>
                                @endif
                                @if ($subscription->is_comped)
                                    <span class="badge is-blue tiny">Comped</span>
                                @endif
                                @if ($subscription->isInGrace())
                                    <span class="badge is-amber tiny">Grace</span>
                                @endif
                                @if ((int) $subscription->renewal_failures > 0 && ! $subscription->isCancelled())
                                    <span class="badge is-red tiny">{{ $subscription->renewal_failures }} renewal failures</span>
                                @endif
                                @if ($subscription->isRefunded())
                                    <span class="badge is-red tiny">Refunded</span>
                                @endif
                            </td>
                            <td>
                                <details class="quick-actions">
                                    <summary class="btn btn-sm">Manage</summary>
                                    <div class="quick-actions-body">
                                        @if ($subscription->isCurrent() && ! $subscription->isCancelled() && ! $subscription->isRefunded())
                                            <form method="POST" action="{{ route('admin.memberships.subscriptions.auto_renew', $subscription) }}">
                                                @csrf
                                                <button class="btn btn-sm" type="submit">{{ $subscription->auto_renew ? 'Turn off auto-renew' : 'Turn on auto-renew' }}</button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.memberships.subscriptions.extend', $subscription) }}">
                                                @csrf
                                                <input class="input" type="number" name="days" min="1" max="3650" value="30" placeholder="Days" required>
                                                <button class="btn btn-sm" type="submit">Extend</button>
                                            </form>
                                            <form method="POST" action="{{ route('admin.memberships.subscriptions.cancel', $subscription) }}" onsubmit="return confirm('End this membership after its paid period?');">
                                                @csrf
                                                <button class="btn btn-sm btn-danger" type="submit">Cancel</button>
                                            </form>
                                        @endif
                                        @if ($subscription->price_paid > 0 && ! $subscription->isRefunded())
                                            <form method="POST" action="{{ route('admin.memberships.subscriptions.refund', $subscription) }}" onsubmit="return confirm('Refund {{ \App\Modules\Wallet\Support\Money::format($subscription->price_paid, $subscription->currency) }} to the member wallet and end this membership?');">
                                                @csrf
                                                <input class="input" type="text" name="reason" maxlength="200" placeholder="Refund reason">
                                                <button class="btn btn-sm btn-danger" type="submit">Refund</button>
                                            </form>
                                        @endif
                                        @if ($subscription->status !== 'expired' && ! $subscription->isRefunded())
                                            <form method="POST" action="{{ route('admin.memberships.subscriptions.force_expire', $subscription) }}" onsubmit="return confirm('Expire this membership immediately?');">
                                                @csrf
                                                <button class="btn btn-sm btn-danger" type="submit">Force expire</button>
                                            </form>
                                        @endif
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.users.show', $subscription->user_id) }}">Open member</a>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No subscriptions match this filter.</td>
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
