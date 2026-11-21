@extends('admin.layouts.app')

@section('title', 'HireMe '.$serviceRequest->code)
@section('heading', 'HireMe')
@section('subheading', $serviceRequest->code.' · '.ucfirst(str_replace('_', ' ', $serviceRequest->status)).' · '.$serviceRequest->created_at?->format('M j, Y H:i'))

@section('content')
    @include('admin.hireme.partials.tabs')

    <div class="stat-grid">
        <div class="stat {{ $serviceRequest->status === 'completed' ? 'is-green' : ($serviceRequest->status === 'cancelled' ? 'is-red' : 'is-amber') }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst(str_replace('_', ' ', $serviceRequest->status)) }}</span>
            <span class="stat-hint">{{ ucfirst($serviceRequest->urgency) }} · {{ ucfirst(str_replace('_', ' ', $serviceRequest->job_type)) }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Offers</span>
            <span class="stat-value">{{ number_format($serviceRequest->offers->count()) }}</span>
            <span class="stat-hint">{{ number_format($serviceRequest->bids->count()) }} bids placed</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Agreed amount</span>
            <span class="stat-value">{{ number_format($serviceRequest->agreed_amount ?? $serviceRequest->budget_max ?? 0) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($serviceRequest->currency) }} · {{ $serviceRequest->payment_status }}</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Sessions</span>
            <span class="stat-value">{{ number_format($serviceRequest->sessions_total) }}</span>
            <span class="stat-hint">{{ number_format($serviceRequest->sessions_settled) }} settled</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Job</h2>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.requests.index') }}">Back to requests</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.offers.index', ['q' => $serviceRequest->code]) }}">Offers</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.sessions.index', ['request' => $serviceRequest->code]) }}">Sessions</a>
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index', ['q' => $serviceRequest->code]) }}">Invoices</a>
                @if ($serviceRequest->conversation_id)
                    <a class="btn btn-sm" href="{{ route('admin.conversations.show', $serviceRequest->conversation_id) }}">Conversation</a>
                @endif
                <a class="btn btn-sm" href="{{ route('admin.users.show', $serviceRequest->customer_id) }}">Customer account</a>
                @if ($serviceRequest->professional_id)
                    <a class="btn btn-sm" href="{{ route('admin.users.show', $serviceRequest->professional_id) }}">Professional account</a>
                @endif
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Title</th>
                        <td colspan="3">{{ $serviceRequest->title }}</td>
                    </tr>
                    <tr>
                        <th>Customer</th>
                        <td>
                            <div class="cell-main">{{ $serviceRequest->customer?->displayName() ?? 'Deleted customer' }}</div>
                            <div class="cell-sub mono">{{ $serviceRequest->customer?->phone }}</div>
                        </td>
                        <th>Professional</th>
                        <td>
                            @if ($serviceRequest->professional)
                                <div class="cell-main">{{ $serviceRequest->professional->displayName() }}</div>
                                <div class="cell-sub mono">{{ $serviceRequest->professional->phone }}</div>
                            @else
                                <span class="cell-sub">No professional assigned</span>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <th>Profession</th>
                        <td>{{ ucfirst(str_replace('_', ' ', $serviceRequest->profession)) }}</td>
                        <th>Urgency</th>
                        <td>{{ ucfirst($serviceRequest->urgency) }}</td>
                    </tr>
                    <tr>
                        <th>Budget</th>
                        <td>
                            {{ ucfirst($serviceRequest->budget_type) }} ·
                            {{ number_format($serviceRequest->budget_min) }}–{{ number_format($serviceRequest->budget_max) }}
                            {{ \App\Modules\Wallet\Support\Money::label($serviceRequest->currency) }}
                        </td>
                        <th>Agreed amount</th>
                        <td>{{ $serviceRequest->agreed_amount ? \App\Modules\Wallet\Support\Money::format($serviceRequest->agreed_amount, $serviceRequest->currency) : '—' }}</td>
                    </tr>
                    <tr>
                        <th>Job type</th>
                        <td>{{ $serviceRequest->job_type ? ucfirst(str_replace('_', ' ', $serviceRequest->job_type)) : '—' }}</td>
                        <th>Payment timing</th>
                        <td>{{ $serviceRequest->payment_timing ? ucfirst($serviceRequest->payment_timing) : '—' }}</td>
                    </tr>
                    <tr>
                        <th>Sessions</th>
                        <td>{{ (int) $serviceRequest->sessions_settled }} settled of {{ (int) $serviceRequest->sessions_total }} total</td>
                        <th>Scheduled</th>
                        <td>{{ $serviceRequest->scheduled_at?->format('M j, Y H:i') ?? '—' }}</td>
                    </tr>
                    <tr>
                        <th>Status</th>
                        <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $serviceRequest->status)) }}</span></td>
                        <th>Payment</th>
                        <td>
                            <span class="badge {{ $serviceRequest->payment_status === 'paid' ? 'is-green' : ($serviceRequest->payment_status === 'held' ? 'is-amber' : 'is-gray') }}">
                                {{ ucfirst($serviceRequest->payment_status) }}
                            </span>
                        </td>
                    </tr>
                    <tr>
                        <th>Location</th>
                        <td>
                            {{ $serviceRequest->address }}
                            <div class="cell-sub mono">
                                @if ($serviceRequest->latitude !== null && $serviceRequest->longitude !== null)
                                    {{ number_format((float) $serviceRequest->latitude, 5) }}, {{ number_format((float) $serviceRequest->longitude, 5) }}
                                @else
                                    No GPS pin
                                @endif
                            </div>
                        </td>
                        <th>Bidding closes</th>
                        <td>{{ $serviceRequest->bidding_closes_at?->format('M j, Y H:i') ?? '—' }}</td>
                    </tr>
                    @if ($serviceRequest->cancelled_at)
                        <tr>
                            <th>Cancelled</th>
                            <td>
                                {{ $serviceRequest->cancelled_at->format('M j, Y H:i') }}
                                <div class="cell-sub">By {{ $serviceRequest->cancelled_by }} · {{ $serviceRequest->cancellation_reason }}</div>
                            </td>
                            <th>Completed</th>
                            <td>{{ $serviceRequest->completed_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @else
                        <tr>
                            <th>Started</th>
                            <td>{{ $serviceRequest->started_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <th>Completed</th>
                            <td>{{ $serviceRequest->completed_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th>Description</th>
                        <td colspan="3">{{ $serviceRequest->description }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offers</h2>
            <span class="cell-sub">{{ $serviceRequest->offers->count() }} total</span>
        </div>
        @if ($serviceRequest->offers->isNotEmpty())
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Offer</th>
                            <th>Offered by</th>
                            <th>Professional</th>
                            <th class="num">Total</th>
                            <th class="num">Sessions</th>
                            <th>Plan</th>
                            <th>Status</th>
                            <th>Expires</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($serviceRequest->offers as $offer)
                            <tr>
                                <td>
                                    <a class="mono" href="{{ route('admin.hireme.offers.show', $offer) }}">Offer #{{ $offer->id }}</a>
                                    @if ($serviceRequest->accepted_offer_id === $offer->id)
                                        <div class="cell-sub">Accepted offer</div>
                                    @endif
                                </td>
                                <td class="cell-sub">{{ ucfirst($offer->offered_by) }}</td>
                                <td>
                                    {{ $offer->professional?->displayName() ?? '—' }}
                                    <div class="cell-sub">{{ $offer->profile?->profession ? ucfirst(str_replace('_', ' ', $offer->profile->profession)) : '' }}</div>
                                </td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($offer->total_amount, $offer->currency) }}</td>
                                <td class="num">{{ $offer->sessions_count ?: '—' }}</td>
                                <td class="cell-sub">{{ $offer->settlement_plan ? ucfirst(str_replace('_', ' ', $offer->settlement_plan)) : '—' }}</td>
                                <td>
                                    <span class="badge {{ $offer->status === 'accepted' ? 'is-green' : ($offer->status === 'pending' ? 'is-amber' : 'is-gray') }}">
                                        {{ ucfirst($offer->status) }}
                                    </span>
                                </td>
                                <td class="cell-sub">{{ $offer->expires_at?->format('M j, H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="empty" style="padding:18px;">No offers have been exchanged on this request.</p>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Bids</h2>
            <span class="cell-sub">{{ $serviceRequest->bids->count() }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Professional</th>
                        <th class="num">Amount</th>
                        <th class="num">ETA</th>
                        <th>Message</th>
                        <th>Status</th>
                        <th>Placed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($serviceRequest->bids as $bid)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $bid->professional?->displayName() ?? 'Deleted professional' }}</div>
                                <div class="cell-sub">
                                    {{ $bid->profile ? ucfirst(str_replace('_', ' ', $bid->profile->profession)) : 'No profile' }}
                                    @if ($bid->profile?->license_number)
                                        · {{ $bid->profile->license_number }}
                                    @endif
                                </div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($bid->amount, $bid->currency) }}</td>
                            <td class="num">{{ $bid->eta_minutes ? $bid->eta_minutes.' min' : '—' }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $bid->message, 90) ?: '—' }}</td>
                            <td>
                                <span class="badge {{ $bid->status === 'accepted' ? 'is-green' : ($bid->status === 'pending' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($bid->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $bid->created_at?->format('M j, H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No bids were placed on this request.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoices</h2>
            <span class="cell-sub">
                {{ $serviceRequest->invoices->count() }} issued ·
                {{ $serviceRequest->invoices->where('status', \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID)->count() }} paid
            </span>
        </div>
        @if ($serviceRequest->invoices->isNotEmpty())
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Status</th>
                            <th>Commission</th>
                            <th class="num">Subtotal</th>
                            <th class="num">Platform fee</th>
                            <th class="num">Total</th>
                            <th class="num">Payout</th>
                            <th>Sessions</th>
                            <th>Paid</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($serviceRequest->invoices as $invoice)
                            @php
                                $invoiceBadge = match ($invoice->status) {
                                    \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID => 'is-green',
                                    \App\Modules\HireMe\Models\HireInvoice::STATUS_PAYMENT_SENT => 'is-amber',
                                    \App\Modules\HireMe\Models\HireInvoice::STATUS_OVERDUE,
                                    \App\Modules\HireMe\Models\HireInvoice::STATUS_DISPUTED => 'is-red',
                                    default => 'is-gray',
                                };
                                $commissionBadge = match ($invoice->commission_status) {
                                    \App\Modules\HireMe\Models\HireInvoice::COMMISSION_COLLECTED => 'is-green',
                                    \App\Modules\HireMe\Models\HireInvoice::COMMISSION_PENDING => 'is-amber',
                                    default => 'is-gray',
                                };
                            @endphp
                            <tr>
                                <td>
                                    <a class="mono" href="{{ route('admin.hireme.invoices.show', $invoice) }}">{{ $invoice->number }}</a>
                                    <div class="cell-sub">#{{ $invoice->sequence }} · {{ $invoice->settlement_plan ? ucfirst(str_replace('_', ' ', $invoice->settlement_plan)) : '—' }}</div>
                                </td>
                                <td><span class="badge {{ $invoiceBadge }}">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></td>
                                <td>
                                    <span class="badge {{ $commissionBadge }}">{{ ucfirst($invoice->commission_status) }}</span>
                                    <div class="cell-sub">{{ number_format($invoice->commission_bps / 100, 2) }}%</div>
                                </td>
                                <td class="num">{{ number_format($invoice->subtotal) }}</td>
                                <td class="num">{{ number_format($invoice->platform_fee) }}</td>
                                <td class="num">{{ number_format($invoice->total) }}</td>
                                <td class="num">{{ number_format($invoice->professional_payout) }}</td>
                                <td class="cell-sub">
                                    {{ $invoice->sessions->sortBy('sequence')->map(fn ($session) => '#'.$session->sequence)->join(', ') ?: '—' }}
                                </td>
                                <td class="cell-sub">{{ $invoice->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="cell-sub" style="padding:0 18px 18px;">Totals on the dashboard count only paid invoices; issued, sent and overdue invoices are outstanding.</p>
        @else
            <p class="empty" style="padding:18px;">No invoice has been issued yet. Invoices appear after the customer approves completed work.</p>
        @endif
    </section>

    @if ($serviceRequest->sessions->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Sessions</h2>
                <span class="cell-sub">{{ $serviceRequest->sessions->count() }} total</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Scheduled</th>
                            <th>Status</th>
                            <th class="num">Hours</th>
                            <th class="num">Amount</th>
                            <th class="num">Rework</th>
                            <th>Settled</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($serviceRequest->sessions as $session)
                            <tr>
                                <td><a class="mono" href="{{ route('admin.hireme.sessions.show', $session) }}">#{{ $session->sequence }}</a></td>
                                <td class="cell-sub">{{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</td>
                                <td>
                                    <span class="badge {{ $session->isSettled() ? 'is-green' : ($session->status === 'in_progress' ? 'is-blue' : 'is-gray') }}">
                                        {{ ucfirst(str_replace('_', ' ', $session->status)) }}
                                    </span>
                                </td>
                                <td class="num">{{ $session->hours_worked !== null ? number_format($session->hours_worked, 2) : '—' }}</td>
                                <td class="num">{{ $session->amount !== null ? number_format($session->amount) : '—' }}</td>
                                <td class="num">{{ (int) $session->rework_count }}</td>
                                <td class="cell-sub">{{ $session->settled_at?->format('M j, Y H:i') ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reviews</h2>
            <span class="cell-sub">{{ $serviceRequest->reviews->count() }} total</span>
        </div>
        @if ($serviceRequest->reviews->isNotEmpty())
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Rating</th>
                            <th>Customer</th>
                            <th>Invoice</th>
                            <th>Visibility</th>
                            <th>Tags</th>
                            <th>Comment</th>
                            <th>Reply</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($serviceRequest->reviews as $review)
                            <tr>
                                <td>
                                    <a href="{{ route('admin.hireme.reviews.show', $review) }}">
                                        <span class="badge {{ $review->rating >= 4 ? 'is-green' : ($review->rating >= 3 ? 'is-amber' : 'is-red') }}">{{ $review->rating }} / 5</span>
                                    </a>
                                </td>
                                <td>{{ $review->customer?->displayName() ?? 'Deleted customer' }}</td>
                                <td class="mono">{{ $review->invoice?->number ?? '—' }}</td>
                                <td>
                                    <span class="badge {{ $review->isHidden() ? 'is-red' : 'is-green' }}">{{ $review->isHidden() ? 'Hidden' : 'Visible' }}</span>
                                </td>
                                <td class="cell-sub">{{ is_array($review->tags) && $review->tags !== [] ? implode(', ', $review->tags) : '—' }}</td>
                                <td class="cell-sub">{{ $review->comment ?: '—' }}</td>
                                <td class="cell-sub">{{ $review->professional_reply ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="empty" style="padding:18px;">No review yet.</p>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Timeline</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Event</th>
                        <th>Actor</th>
                        <th>Message</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($serviceRequest->events->sortByDesc('id') as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, Y H:i') }}</td>
                            <td class="mono">
                                {{ $event->type }}
                                @if ($event->session)
                                    <div class="cell-sub"><a href="{{ route('admin.hireme.sessions.show', $event->session) }}">Session #{{ $event->session->sequence }}</a></div>
                                @endif
                            </td>
                            <td>{{ $event->actor?->displayName() ?? 'System' }}</td>
                            <td class="cell-sub">{{ $event->message }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
