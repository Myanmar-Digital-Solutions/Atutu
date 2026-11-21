@extends('admin.layouts.app')

@section('title', 'Mingalarpar offer')
@section('heading', 'Mingalarpar')
@section('subheading', 'Offer review, terms and redemption activity')

@section('content')
    @php($currency = \App\Modules\Wallet\Support\Money::label((string) config('mingalarpar.currency', 'MMK')))

    @include('admin.mingalarpar.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Redemptions</span>
            <span class="stat-value">{{ number_format($stats['redemptions']) }}</span>
            <span class="stat-hint">All statuses</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Favorites</span>
            <span class="stat-value">{{ number_format($stats['favorites']) }}</span>
            <span class="stat-hint">Cardholders who saved it</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Coupons</span>
            <span class="stat-value">{{ number_format($stats['coupons']) }}</span>
            <span class="stat-hint">Issued to cardholders</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Card savings</span>
            <span class="stat-value">{{ number_format($stats['savings']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} discounted</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">{{ $offer->title }}</h2>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.mingalarpar.offers') }}">All offers</a>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Slug</dt>
                    <dd class="mono">{{ $offer->slug }}</dd>
                    <dt>Merchant</dt>
                    <dd>
                        @if ($offer->merchant)
                            <a href="{{ route('admin.mingalarpar.merchants.show', $offer->merchant) }}">{{ $offer->merchant->name }}</a>
                            <div class="cell-sub">{{ ucfirst($offer->merchant->status) }}</div>
                        @else
                            Deleted merchant
                        @endif
                    </dd>
                    <dt>Category</dt>
                    <dd>{{ $offer->category?->name ?? 'Uncategorised' }}</dd>
                    <dt>Discount</dt>
                    <dd>
                        {{ \Illuminate\Support\Str::headline((string) $offer->discount_type) }} · {{ number_format((int) $offer->discount_value) }}
                        @if ($offer->discount_type === \App\Modules\Mingalarpar\Models\MarketOffer::DISCOUNT_PERCENT)
                            %
                        @endif
                    </dd>
                    <dt>Min spend</dt>
                    <dd>{{ \App\Modules\Wallet\Support\Money::format((int) $offer->min_spend, $currency) }}</dd>
                    <dt>Max discount</dt>
                    <dd>{{ $offer->max_discount !== null ? \App\Modules\Wallet\Support\Money::format((int) $offer->max_discount, $currency) : 'No cap' }}</dd>
                    <dt>Method</dt>
                    <dd>{{ \Illuminate\Support\Str::headline((string) $offer->redemption_method) }}</dd>
                    <dt>Limits</dt>
                    <dd>
                        {{ $offer->per_member_limit > 0 ? number_format($offer->per_member_limit).' per cardholder' : 'Unlimited per cardholder' }}
                        <div class="cell-sub">
                            {{ $offer->max_redemptions !== null ? number_format($offer->max_redemptions).' total' : 'No total cap' }}
                            @if ($offer->requires_membership)
                                · card required (tier rank {{ number_format($offer->min_tier_rank) }}+)
                            @endif
                        </div>
                    </dd>
                    <dt>Window</dt>
                    <dd>
                        {{ $offer->starts_at?->format('M j, Y H:i') ?? 'Anytime' }}
                        →
                        {{ $offer->ends_at?->format('M j, Y H:i') ?? 'Open' }}
                    </dd>
                    <dt>Status</dt>
                    <dd>
                        <span class="badge {{ match ($offer->status) {
                            'published' => 'is-green',
                            'pending' => 'is-amber',
                            'scheduled' => 'is-blue',
                            'suspended' => 'is-red',
                            default => 'is-gray',
                        } }}">{{ ucfirst($offer->status) }}</span>
                        @if ($offer->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                    </dd>
                    <dt>Reviewed</dt>
                    <dd>
                        {{ $offer->reviewed_at?->format('M j, Y H:i') ?? 'Not reviewed' }}
                        @if ($offer->review_note)
                            <div class="cell-sub">{{ $offer->review_note }}</div>
                        @endif
                    </dd>
                </dl>

                @if ($offer->description)
                    <p class="cell-sub" style="margin:18px 0 0;">{{ $offer->description }}</p>
                @endif

                @if ($offer->terms)
                    <div style="margin-top:14px;">
                        <div class="detail-label">Terms</div>
                        <div class="cell-sub" style="margin-top:4px;">{{ $offer->terms }}</div>
                    </div>
                @endif

                @if ($offer->locations->isNotEmpty())
                    <div style="margin-top:14px;">
                        <div class="detail-label">Available at</div>
                        <div class="pill-row" style="margin-top:6px;">
                            @foreach ($offer->locations as $location)
                                <span class="badge is-gray">{{ $location->name }}</span>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($offer->media->isNotEmpty())
                    <div style="margin-top:14px;">
                        <div class="detail-label">Media</div>
                        <div class="pill-row" style="margin-top:6px;">
                            @foreach ($offer->media as $media)
                                <a class="badge is-blue" href="{{ $media->url }}" target="_blank" rel="noopener">{{ $media->alt ?? \Illuminate\Support\Str::upper($media->type) }}</a>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Moderation</h2>
                <span class="badge is-gray">Audit logged</span>
            </div>
            <div class="panel-body" style="display:grid;gap:14px;">
                <p class="cell-sub" style="margin:0;">
                    Approving publishes a scheduled or live offer. Rejecting returns it to the merchant as a draft.
                </p>

                <form method="POST" action="{{ route('admin.mingalarpar.offers.review', $offer) }}">
                    @csrf
                    <input type="hidden" name="action" value="approve">
                    <button class="btn" type="submit">Approve &amp; publish</button>
                </form>

                <form method="POST" action="{{ route('admin.mingalarpar.offers.review', $offer) }}" style="display:grid;gap:8px;">
                    @csrf
                    <input type="hidden" name="action" value="reject">
                    <label class="field-label" for="reject-note">Rejection note</label>
                    <textarea class="input" id="reject-note" name="note" maxlength="255" placeholder="Explain what the merchant must change" required></textarea>
                    <button class="btn btn-muted" type="submit">Reject to draft</button>
                </form>

                <form method="POST" action="{{ route('admin.mingalarpar.offers.review', $offer) }}" style="display:flex;gap:8px;flex-wrap:wrap;">
                    @csrf
                    <input type="hidden" name="action" value="suspend">
                    <input class="input" name="note" maxlength="255" placeholder="Suspension note (optional)" style="flex:1;min-width:180px;">
                    <button class="btn btn-danger" type="submit">Suspend</button>
                </form>

                <form method="POST" action="{{ route('admin.mingalarpar.offers.feature', $offer) }}">
                    @csrf
                    <button class="btn btn-muted" type="submit">{{ $offer->is_featured ? 'Remove from featured' : 'Feature offer' }}</button>
                </form>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent redemptions</h2>
            <a class="btn btn-sm" href="{{ route('admin.mingalarpar.redemptions', ['q' => $offer->title]) }}">View all</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Cardholder</th>
                        <th class="num">Bill</th>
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
                            <td class="num">{{ number_format((int) $redemption->bill_amount) }}</td>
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
                            <td colspan="6" class="empty">No redemptions for this offer yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
