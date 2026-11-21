@extends('admin.layouts.app')

@section('title', 'Mingalarpar merchant')
@section('heading', 'Mingalarpar')
@section('subheading', 'Merchant profile, offers and redemption activity')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($stats['offers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['published']) }} published</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Redemptions</span>
            <span class="stat-value">{{ number_format($stats['completed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['redemptions']) }} total</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Card savings</span>
            <span class="stat-value">{{ number_format($stats['savings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} discounted</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Cardholders reached</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Unique redeemers</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">{{ $merchant->name }}</h2>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.merchants') }}">All merchants</a>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Slug</dt>
                    <dd class="mono">{{ $merchant->slug }}</dd>
                    <dt>Status</dt>
                    <dd>
                        <span class="badge {{ match ($merchant->status) {
                            'approved' => 'is-green',
                            'pending' => 'is-amber',
                            'suspended', 'rejected' => 'is-red',
                            default => 'is-gray',
                        } }}">{{ ucfirst($merchant->status) }}</span>
                    </dd>
                    <dt>Verification</dt>
                    <dd>
                        <span class="badge {{ $merchant->verification_status === 'verified' ? 'is-green' : 'is-gray' }}">
                            {{ ucfirst($merchant->verification_status) }}
                        </span>
                    </dd>
                    <dt>Owner</dt>
                    <dd>
                        {{ $merchant->owner?->displayName() ?? 'Unknown' }}
                        <div class="cell-sub mono">{{ $merchant->owner?->phone }}</div>
                    </dd>
                    <dt>Contact</dt>
                    <dd>
                        {{ $merchant->phone ?? '—' }}
                        <div class="cell-sub">{{ $merchant->email ?? 'No email' }}</div>
                    </dd>
                    <dt>Website</dt>
                    <dd>{{ $merchant->website ?? '—' }}</dd>
                    <dt>Joined</dt>
                    <dd>{{ $merchant->created_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Approved</dt>
                    <dd>{{ $merchant->approved_at?->format('M j, Y H:i') ?? 'Not approved' }}</dd>
                    @if ($merchant->review_note)
                        <dt>Review note</dt>
                        <dd>{{ $merchant->review_note }}</dd>
                    @endif
                </dl>

                @if ($merchant->description)
                    <p class="cell-sub" style="margin:18px 0 0;">{{ $merchant->description }}</p>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Review controls</h2>
                <span class="badge is-gray">Audit logged</span>
            </div>
            <div class="panel-body" style="display:grid;gap:14px;">
                <p class="cell-sub" style="margin:0;">
                    Approval publishes the merchant to cardholders. Suspending hides its offers from the catalogue immediately.
                </p>

                @if ($merchant->status === \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_PENDING)
                    <form method="POST" action="{{ route('admin.mingalarpar.merchants.approve', $merchant) }}">
                        @csrf
                        <button class="btn" type="submit">Approve merchant</button>
                    </form>
                @endif

                @if ($merchant->status === \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_APPROVED)
                    <form method="POST" action="{{ route('admin.mingalarpar.merchants.suspend', $merchant) }}" style="display:flex;gap:8px;flex-wrap:wrap;">
                        @csrf
                        <input class="input" name="note" maxlength="255" placeholder="Suspension note (optional)" style="flex:1;min-width:180px;">
                        <button class="btn btn-danger" type="submit">Suspend</button>
                    </form>
                @endif

                @if (in_array($merchant->status, [
                    \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_SUSPENDED,
                    \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_REJECTED,
                    \App\Modules\Mingalarpar\Models\MarketMerchant::STATUS_INACTIVE,
                ], true))
                    <form method="POST" action="{{ route('admin.mingalarpar.merchants.reactivate', $merchant) }}">
                        @csrf
                        <button class="btn" type="submit">Reactivate merchant</button>
                    </form>
                @endif

                <form method="POST" action="{{ route('admin.mingalarpar.merchants.reject', $merchant) }}" style="display:grid;gap:8px;">
                    @csrf
                    <label class="field-label" for="reject-note">Rejection note</label>
                    <textarea class="input" id="reject-note" name="note" maxlength="255" placeholder="Explain what the merchant must fix" required></textarea>
                    <button class="btn btn-muted" type="submit">Reject application</button>
                </form>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Locations</h2>
            <span class="badge is-gray">{{ number_format($merchant->locations->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Branch</th>
                        <th>Address</th>
                        <th>Contact</th>
                        <th>Coordinates</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($merchant->locations as $location)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $location->name }}</div>
                                @if ($location->is_primary)
                                    <span class="badge is-blue">Primary</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $location->address ?? '—' }}</td>                            <td class="cell-sub">{{ $location->phone ?? '—' }}</td>
                            <td class="cell-sub mono">
                                {{ $location->latitude !== null ? $location->latitude.','.$location->longitude : '—' }}
                            </td>
                            <td>
                                <span class="badge {{ $location->isActive() ? 'is-green' : 'is-gray' }}">
                                    {{ ucfirst($location->status) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No branches recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offers</h2>
            <a class="btn btn-sm" href="{{ route('admin.mingalarpar.offers', ['q' => $merchant->name]) }}">Filter all offers</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Offer</th>
                        <th>Category</th>
                        <th>Discount</th>
                        <th>Status</th>
                        <th class="num">Redemptions</th>
                        <th>Window</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($merchant->offers as $offer)
                        <tr>
                            <td>
                                <a class="cell-main" href="{{ route('admin.mingalarpar.offers.show', $offer) }}">{{ $offer->title }}</a>
                                <div class="cell-sub mono">{{ $offer->slug }}</div>
                            </td>
                            <td class="cell-sub">{{ $offer->category?->name ?? 'Uncategorised' }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::headline((string) $offer->discount_type) }} · {{ number_format((int) $offer->discount_value) }}</td>
                            <td>
                                <span class="badge {{ match ($offer->status) {
                                    'published' => 'is-green',
                                    'pending' => 'is-amber',
                                    'scheduled' => 'is-blue',
                                    'suspended' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($offer->status) }}</span>
                            </td>
                            <td class="num">{{ number_format($offer->redemptions_count) }}</td>
                            <td class="cell-sub">
                                {{ $offer->starts_at?->format('M j, Y') ?? 'Anytime' }}
                                →
                                {{ $offer->ends_at?->format('M j, Y') ?? 'Open' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">This merchant has not created any offers.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent redemptions</h2>
            <a class="btn btn-sm" href="{{ route('admin.mingalarpar.redemptions', ['q' => $merchant->name]) }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Cardholder</th>
                        <th>Offer</th>
                        <th class="num">Discount</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentRedemptions as $redemption)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.mingalarpar.redemptions.show', $redemption) }}">{{ $redemption->reference }}</a>
                            </td>
                            <td>
                                <div class="cell-main">{{ $redemption->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $redemption->user?->phone }}</div>
                            </td>
                            <td class="cell-sub">{{ $redemption->offer?->title ?? '—' }}</td>
                            <td class="num">{{ number_format((int) $redemption->discount_amount) }}</td>
                            <td>
                                <span class="badge {{ match ($redemption->status) {
                                    'completed' => 'is-green',
                                    'active' => 'is-blue',
                                    'voided' => 'is-red',
                                    default => 'is-gray',
                                } }}">{{ ucfirst($redemption->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $redemption->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No redemptions recorded yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
