@extends('admin.layouts.app')

@section('title', 'HireMe invoice '.$invoice->number)
@section('heading', 'HireMe')
@section('subheading', 'Invoice '.$invoice->number.' · '.($invoice->serviceRequest?->code ?? 'Deleted request').' · '.ucfirst(str_replace('_', ' ', $invoice->status)))

@section('content')
    @include('admin.hireme.partials.tabs')

    @php
        $invoiceBadge = match ($invoice->status) {
            \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID => 'is-green',
            \App\Modules\HireMe\Models\HireInvoice::STATUS_PAYMENT_SENT,
            \App\Modules\HireMe\Models\HireInvoice::STATUS_ISSUED => 'is-amber',
            \App\Modules\HireMe\Models\HireInvoice::STATUS_OVERDUE,
            \App\Modules\HireMe\Models\HireInvoice::STATUS_DISPUTED => 'is-red',
            default => 'is-gray',
        };
        $commissionBadge = match ($invoice->commission_status) {
            \App\Modules\HireMe\Models\HireInvoice::COMMISSION_COLLECTED => 'is-green',
            \App\Modules\HireMe\Models\HireInvoice::COMMISSION_PENDING => 'is-amber',
            default => 'is-gray',
        };
        $isVoid = $invoice->status === \App\Modules\HireMe\Models\HireInvoice::STATUS_VOID;
        $isPaid = $invoice->status === \App\Modules\HireMe\Models\HireInvoice::STATUS_PAID;
    @endphp

    <div class="stat-grid">
        <div class="stat {{ $isPaid ? 'is-green' : ($isVoid ? 'is-gray' : 'is-amber') }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span>
            <span class="stat-hint">{{ $invoice->payment_channel ? ucfirst(str_replace('_', ' ', $invoice->payment_channel)) : 'No payment channel' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Total</span>
            <span class="stat-value">{{ number_format($invoice->total) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($invoice->currency) }} invoice total</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Platform fee</span>
            <span class="stat-value">{{ number_format($invoice->platform_fee) }}</span>
            <span class="stat-hint">{{ number_format($invoice->commission_bps / 100, 2) }}% commission</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Payout</span>
            <span class="stat-value">{{ number_format($invoice->professional_payout) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($invoice->currency) }} to professional</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoice summary</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index') }}">Back to invoices</a>
                @if ($invoice->serviceRequest)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.requests.show', $invoice->serviceRequest) }}">Open request</a>
                @endif
            </div>
        </div>
        <div class="detail-grid">
            <div>
                <div class="detail-label">Status</div>
                <div class="detail-value"><span class="badge {{ $invoiceBadge }}">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></div>
            </div>
            <div>
                <div class="detail-label">Commission</div>
                <div class="detail-value">
                    <span class="badge {{ $commissionBadge }}">{{ ucfirst($invoice->commission_status) }}</span>
                    <div class="cell-sub">{{ number_format($invoice->commission_bps / 100, 2) }}%</div>
                </div>
            </div>
            <div>
                <div class="detail-label">Subtotal</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($invoice->subtotal, $invoice->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Platform fee</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($invoice->platform_fee, $invoice->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Total charged</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($invoice->total, $invoice->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Professional payout</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($invoice->professional_payout, $invoice->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Issued</div>
                <div class="detail-value">{{ $invoice->issued_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Due</div>
                <div class="detail-value">{{ $invoice->due_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Paid</div>
                <div class="detail-value">{{ $invoice->paid_at?->format('M j, Y H:i') ?? '—' }}</div>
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
                        @if ($invoice->serviceRequest)
                            <a class="mono" href="{{ route('admin.hireme.requests.show', $invoice->serviceRequest) }}">{{ $invoice->serviceRequest->code }}</a>
                            <div class="cell-sub">{{ $invoice->serviceRequest->title }}</div>
                        @else
                            <span class="cell-sub">Deleted request</span>
                        @endif
                    </dd>
                    <dt>Customer</dt>
                    <dd>
                        {{ $invoice->customer?->displayName() ?? 'Deleted customer' }}
                        <div class="cell-sub mono">{{ $invoice->customer?->phone }}</div>
                    </dd>
                    <dt>Professional</dt>
                    <dd>
                        {{ $invoice->professional?->displayName() ?? 'Deleted professional' }}
                        <div class="cell-sub mono">{{ $invoice->professional?->phone }}</div>
                    </dd>
                    <dt>Profile</dt>
                    <dd>
                        @if ($invoice->serviceRequest?->profile)
                            <a href="{{ route('admin.hireme.profiles.show', $invoice->serviceRequest->profile) }}">Profile #{{ $invoice->serviceRequest->profile->id }}</a>
                        @else
                            <span class="cell-sub">—</span>
                        @endif
                    </dd>
                </dl>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Billing &amp; payment</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Sequence</dt>
                    <dd>#{{ $invoice->sequence }}</dd>
                    <dt>Job type</dt>
                    <dd>{{ $invoice->job_type ? ucfirst(str_replace('_', ' ', $invoice->job_type)) : '—' }}</dd>
                    <dt>Settlement plan</dt>
                    <dd>{{ $invoice->settlement_plan ? ucfirst(str_replace('_', ' ', $invoice->settlement_plan)) : '—' }}</dd>
                    <dt>Payment channel</dt>
                    <dd>{{ $invoice->payment_channel ? ucfirst(str_replace('_', ' ', $invoice->payment_channel)) : '—' }}</dd>
                    <dt>Payment record</dt>
                    <dd>
                        @if ($invoice->payment)
                            <span class="mono">{{ $invoice->payment->reference ?? '#'.$invoice->payment->id }}</span>
                            <div class="cell-sub">{{ ucfirst($invoice->payment->status) }} · {{ number_format($invoice->payment->amount ?? 0) }}</div>
                        @else
                            <span class="cell-sub">No payment recorded</span>
                        @endif
                    </dd>
                    <dt>Commission collected</dt>
                    <dd>{{ $invoice->commission_collected_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Period</dt>
                    <dd>
                        {{ $invoice->period_start?->format('M j, Y') ?? '—' }}
                        @if ($invoice->period_end)
                            → {{ $invoice->period_end->format('M j, Y') }}
                        @endif
                    </dd>
                </dl>
            </div>
        </section>
    </div>

    @if (is_array($invoice->items) && $invoice->items !== [])
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Line items</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Description</th>
                            <th class="num">Quantity</th>
                            <th class="num">Unit</th>
                            <th class="num">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($invoice->items as $item)
                            <tr>
                                <td>{{ is_array($item) ? ($item['label'] ?? $item['description'] ?? 'Item') : $item }}</td>
                                <td class="num">{{ is_array($item) ? ($item['quantity'] ?? 1) : 1 }}</td>
                                <td class="num">{{ is_array($item) && isset($item['unit_amount']) ? number_format((int) $item['unit_amount']) : '—' }}</td>
                                <td class="num">{{ is_array($item) && isset($item['amount']) ? number_format((int) $item['amount']) : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($invoice->disputed_at || $invoice->voided_at || $invoice->void_reason)
        <section class="panel danger-zone">
            <div class="panel-head">
                <h2 class="panel-title">Dispute &amp; void details</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Disputed at</dt>
                    <dd>{{ $invoice->disputed_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Voided at</dt>
                    <dd>{{ $invoice->voided_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Void reason</dt>
                    <dd>{{ $invoice->void_reason ?: '—' }}</dd>
                    <dt>Resolution</dt>
                    <dd>
                        @php($resolution = data_get($invoice->metadata, 'resolution'))
                        @if (is_array($resolution))
                            {{ ucfirst((string) ($resolution['type'] ?? 'resolved')) }}
                            <div class="cell-sub">{{ $resolution['note'] ?? '' }}</div>
                        @else
                            <span class="cell-sub">—</span>
                        @endif
                    </dd>
                </dl>
            </div>
        </section>
    @endif

    @unless ($isVoid)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Admin actions</h2>
                <span class="badge is-amber">Money affecting</span>
            </div>
            <div class="panel-body action-stack">
                @if (! $isPaid)
                    <form class="inline-form" method="POST" action="{{ route('admin.hireme.invoices.settle', $invoice) }}" onsubmit="return confirm('Release this invoice and record the professional payout?');">
                        @csrf
                        <div class="field">
                            <label>Release funds</label>
                            <div class="cell-sub">Records an offline receipt and credits the professional wallet. Use this when payment was collected outside the app.</div>
                        </div>
                        <button class="btn btn-primary" type="submit">Release funds</button>
                    </form>
                @endif

                @if (! $isPaid)
                    <form class="inline-form" method="POST" action="{{ route('admin.hireme.invoices.refund', $invoice) }}" onsubmit="return confirm('Refund this invoice, reverse any wallet capture and cancel its sessions?');">
                        @csrf
                        <div class="field">
                            <label for="refund_reason">Refund customer</label>
                            <input class="input" id="refund_reason" type="text" name="reason" maxlength="500" placeholder="Reason shown in the audit trail" required>
                        </div>
                        <button class="btn" type="submit">Refund</button>
                    </form>
                @endif

                <form class="inline-form" method="POST" action="{{ route('admin.hireme.invoices.rework', $invoice) }}" onsubmit="return confirm('Reopen this invoice for rework and notify both parties?');">
                    @csrf
                    <div class="field">
                        <label for="rework_reason">Order rework</label>
                        <input class="input" id="rework_reason" type="text" name="reason" maxlength="500" placeholder="What must the professional redo?" required>
                    </div>
                    <button class="btn" type="submit">Order rework</button>
                </form>

                <form class="inline-form" method="POST" action="{{ route('admin.hireme.invoices.void', $invoice) }}" onsubmit="return confirm('Void this invoice? This cannot be undone.');">
                    @csrf
                    <div class="field">
                        <label for="void_reason">Void invoice</label>
                        <input class="input" id="void_reason" type="text" name="reason" maxlength="500" placeholder="Reason for voiding" required>
                    </div>
                    <button class="btn btn-muted" type="submit">Void</button>
                </form>
            </div>
        </section>
    @endunless

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Sessions billed</h2>
            <span class="cell-sub">{{ $invoice->sessions->count() }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Professional</th>
                        <th>Scheduled</th>
                        <th>Status</th>
                        <th class="num">Hours</th>
                        <th class="num">Amount</th>
                        <th class="num">Billed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($invoice->sessions->sortBy('sequence') as $session)
                        <tr>
                            <td><a class="mono" href="{{ route('admin.hireme.sessions.show', $session) }}">#{{ $session->sequence }}</a></td>
                            <td>{{ $session->professional?->displayName() ?? '—' }}</td>
                            <td class="cell-sub">{{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span></td>
                            <td class="num">{{ $session->hours_worked !== null ? number_format($session->hours_worked, 2) : '—' }}</td>
                            <td class="num">{{ $session->amount !== null ? number_format($session->amount) : '—' }}</td>
                            <td class="num">{{ $session->pivot?->amount !== null ? number_format((int) $session->pivot->amount) : '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No sessions are linked to this invoice.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Review</h2>
        </div>
        <div class="panel-body">
            @if ($invoice->review)
                <div class="review-quote">
                    <strong>{{ $invoice->review->rating }} / 5</strong> · {{ $invoice->review->isHidden() ? 'Hidden' : 'Visible' }}
                    <p>{{ $invoice->review->comment ?: 'No comment.' }}</p>
                    <div class="cell-sub">by {{ $invoice->review->customer?->displayName() ?? 'Deleted customer' }} on {{ $invoice->review->created_at?->format('M j, Y') }}</div>
                    <a class="btn btn-sm" href="{{ route('admin.hireme.reviews.show', $invoice->review) }}">Moderate review</a>
                </div>
            @else
                <p class="cell-sub">No review has been submitted for this invoice.</p>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Invoice timeline</h2>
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
                            <td colspan="4" class="empty">No invoice events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
