@extends('admin.layouts.app')

@section('title', 'Private deal #'.$deal->id)
@section('heading', 'PointBid')
@section('subheading', ($deal->listing?->title ?? 'Deleted listing').' · '.($deal->seller?->displayName() ?? 'Deleted seller').' → '.($deal->buyer?->displayName() ?? 'Deleted buyer'))

@section('content')
    @include('admin.pointbid.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Final price</span>
            <span class="stat-value">{{ $deal->final_price === null ? '—' : number_format((int) $deal->final_price) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($deal->currency) }} · hidden from the app until both sides confirm</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission</span>
            <span class="stat-value">{{ $deal->commission_amount === null ? '—' : number_format((int) $deal->commission_amount) }}</span>
            <span class="stat-hint">{{ number_format((int) $deal->commission_bps / 100, 2) }}%</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Confirmation</span>
            <span class="stat-value">{{ $deal->seller_confirmed_at ? 'Seller' : '—' }} {{ $deal->buyer_confirmed_at ? 'Buyer' : '' }}</span>
            <span class="stat-hint">Deadline {{ $deal->confirmation_deadline?->format('M j, H:i') ?? '—' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Opened</span>
            <span class="stat-value">{{ $deal->created_at?->format('M j') ?? '—' }}</span>
            <span class="stat-hint">{{ $deal->created_at?->format('Y H:i') ?? '' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        Deal #{{ $deal->id }}
                        @php
                            $badge = match ($deal->status) {
                                \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_CONFIRMED => 'is-green',
                                \App\Modules\PointBid\Models\PointBidPrivateTransaction::STATUS_AWAITING => 'is-amber',
                                default => 'is-gray',
                            };
                        @endphp
                        <span class="badge {{ $badge }}">{{ str_replace('_', ' ', ucfirst($deal->status)) }}</span>
                    </div>
                    <div class="profile-sub">
                        @if ($deal->listing)
                            <a href="{{ route('admin.marketplace.listings.show', $deal->marketplace_listing_id) }}">{{ $deal->listing->title }}</a>
                        @else
                            Listing deleted
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.pointbid.deals') }}">Back to deals</a>
                @if ($deal->auction)
                    <a class="btn" href="{{ route('admin.pointbid.auctions.show', $deal->auction) }}">Auction #{{ $deal->auction->id }}</a>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Seller</div>
                <div class="detail-value">
                    @if ($deal->seller)
                        <a href="{{ route('admin.users.show', $deal->seller_id) }}">{{ $deal->seller->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Buyer</div>
                <div class="detail-value">
                    @if ($deal->buyer)
                        <a href="{{ route('admin.users.show', $deal->buyer_id) }}">{{ $deal->buyer->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Source</div>
                <div class="detail-value">
                    @if ($deal->auction)
                        Ascending auction #{{ $deal->auction->id }}
                    @elseif ($deal->offer)
                        Sealed offer #{{ $deal->pointbid_private_offer_id }}
                    @else
                        —
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Seller confirmed</div>
                <div class="detail-value">{{ $deal->seller_confirmed_at?->format('M j, Y H:i') ?? 'Pending' }}</div>
            </div>
            <div>
                <div class="detail-label">Buyer confirmed</div>
                <div class="detail-value">{{ $deal->buyer_confirmed_at?->format('M j, Y H:i') ?? 'Pending' }}</div>
            </div>
            <div>
                <div class="detail-label">Confirmed</div>
                <div class="detail-value">{{ $deal->confirmed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Cancelled</div>
                <div class="detail-value">{{ $deal->cancelled_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Cancel reason</div>
                <div class="detail-value">{{ $deal->cancel_reason ?: '—' }}</div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Hidden-price ledger</h2>
            <span class="badge is-gray">{{ number_format($deal->ledgerEntries->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Kind</th>
                        <th class="num">Price</th>
                        <th>Recorded by</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deal->ledgerEntries as $entry)
                        <tr>
                            <td>
                                <span class="badge {{ $entry->kind === \App\Modules\PointBid\Models\PointBidHiddenPriceEntry::KIND_VOIDED ? 'is-gray' : 'is-green' }}">{{ ucfirst($entry->kind) }}</span>
                            </td>
                            <td class="num">{{ $entry->price === null ? '—' : \App\Modules\Wallet\Support\Money::format((int) $entry->price, $entry->currency) }}</td>
                            <td class="cell-sub">{{ $entry->recorded_by === null ? 'System' : '#'.$entry->recorded_by }}</td>
                            <td class="cell-sub">{{ $entry->created_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No ledger entries recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
