@extends('admin.layouts.app')

@section('title', 'Mingalarpar discounts')
@section('heading', 'Mingalarpar')
@section('subheading', 'Card tiers, partner overrides, market offers and membership benefits')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active tiers</span>
            <span class="stat-value">{{ number_format($stats['tiers']) }}</span>
            <span class="stat-hint">Card discount levels</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Active partners</span>
            <span class="stat-value">{{ number_format($stats['partners']) }}</span>
            <span class="stat-hint">With POS discounts</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Live offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">Published marketplace deals</span>
        </div>
        <div class="stat">
            <span class="stat-label">Membership plans</span>
            <span class="stat-value">{{ number_format($stats['plans']) }}</span>
            <span class="stat-hint">Atutu plans that unlock member offers</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Card tier discounts</h2>
            <a class="btn btn-sm" href="{{ route('admin.mingalarpar.settings') }}">Edit in settings</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Tier</th>
                        <th class="num">Discount</th>
                        <th class="num">Max discount</th>
                        <th class="num">Min spend</th>
                        <th class="num">Monthly limit</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($tiers as $tier)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <span class="badge" style="background: {{ $tier->color }}1a; color: {{ $tier->color }};">{{ $tier->name }}</span>
                                </div>
                                <div class="cell-sub">{{ $tier->key }} · rank {{ $tier->rank }}</div>
                            </td>
                            <td class="num">{{ (int) $tier->discount_percent }}%</td>
                            <td class="num">{{ $tier->max_discount === null ? 'No cap' : number_format((int) $tier->max_discount) }}</td>
                            <td class="num">{{ number_format((int) $tier->min_spend) }}</td>
                            <td class="num">{{ $tier->hasUnlimitedMonthlyUsage() ? 'Unlimited' : number_format((int) $tier->monthly_usage_limit) }}</td>
                            <td>
                                <span class="badge {{ $tier->is_active ? 'is-green' : 'is-gray' }}">{{ $tier->is_active ? 'Active' : 'Hidden' }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No tier discounts configured.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Partner overrides</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.index') }}">Overview</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Partner</th>
                        <th>Tier overrides</th>
                        <th class="num">Max discount</th>
                        <th class="num">Min spend</th>
                        <th>Limits</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($partners as $partner)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $partner->business?->name ?? 'Business #'.$partner->business_id }}</div>
                                <div class="cell-sub">{{ ucfirst($partner->status) }}</div>
                            </td>
                            <td>
                                @if (! empty($partner->tier_discounts))
                                    <div class="profile-actions">
                                        @foreach ($partner->tier_discounts as $tierKey => $percent)
                                            <span class="badge is-blue">{{ $tierKey }} {{ (int) $percent }}%</span>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="cell-sub">Uses tier defaults</span>
                                @endif
                            </td>
                            <td class="num">{{ $partner->max_discount === null ? 'Tier default' : number_format((int) $partner->max_discount) }}</td>
                            <td class="num">{{ number_format((int) $partner->min_spend) }}</td>
                            <td class="cell-sub">
                                {{ (int) $partner->daily_limit_per_user > 0 ? (int) $partner->daily_limit_per_user.'/day' : 'No daily cap' }}
                                ·
                                {{ (int) $partner->monthly_limit_per_user > 0 ? (int) $partner->monthly_limit_per_user.'/month' : 'No monthly cap' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No active partners.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Published market offers</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.offers') }}">All offers</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offer</th>
                        <th>Merchant</th>
                        <th>Discount</th>
                        <th class="num">Min spend</th>
                        <th class="num">Max discount</th>
                        <th>Rules</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offers as $offer)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.mingalarpar.offers.show', $offer) }}">{{ $offer->title }}</a>
                                </div>
                                <div class="cell-sub">{{ $offer->category?->name ?? 'Uncategorised' }}</div>
                            </td>
                            <td class="cell-sub">{{ $offer->merchant?->name ?? '—' }}</td>
                            <td>
                                <span class="badge is-green">
                                    @if ($offer->discount_type === \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT)
                                        {{ (int) $offer->discount_value }}%
                                    @elseif ($offer->discount_type === \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_FIXED)
                                        {{ \App\Modules\Wallet\Support\Money::format((int) $offer->discount_value, $currency) }}
                                    @else
                                        {{ ucfirst(str_replace('_', ' ', $offer->discount_type)) }}
                                    @endif
                                </span>
                            </td>
                            <td class="num">{{ number_format((int) $offer->min_spend) }}</td>
                            <td class="num">{{ $offer->max_discount === null ? 'No cap' : number_format((int) $offer->max_discount) }}</td>
                            <td class="cell-sub">
                                {{ $offer->requires_membership ? 'Members only' : 'Open to all' }}
                                · {{ $offer->per_member_limit === null ? 'No member cap' : $offer->per_member_limit.'/member' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No published offers yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Atutu membership plans</h2>
            <a class="btn btn-sm" href="{{ route('admin.memberships.index') }}">Manage memberships</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Plan</th>
                        <th class="num">Monthly</th>
                        <th class="num">Duration</th>
                        <th class="num">Discount</th>
                        <th class="num">Max discount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->name }}</div>
                                <div class="cell-sub">Tier level {{ $plan->tierLevel() }}</div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($plan->monthlyPrice(), $plan->currency) }}</td>
                            <td class="num">{{ $plan->duration_days }} days</td>
                            <td class="num">{{ (int) $plan->discount_percent }}%</td>
                            <td class="num">{{ $plan->maxDiscountAmount() === null ? 'No cap' : number_format($plan->maxDiscountAmount()) }}</td>
                            <td>
                                <span class="badge {{ $plan->is_active ? 'is-green' : 'is-gray' }}">{{ $plan->is_active ? 'Active' : 'Inactive' }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No active membership plans.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
