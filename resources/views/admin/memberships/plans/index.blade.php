@extends('admin.layouts.app')

@section('title', 'Membership plans')
@section('heading', 'Memberships')
@section('subheading', 'Paid tiers with checkout discounts, free shipping and bonus points')

@section('content')
    @include('admin.memberships.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Plans</span>
            <span class="stat-value">{{ number_format($stats['plans']) }}</span>
            <span class="stat-hint">{{ number_format($stats['active_plans']) }} active · {{ number_format($stats['members']) }} members</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Featured plans</span>
            <span class="stat-value">{{ number_format($stats['featured']) }}</span>
            <span class="stat-hint">Highlighted in the app</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ number_format($stats['revenue']) }}</span>
            <span class="stat-hint">All membership payments</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Total subscriptions</span>
            <span class="stat-value">{{ number_format($stats['subscriptions']) }}</span>
            <span class="stat-hint">All-time sign-ups</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.memberships.plans') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search plan name">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    <option value="active" @selected($status === 'active')>Active</option>
                    <option value="paused" @selected($status === 'paused')>Paused</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="position" @selected($sort === 'position')>Display order</option>
                    <option value="newest" @selected($sort === 'newest')>Newest first</option>
                    <option value="oldest" @selected($sort === 'oldest')>Oldest first</option>
                    <option value="price" @selected($sort === 'price')>Highest price</option>
                    <option value="members" @selected($sort === 'members')>Most members</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.memberships.plans') }}">Reset</a>
                @endif
            </form>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.memberships.export', request()->query()) }}">Export plans</a>
                <a class="btn btn-primary" href="{{ route('admin.memberships.create') }}">New plan</a>
            </div>
        </div>

        <form method="POST" action="{{ route('admin.memberships.bulk') }}" id="plans-bulk">
            @csrf
            <div class="bulk-bar">
                <select class="select" name="action" required>
                    <option value="activate">Activate selected</option>
                    <option value="pause">Pause selected</option>
                </select>
                <button class="btn btn-sm btn-primary" type="submit" onclick="return confirm('Apply this action to the selected plans?');">Apply to selected</button>
                <span class="help">Paused plans are hidden from new subscribers but existing members keep their benefits.</span>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="check-cell"><input type="checkbox" id="plans-check-all" aria-label="Select all plans"></th>
                            <th>Plan</th>
                            <th class="num">Pricing</th>
                            <th class="num">Duration</th>
                            <th class="num">Member discount</th>
                            <th>Perks</th>
                            <th class="num">Members</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($plans as $plan)
                            <tr>
                                <td class="check-cell"><input type="checkbox" name="ids[]" value="{{ $plan->id }}" aria-label="Select plan {{ $plan->name }}"></td>
                                <td>
                                    <div class="cell-main">
                                        <a href="{{ route('admin.memberships.show', $plan) }}">{{ $plan->name }}</a>
                                        @if ($plan->isFeatured())
                                            <span class="badge is-violet tiny">Featured</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ $plan->slug }}</div>
                                    <div class="cell-sub">Tier {{ $plan->tierLevel() }}</div>
                                </td>
                                <td class="num">
                                    {{ \App\Modules\Wallet\Support\Money::format($plan->monthlyPrice(), $plan->currency) }} / month
                                    <div class="cell-sub">{{ number_format($plan->yearlyPrice()) }} / year ({{ $plan->yearlyDiscountPercent() }}% off)</div>
                                </td>
                                <td class="num">
                                    {{ number_format($plan->duration_days) }} days
                                    <div class="cell-sub">or {{ $plan->durationForCycle('yearly') }} days yearly</div>
                                    @if ($plan->hasTrial())
                                        <div class="cell-sub">+ {{ $plan->trialDays() }} trial day{{ $plan->trialDays() === 1 ? '' : 's' }}</div>
                                    @endif
                                </td>
                                <td class="num">
                                    {{ $plan->discount_percent }}%
                                    <div class="cell-sub">
                                        @if ($plan->minSpendForDiscount() > 0)
                                            Min {{ number_format($plan->minSpendForDiscount()) }}
                                        @else
                                            No minimum
                                        @endif
                                        @if ($plan->maxDiscountAmount() !== null)
                                            · cap {{ number_format($plan->maxDiscountAmount()) }}
                                        @else
                                            · no cap
                                        @endif
                                    </div>
                                </td>
                                <td class="cell-sub">
                                    @if ($plan->free_shipping)
                                        <span class="badge is-green">Free shipping</span>
                                    @endif
                                    <span class="badge is-gray">{{ $plan->points_multiplier }}× points</span>
                                    @if (! empty($plan->perks))
                                        <div class="cell-sub">{{ implode(' · ', $plan->perks) }}</div>
                                    @endif
                                </td>
                                <td class="num">
                                    {{ number_format($plan->current_subscriptions_count) }}
                                    <div class="cell-sub">{{ number_format($plan->total_subscriptions_count) }} total</div>
                                </td>
                                <td>
                                    @if ($plan->is_active)
                                        <span class="badge is-green">Active</span>
                                    @else
                                        <span class="badge is-gray">Paused</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="profile-actions">
                                        <a class="btn btn-sm" href="{{ route('admin.memberships.show', $plan) }}">View</a>
                                        <a class="btn btn-sm" href="{{ route('admin.memberships.edit', $plan) }}">Edit</a>
                                        <form method="POST" action="{{ route('admin.memberships.toggle', $plan) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">{{ $plan->is_active ? 'Pause' : 'Activate' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.memberships.duplicate', $plan) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Duplicate</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.memberships.move', $plan) }}">
                                            @csrf
                                            <input type="hidden" name="direction" value="up">
                                            <button class="btn btn-sm" type="submit" aria-label="Move {{ $plan->name }} up">↑</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.memberships.move', $plan) }}">
                                            @csrf
                                            <input type="hidden" name="direction" value="down">
                                            <button class="btn btn-sm" type="submit" aria-label="Move {{ $plan->name }} down">↓</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.memberships.destroy', $plan) }}" onsubmit="return confirm('Delete this plan?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="empty">No membership plans yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </form>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $plans])
        </div>
    </section>

    <script>
        (function () {
            var all = document.getElementById('plans-check-all');
            if (!all) { return; }
            all.addEventListener('change', function () {
                document.querySelectorAll('#plans-bulk input[name="ids[]"]').forEach(function (box) {
                    box.checked = all.checked;
                });
            });
        })();
    </script>
@endsection
