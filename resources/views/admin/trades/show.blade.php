@extends('admin.layouts.app')

@section('title', 'Trade #'.$trade->id)
@section('heading', 'Trade')
@section('subheading', $trade->title.' · '.($trade->seller?->displayName() ?? 'Deleted member').' · posted '.$trade->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format($trade->views_count) }}</span>
            <span class="stat-hint">Listing visits</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Inquiries</span>
            <span class="stat-value">{{ number_format($trade->inquiries_count) }}</span>
            <span class="stat-hint">{{ number_format($trade->inquiries->where('status', 'pending')->count()) }} pending</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst($trade->status) }}</span>
            <span class="stat-hint">{{ $trade->is_featured ? 'Featured listing' : ucfirst($trade->trade_type) }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Price</span>
            <span class="stat-value">{{ $trade->price === null ? 'Open' : number_format($trade->price) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($trade->currency) }}{{ $trade->price === null ? ' · negotiable' : '' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $trade->title }}
                        @if ($trade->status === 'closed')
                            <span class="badge is-gray">Closed</span>
                        @elseif ($trade->status === 'paused')
                            <span class="badge is-amber">Paused</span>
                        @elseif ($trade->expires_at !== null && $trade->expires_at->isPast())
                            <span class="badge is-red">Expired</span>
                        @else
                            <span class="badge is-green">Active</span>
                        @endif
                        <span class="badge {{ $trade->intent === \App\Modules\Trade\Models\TradeListing::INTENT_OFFER ? 'is-blue' : 'is-amber' }}">{{ ucfirst($trade->intent) }}</span>
                        @if ($trade->is_featured)
                            <span class="badge is-violet">Featured</span>
                        @endif
                    </div>
                    <div class="profile-sub">{{ $trade->category }}{{ $trade->location ? ' · '.$trade->location : '' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.trades.index', ['intent' => $trade->intent]) }}">Back to {{ $trade->intent === \App\Modules\Trade\Models\TradeListing::INTENT_OFFER ? 'offers' : 'wants' }}</a>
                <form method="POST" action="{{ route('admin.trades.status', $trade) }}">
                    @csrf
                    @if ($trade->status === 'active')
                        <input type="hidden" name="status" value="paused">
                        <button class="btn" type="submit">Pause listing</button>
                    @else
                        <input type="hidden" name="status" value="active">
                        <button class="btn" type="submit">Activate listing</button>
                    @endif
                </form>
                @if ($trade->status !== 'closed')
                    <form method="POST" action="{{ route('admin.trades.status', $trade) }}">
                        @csrf
                        <input type="hidden" name="status" value="closed">
                        <button class="btn" type="submit">Close listing</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('admin.trades.feature', $trade) }}">
                    @csrf
                    <button class="btn" type="submit">{{ $trade->is_featured ? 'Unfeature' : 'Feature' }}</button>
                </form>
                <form method="POST" action="{{ route('admin.trades.destroy', $trade) }}" onsubmit="return confirm('Delete this trade listing and all its inquiries?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-danger" type="submit">Delete</button>
                </form>
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Seller</div>
                <div class="detail-value">
                    @if ($trade->seller)
                        <a href="{{ route('admin.users.show', $trade->user_id) }}">{{ $trade->seller->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Trade type</div>
                <div class="detail-value">{{ $trade->trade_type === 'b2b' ? 'B2B wholesale' : ($trade->trade_type === 'b2c' ? 'B2C retail' : 'Marketplace') }}</div>
            </div>
            <div>
                <div class="detail-label">Intent</div>
                <div class="detail-value">{{ $trade->intent === 'want' ? 'Wanted' : 'Selling' }}</div>
            </div>
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ ucfirst($trade->category) }}</div>
            </div>
            <div>
                <div class="detail-label">Price</div>
                <div class="detail-value">{{ $trade->price === null ? 'Negotiable' : \App\Modules\Wallet\Support\Money::format($trade->price, $trade->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Quantity</div>
                <div class="detail-value">{{ $trade->quantity === null ? '—' : number_format($trade->quantity).($trade->unit ? ' '.$trade->unit : '') }}</div>
            </div>
            <div>
                <div class="detail-label">Minimum order</div>
                <div class="detail-value">{{ $trade->min_order === null ? '—' : number_format($trade->min_order) }}</div>
            </div>
            <div>
                <div class="detail-label">Location</div>
                <div class="detail-value">{{ $trade->location ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Views</div>
                <div class="detail-value">{{ number_format($trade->views_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Inquiries</div>
                <div class="detail-value">{{ number_format($trade->inquiries_count) }}</div>
            </div>
            <div>
                <div class="detail-label">Expires</div>
                <div class="detail-value">{{ $trade->expires_at?->format('M j, Y H:i') ?? 'No deadline' }}</div>
            </div>
            <div>
                <div class="detail-label">Contact</div>
                <div class="detail-value">{{ $trade->contact_email ?: '—' }}{{ $trade->contact_phone ? ' · '.$trade->contact_phone : '' }}</div>
            </div>
            <div>
                <div class="detail-label">Slug</div>
                <div class="detail-value mono">{{ $trade->slug }}</div>
            </div>
            <div>
                <div class="detail-label">Image</div>
                <div class="detail-value">
                    @if ($trade->image_url)
                        <a href="{{ $trade->image_url }}" target="_blank" rel="noopener noreferrer">Open image</a>
                    @else
                        —
                    @endif
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Description</h2>
        </div>
        <div class="panel-body">
            <p style="white-space: pre-wrap; margin: 0;">{{ $trade->description ?: 'No description.' }}</p>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Inquiries</h2>
            <span class="badge is-gray">{{ number_format($trade->inquiries->count()) }}</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Buyer</th>
                        <th>Message</th>
                        <th>Quantity</th>
                        <th>Offer</th>
                        <th>Status</th>
                        <th>Received</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($trade->inquiries as $inquiry)
                        <tr>
                            <td>
                                @if ($inquiry->buyer)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $inquiry->user_id) }}">{{ $inquiry->buyer->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $inquiry->buyer->email }}</div>
                                @else
                                    <span class="badge is-gray">Deleted member</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($inquiry->message, 120) }}</td>
                            <td class="num">{{ $inquiry->quantity === null ? '—' : number_format($inquiry->quantity) }}</td>
                            <td class="num">{{ $inquiry->offered_price === null ? '—' : \App\Modules\Wallet\Support\Money::format($inquiry->offered_price, $trade->currency) }}</td>
                            <td>
                                @php
                                    $inquiryBadge = match ($inquiry->status) {
                                        'accepted' => 'is-green',
                                        'declined' => 'is-red',
                                        'closed' => 'is-gray',
                                        default => 'is-amber',
                                    };
                                @endphp
                                <span class="badge {{ $inquiryBadge }}">{{ ucfirst($inquiry->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $inquiry->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No inquiries yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
