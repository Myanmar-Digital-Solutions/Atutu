@extends('merchant.layouts.app')

@section('title', 'Dashboard')
@section('heading', $merchant->name)
@section('subheading', 'Mingalarpar partner dashboard')

@section('content')
    @php
        $currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK'));
        $statusTone = match ($merchant->status) {
            'approved' => 'is-green',
            'pending' => 'is-amber',
            'suspended', 'rejected' => 'is-red',
            default => 'is-gray',
        };
    @endphp

    @if ($merchant->status !== 'approved')
        <div class="flash {{ $merchant->status === 'pending' ? '' : 'is-error' }}" role="status">
            @switch($merchant->status)
                @case('pending')
                    Your merchant account is awaiting Atutu approval. Offers stay hidden from cardholders until it is approved.
                    @break
                @case('rejected')
                    Your merchant application was not approved{{ $merchant->review_note ? ': '.$merchant->review_note : '.' }}
                    @break
                @case('suspended')
                    Your merchant account is suspended. Existing offers are hidden from cardholders.
                    @break
                @default
                    Your merchant account is inactive. Contact Atutu support to reactivate it.
            @endswitch
        </div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Published offers</span>
            <span class="stat-value">{{ number_format($stats['offers']['published']) }}</span>
            <span class="stat-hint">{{ number_format($stats['offers']['total']) }} offers · {{ number_format($stats['offers']['pending']) }} pending review</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Completed redemptions</span>
            <span class="stat-value">{{ number_format($stats['redemptions']['completed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['redemptions']['active']) }} open coupons</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Cardholders served</span>
            <span class="stat-value">{{ number_format($stats['redemptions']['unique_members']) }}</span>
            <span class="stat-hint">{{ number_format($stats['redemptions']['total']) }} total redemptions</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Savings given (30 days)</span>
            <span class="stat-value">{{ number_format($stats['savings']['last_30_days']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} · {{ number_format($stats['savings']['total']) }} all time</span>
        </div>
        <div class="stat">
            <span class="stat-label">Locations</span>
            <span class="stat-value">{{ number_format($merchant->locations_count) }}</span>
            <span class="stat-hint">{{ number_format($merchant->offers_count) }} offers on file</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Redemptions per day</h2>
                <span class="badge is-gray">Last 30 days</span>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Completed redemptions in the last 30 days'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Your top offers</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $topOffers])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Merchant profile</h2>
                <span class="badge {{ $statusTone }}">{{ ucfirst($merchant->status) }}</span>
            </div>
            <div class="panel-body">
                <dl style="display:grid;grid-template-columns:auto 1fr;gap:10px 18px;align-items:baseline;">
                    <dt class="cell-sub">Contact</dt>
                    <dd>{{ $merchant->phone ?? $merchant->owner?->phone ?? '—' }}</dd>
                    <dt class="cell-sub">Email</dt>
                    <dd>{{ $merchant->email ?? $merchant->owner?->email ?? '—' }}</dd>
                    <dt class="cell-sub">Website</dt>
                    <dd>{{ $merchant->website ?? '—' }}</dd>
                    <dt class="cell-sub">Verification</dt>
                    <dd>
                        <span class="badge {{ $merchant->verification_status === 'verified' ? 'is-green' : 'is-gray' }}">
                            {{ ucfirst($merchant->verification_status) }}
                        </span>
                    </dd>
                    <dt class="cell-sub">Joined</dt>
                    <dd>{{ $merchant->created_at?->format('M j, Y') ?? '—' }}</dd>
                </dl>
                @if ($merchant->description)
                    <p class="cell-sub" style="margin-top:12px;">{{ $merchant->description }}</p>
                @endif
            </div>
        </section>

        <section class="panel" id="locations">
            <div class="panel-head">
                <h2 class="panel-title">Locations</h2>
                <span class="badge is-gray">{{ number_format($locations->count()) }}</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Location</th>
                            <th>Address</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($locations as $location)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        {{ $location->name }}
                                        @if ($location->is_primary)
                                            <span class="badge is-blue">Primary</span>
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ $location->phone }}</div>
                                </td>
                                <td class="cell-sub">
                                    {{ $location->address ?? '—' }}
                                    @if ($location->city)
                                        <div class="cell-sub">{{ $location->city }}{{ $location->township ? ' · '.$location->township : '' }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $location->status === 'active' ? 'is-green' : 'is-gray' }}">
                                        {{ ucfirst($location->status) }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">No locations added yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel" id="offers">
        <div class="panel-head">
            <h2 class="panel-title">Offers</h2>
            <div style="display:flex;align-items:center;gap:9px;">
                <span class="badge is-gray">{{ number_format($stats['offers']['total']) }} total</span>
                <a class="btn btn-sm" href="{{ route('merchant.offers.create') }}">New offer</a>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offer</th>
                        <th>Category</th>
                        <th>Discount</th>
                        <th class="num">Min spend</th>
                        <th>Status</th>
                        <th class="num">Redemptions</th>
                        <th>Window</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offers as $offer)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $offer->title }}</div>
                                <div class="cell-sub mono">{{ $offer->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $offer->category?->name ?? 'Uncategorised' }}</td>
                            <td>
                                {{ $offer->discount_type === \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT
                                    ? $offer->discount_value.'%'
                                    : ($offer->discount_type === \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_FIXED
                                        ? \App\Modules\Wallet\Support\Money::format((int) $offer->discount_value, $currency)
                                        : \Illuminate\Support\Str::headline((string) $offer->discount_type)) }}
                            </td>
                            <td class="num">{{ number_format((int) $offer->min_spend) }}</td>
                            <td>
                                <span class="badge {{ match ($offer->status) {
                                    'published' => 'is-green',
                                    'pending' => 'is-amber',
                                    'scheduled' => 'is-blue',
                                    'suspended' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($offer->status) }}</span>
                                @if ($offer->review_note)
                                    <div class="cell-sub">{{ \Illuminate\Support\Str::limit($offer->review_note, 40) }}</div>
                                @endif
                            </td>
                            <td class="num">{{ number_format($offer->redemptions_count) }}</td>
                            <td class="cell-sub">
                                {{ $offer->starts_at?->format('M j, Y') ?? 'Anytime' }}
                                →
                                {{ $offer->ends_at?->format('M j, Y') ?? 'Open' }}
                            </td>
                            <td>
                                <div style="display:flex;align-items:center;gap:6px;">
                                    @if ($offer->status !== \App\Modules\Mingalarpar\Models\MarketOffer::STATUS_ARCHIVED)
                                        <a class="btn btn-sm btn-muted" href="{{ route('merchant.offers.edit', $offer) }}">Edit</a>
                                    @endif
                                    @if ($offer->status === \App\Modules\Mingalarpar\Models\MarketOffer::STATUS_DRAFT)
                                        <form method="POST" action="{{ route('merchant.offers.submit', $offer) }}">
                                            @csrf
                                            <button class="btn btn-sm" type="submit">Submit for review</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No offers yet. Create your first offer and submit it for review.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $offers])
        </div>
    </section>

    <section class="panel" id="redemptions">
        <div class="panel-head">
            <h2 class="panel-title">Recent redemptions</h2>
            <span class="badge is-gray">{{ number_format($stats['redemptions']['completed']) }} completed</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Cardholder</th>
                        <th>Offer</th>
                        <th class="num">Bill</th>
                        <th class="num">Discount</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($redemptions as $redemption)
                        <tr>
                            <td>
                                <div class="mono">{{ $redemption->reference }}</div>
                                <div class="cell-sub">{{ $redemption->tier_name }} tier</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $redemption->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $redemption->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $redemption->offer?->title ?? '—' }}</td>
                            <td class="num">{{ $redemption->bill_amount !== null ? number_format((int) $redemption->bill_amount) : '—' }}</td>
                            <td class="num">{{ number_format((int) $redemption->discount_amount) }}</td>
                            <td>
                                <span class="badge {{ match ($redemption->status) {
                                    'completed' => 'is-green',
                                    'active' => 'is-blue',
                                    'pending' => 'is-amber',
                                    'voided' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($redemption->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $redemption->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No redemptions yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
