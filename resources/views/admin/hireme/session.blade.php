@extends('admin.layouts.app')

@section('title', 'HireMe session #'.$session->sequence)
@section('heading', 'HireMe')
@section('subheading', 'Session #'.$session->sequence.' · '.($session->request?->code ?? 'Deleted request').' · '.ucfirst(str_replace('_', ' ', $session->status)))

@section('content')
    @include('admin.hireme.partials.tabs')

    @php
        $sessionBadge = match ($session->status) {
            \App\Modules\HireMe\Models\HireJobSession::STATUS_SETTLED,
            \App\Modules\HireMe\Models\HireJobSession::STATUS_APPROVED => 'is-green',
            \App\Modules\HireMe\Models\HireJobSession::STATUS_IN_PROGRESS => 'is-blue',
            \App\Modules\HireMe\Models\HireJobSession::STATUS_WORK_COMPLETED,
            \App\Modules\HireMe\Models\HireJobSession::STATUS_PAYMENT_PENDING => 'is-amber',
            \App\Modules\HireMe\Models\HireJobSession::STATUS_REWORK_REQUESTED,
            \App\Modules\HireMe\Models\HireJobSession::STATUS_MISSED => 'is-red',
            default => 'is-gray',
        };
    @endphp

    <div class="stat-grid">
        <div class="stat {{ in_array($session->status, ['settled', 'approved'], true) ? 'is-green' : 'is-amber' }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span>
            <span class="stat-hint">Session #{{ $session->sequence }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Hours worked</span>
            <span class="stat-value">{{ number_format((float) $session->hours_worked, 1) }}</span>
            <span class="stat-hint">{{ number_format($session->duration_minutes) }} minute slot</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Amount</span>
            <span class="stat-value">{{ number_format($session->amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($session->currency) }}</span>
        </div>
        <div class="stat {{ $session->rework_count > 0 ? 'is-red' : 'is-green' }}">
            <span class="stat-label">Reworks</span>
            <span class="stat-value">{{ number_format($session->rework_count) }}</span>
            <span class="stat-hint">{{ $session->last_rework_at ? 'Last '.$session->last_rework_at->format('M j') : 'No rework requested' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Session summary</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.sessions.index') }}">Back to sessions</a>
                @if ($session->request)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.requests.show', $session->request) }}">Open request</a>
                @endif
                @if ($session->offer)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.offers.show', $session->offer) }}">View offer</a>
                @endif
            </div>
        </div>
        <div class="detail-grid">
            <div>
                <div class="detail-label">Status</div>
                <div class="detail-value"><span class="badge {{ $sessionBadge }}">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span></div>
            </div>
            <div>
                <div class="detail-label">Sequence</div>
                <div class="detail-value">#{{ $session->sequence }}</div>
            </div>
            <div>
                <div class="detail-label">Scheduled</div>
                <div class="detail-value">{{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Duration</div>
                <div class="detail-value">{{ $session->duration_minutes ? $session->duration_minutes.' min' : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Hours worked</div>
                <div class="detail-value">{{ $session->hours_worked !== null ? number_format($session->hours_worked, 2) : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Amount</div>
                <div class="detail-value">{{ $session->amount !== null ? \App\Modules\Wallet\Support\Money::format($session->amount, $session->currency) : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Reworks</div>
                <div class="detail-value">{{ (int) $session->rework_count }}</div>
            </div>
            <div>
                <div class="detail-label">Settled</div>
                <div class="detail-value">{{ $session->settled_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>
    </section>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Parties</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Request</dt>
                    <dd>
                        @if ($session->request)
                            <a class="mono" href="{{ route('admin.hireme.requests.show', $session->request) }}">{{ $session->request->code }}</a>
                            <div class="cell-sub">{{ $session->request->title }}</div>
                        @else
                            <span class="cell-sub">Deleted request</span>
                        @endif
                    </dd>
                    <dt>Customer</dt>
                    <dd>
                        {{ $session->request?->customer?->displayName() ?? 'Deleted customer' }}
                        <div class="cell-sub mono">{{ $session->request?->customer?->phone }}</div>
                    </dd>
                    <dt>Professional</dt>
                    <dd>
                        {{ $session->professional?->displayName() ?? 'Deleted professional' }}
                        <div class="cell-sub mono">{{ $session->professional?->phone }}</div>
                    </dd>
                    <dt>Offer</dt>
                    <dd>
                        @if ($session->offer)
                            <a href="{{ route('admin.hireme.offers.show', $session->offer) }}">Offer #{{ $session->offer->id }}</a>
                        @else
                            <span class="cell-sub">—</span>
                        @endif
                    </dd>
                </dl>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Work timestamps</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Started</dt>
                    <dd>{{ $session->started_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Work completed</dt>
                    <dd>{{ $session->work_completed_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Approved</dt>
                    <dd>{{ $session->approved_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Settled</dt>
                    <dd>{{ $session->settled_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Last rework</dt>
                    <dd>{{ $session->last_rework_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Cancelled</dt>
                    <dd>
                        {{ $session->cancelled_at?->format('M j, Y H:i') ?? '—' }}
                        @if ($session->cancelledBy)
                            <div class="cell-sub">by {{ $session->cancelledBy->displayName() }}</div>
                        @endif
                    </dd>
                </dl>
            </div>
        </section>
    </div>

    @if ($session->professional_notes || $session->rework_reason || $session->cancellation_reason)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Notes &amp; reasons</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Professional notes</dt>
                    <dd>{{ $session->professional_notes ?: '—' }}</dd>
                    <dt>Rework reason</dt>
                    <dd>{{ $session->rework_reason ?: '—' }}</dd>
                    <dt>Cancellation reason</dt>
                    <dd>{{ $session->cancellation_reason ?: '—' }}</dd>
                </dl>
            </div>
        </section>
    @endif

    @if (is_array($session->evidence) && $session->evidence !== [])
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Evidence</h2>
                <span class="cell-sub">{{ count($session->evidence) }} item(s)</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>Reference</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($session->evidence as $item)
                            <tr>
                                <td class="mono">{{ is_array($item) ? ($item['type'] ?? 'file') : 'file' }}</td>
                                <td class="cell-sub">
                                    @if (is_array($item) && isset($item['url']))
                                        <a href="{{ $item['url'] }}" target="_blank" rel="noopener">{{ $item['url'] }}</a>
                                    @elseif (is_array($item))
                                        {{ $item['path'] ?? $item['name'] ?? json_encode($item) }}
                                    @else
                                        {{ $item }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoices covering this session</h2>
            <span class="cell-sub">{{ $session->invoices->count() }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Status</th>
                        <th>Commission</th>
                        <th class="num">Subtotal</th>
                        <th class="num">Total</th>
                        <th class="num">Payout</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($session->invoices as $invoice)
                        <tr>
                            <td><a class="mono" href="{{ route('admin.hireme.invoices.show', $invoice) }}">{{ $invoice->number }}</a></td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></td>
                            <td class="cell-sub">{{ ucfirst($invoice->commission_status) }}</td>
                            <td class="num">{{ number_format($invoice->subtotal) }}</td>
                            <td class="num">{{ number_format($invoice->total) }}</td>
                            <td class="num">{{ number_format($invoice->professional_payout) }}</td>
                            <td class="cell-sub">{{ $invoice->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">This session has not been billed yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Session timeline</h2>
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
                    @forelse ($events as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, Y H:i') }}</td>
                            <td class="mono">{{ $event->type }}</td>
                            <td>{{ $event->actor?->displayName() ?? 'System' }}</td>
                            <td class="cell-sub">{{ $event->message }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No session events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
