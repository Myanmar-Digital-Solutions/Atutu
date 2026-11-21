@extends('admin.layouts.app')

@section('title', $plan->name)
@section('heading', 'Memberships')
@section('subheading', $plan->name.' · Membership plan performance and subscribers')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Current members</span>
            <span class="stat-value">{{ number_format($stats['current']) }}</span>
            <span class="stat-hint">{{ number_format($stats['total']) }} all-time subscriptions</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Est. MRR</span>
            <span class="stat-value">{{ number_format($stats['mrr']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }} per month</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">All paid subscriptions</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring ≤ 7 days</span>
            <span class="stat-value">{{ number_format($stats['expiring_7d']) }}</span>
            <span class="stat-hint">Renewal opportunities</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Set to cancel</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">End after paid period</span>
        </div>
        <div class="stat">
            <span class="stat-label">Pricing</span>
            <span class="stat-value">{{ number_format($plan->monthlyPrice()) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }} / month · {{ number_format($plan->yearlyPrice()) }} / year</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $plan->name }}
                        <span class="badge {{ $plan->is_active ? 'is-green' : 'is-gray' }}">{{ $plan->is_active ? 'Active' : 'Paused' }}</span>
                        @if ($plan->isFeatured())
                            <span class="badge is-violet">Featured</span>
                        @endif
                        <span class="badge is-violet">{{ $plan->discount_percent }}% checkout discount</span>
                        <span class="badge is-amber">{{ $plan->yearlyDiscountPercent() }}% yearly discount</span>
                        @if ($plan->hasTrial())
                            <span class="badge is-blue">{{ $plan->trialDays() }}-day trial</span>
                        @endif
                        @if ($plan->free_shipping)
                            <span class="badge is-blue">Free shipping</span>
                        @endif
                    </div>
                    <div class="profile-sub mono">{{ $plan->slug }} · tier {{ $plan->tierLevel() }} · {{ $plan->points_multiplier }}× points · position {{ $plan->position }}</div>
                    <div class="profile-sub">
                        Discount applies on orders
                        @if ($plan->minSpendForDiscount() > 0)
                            over {{ \App\Modules\Wallet\Support\Money::format($plan->minSpendForDiscount(), $plan->currency) }}
                        @else
                            with no minimum
                        @endif
                        @if ($plan->maxDiscountAmount() !== null)
                            · capped at {{ \App\Modules\Wallet\Support\Money::format($plan->maxDiscountAmount(), $plan->currency) }} per order.
                        @else
                            · no per-order cap.
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.memberships.plans') }}">Back to plans</a>
                <a class="btn" href="{{ route('admin.memberships.subscribers', ['plan' => $plan->id]) }}">View subscribers</a>
                <a class="btn btn-primary" href="{{ route('admin.memberships.edit', $plan) }}">Edit plan</a>
            </div>
        </div>

        @if ($plan->description)
            <div style="padding: 0 22px 12px;">
                <div class="cell-sub">{{ $plan->description }}</div>
            </div>
        @endif

        @if (! empty($plan->perks))
            <div class="panel-body">
                <div class="detail-label">Perks</div>
                <ul style="margin: 8px 0 0 18px;">
                    @foreach ($plan->perks as $perk)
                        <li>{{ $perk }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent subscribers</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.subscribers.export', ['plan' => $plan->id]) }}">Export CSV</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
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
                                @if ($subscription->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $subscription->user) }}">{{ $subscription->user->displayName() }}</a></div>
                                    <div class="cell-sub mono">{{ $subscription->user->phone }}</div>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">
                                {{ \App\Modules\Wallet\Support\Money::format($subscription->price_paid, $subscription->currency) }}
                                <div class="cell-sub">{{ ucfirst($subscription->billing_cycle ?? 'monthly') }}</div>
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
                                @if ($subscription->is_comped)
                                    <span class="badge is-blue tiny">Comped</span>
                                @endif
                                @if ($subscription->is_trial)
                                    <span class="badge is-amber tiny">Trial</span>
                                @endif
                                @if ($subscription->auto_renew)
                                    <span class="badge is-green tiny">Auto-renew</span>
                                @endif
                                @if ($subscription->isInGrace())
                                    <span class="badge is-amber tiny">Grace</span>
                                @endif
                                @if ($subscription->isRefunded())
                                    <span class="badge is-red tiny">Refunded</span>
                                @endif
                            </td>
                            <td>
                                @if ($subscription->isCurrent() && ! $subscription->isCancelled())
                                    <form method="POST" action="{{ route('admin.memberships.subscriptions.cancel', $subscription) }}" onsubmit="return confirm('End this membership after its paid period?');">
                                        @csrf
                                        <button class="btn btn-sm btn-danger" type="submit">Cancel</button>
                                    </form>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No subscribers on this plan yet.</td>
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
