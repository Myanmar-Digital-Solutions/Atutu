@extends('admin.layouts.app')

@section('title', 'HireMe offer #'.$offer->id)
@section('heading', 'HireMe')
@section('subheading', 'Offer #'.$offer->id.' · '.($offer->request?->code ?? 'Deleted request').' · '.ucfirst($offer->status))

@section('content')
    @include('admin.hireme.partials.tabs')

    @php
        $offerBadge = match ($offer->status) {
            \App\Modules\HireMe\Models\HireOffer::STATUS_ACCEPTED => 'is-green',
            \App\Modules\HireMe\Models\HireOffer::STATUS_PENDING => $offer->isExpired() ? 'is-red' : 'is-amber',
            \App\Modules\HireMe\Models\HireOffer::STATUS_EXPIRED => 'is-red',
            default => 'is-gray',
        };
    @endphp

    <div class="stat-grid">
        <div class="stat {{ $offer->status === 'accepted' ? 'is-green' : ($offer->status === 'expired' || $offer->isExpired() ? 'is-red' : 'is-amber') }}">
            <span class="stat-label">Status</span>
            <span class="stat-value">{{ ucfirst($offer->status) }}</span>
            <span class="stat-hint">{{ ucfirst($offer->offered_by) }} offer</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Total</span>
            <span class="stat-value">{{ number_format($offer->total_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($offer->currency) }} incl. fees</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Sessions</span>
            <span class="stat-value">{{ number_format($offer->sessions_count) }}</span>
            <span class="stat-hint">{{ number_format($offer->estimated_hours) }} estimated hours</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expires</span>
            <span class="stat-value">{{ $offer->expires_at?->format('M j') ?? '—' }}</span>
            <span class="stat-hint">{{ $offer->scheduled_start_at?->format('M j, Y') ?? 'Not scheduled' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Offer summary</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.offers.index') }}">Back to offers</a>
                @if ($offer->request)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.requests.show', $offer->request) }}">Open request</a>
                @endif
                @if ($offer->conversation_id)
                    <a class="btn btn-sm" href="{{ route('admin.conversations.show', $offer->conversation_id) }}">Conversation</a>
                @endif
            </div>
        </div>
        <div class="detail-grid">
            <div>
                <div class="detail-label">Status</div>
                <div class="detail-value"><span class="badge {{ $offerBadge }}">{{ ucfirst($offer->status) }}</span></div>
            </div>
            <div>
                <div class="detail-label">Offered by</div>
                <div class="detail-value">{{ ucfirst($offer->offered_by) }}</div>
            </div>
            <div>
                <div class="detail-label">Price</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($offer->price, $offer->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Total</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($offer->total_amount, $offer->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Sessions</div>
                <div class="detail-value">{{ $offer->sessions_count ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Plan</div>
                <div class="detail-value">{{ $offer->settlement_plan ? ucfirst(str_replace('_', ' ', $offer->settlement_plan)) : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Expires</div>
                <div class="detail-value">{{ $offer->expires_at?->format('M j, Y H:i') ?? 'No expiry' }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $offer->created_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>
        @if ($offer->isPending() && $offer->isExpired())
            <div class="panel-body">
                <div class="notice">This offer is still marked pending but its expiry time has passed. Acceptance will fail until a new offer is sent.</div>
            </div>
        @endif
    </section>

    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Parties &amp; request</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Request</dt>
                    <dd>
                        @if ($offer->request)
                            <a class="mono" href="{{ route('admin.hireme.requests.show', $offer->request) }}">{{ $offer->request->code }}</a>
                            <div class="cell-sub">{{ $offer->request->title }}</div>
                        @else
                            <span class="cell-sub">Deleted request</span>
                        @endif
                    </dd>
                    <dt>Customer</dt>
                    <dd>
                        {{ $offer->request?->customer?->displayName() ?? 'Deleted customer' }}
                        <div class="cell-sub mono">{{ $offer->request?->customer?->phone }}</div>
                    </dd>
                    <dt>Professional</dt>
                    <dd>
                        {{ $offer->professional?->displayName() ?? 'Deleted professional' }}
                        <div class="cell-sub mono">{{ $offer->professional?->phone }}</div>
                    </dd>
                    <dt>Profile</dt>
                    <dd>
                        @if ($offer->profile)
                            <a href="{{ route('admin.hireme.profiles.show', $offer->profile) }}">Profile #{{ $offer->profile->id }}</a>
                            <div class="cell-sub">{{ $offer->profile->profession ? ucfirst(str_replace('_', ' ', $offer->profile->profession)) : '—' }}</div>
                        @else
                            <span class="cell-sub">No HireMe profile</span>
                        @endif
                    </dd>
                    <dt>Created by</dt>
                    <dd>{{ $offer->creator?->displayName() ?? 'System' }}</dd>
                    <dt>Job type</dt>
                    <dd>{{ $offer->job_type ? ucfirst(str_replace('_', ' ', $offer->job_type)) : '—' }}</dd>
                </dl>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Schedule &amp; terms</h2>
            </div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Scheduled start</dt>
                    <dd>{{ $offer->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Scheduled end</dt>
                    <dd>{{ $offer->scheduled_end_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    <dt>Duration</dt>
                    <dd>{{ $offer->session_duration_minutes ? $offer->session_duration_minutes.' minutes per session' : '—' }}</dd>
                    <dt>Estimated hours</dt>
                    <dd>{{ $offer->estimated_hours !== null ? number_format($offer->estimated_hours, 2) : '—' }}</dd>
                    <dt>Maximum hours</dt>
                    <dd>{{ $offer->max_hours !== null ? number_format($offer->max_hours, 2) : '—' }}</dd>
                    <dt>Milestone size</dt>
                    <dd>{{ $offer->milestone_size ? number_format($offer->milestone_size) : '—' }}</dd>
                    <dt>Cancellation window</dt>
                    <dd>{{ $offer->cancellation_hours ? $offer->cancellation_hours.' hours' : '—' }}</dd>
                    <dt>Supersedes</dt>
                    <dd>
                        @if ($offer->supersedes)
                            <a class="mono" href="{{ route('admin.hireme.offers.show', $offer->supersedes) }}">Offer #{{ $offer->supersedes->id }}</a>
                        @else
                            <span class="cell-sub">—</span>
                        @endif
                    </dd>
                </dl>
            </div>
        </section>
    </div>

    @if ($offer->terms)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Terms</h2>
            </div>
            <div class="panel-body">
                <p class="review-quote">{{ $offer->terms }}</p>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Outcome</h2>
        </div>
        <div class="panel-body">
            <dl class="kv">
                <dt>Accepted</dt>
                <dd>
                    {{ $offer->accepted_at?->format('M j, Y H:i') ?? '—' }}
                    @if ($offer->acceptedBy)
                        <div class="cell-sub">by {{ $offer->acceptedBy->displayName() }}</div>
                    @endif
                </dd>
                <dt>Rejected</dt>
                <dd>
                    {{ $offer->rejected_at?->format('M j, Y H:i') ?? '—' }}
                    @if ($offer->rejection_reason)
                        <div class="cell-sub">{{ $offer->rejection_reason }}</div>
                    @endif
                </dd>
                <dt>Withdrawn</dt>
                <dd>{{ $offer->withdrawn_at?->format('M j, Y H:i') ?? '—' }}</dd>
                <dt>Message</dt>
                <dd>{{ $offer->message?->body ? \Illuminate\Support\Str::limit($offer->message->body, 300) : '—' }}</dd>
            </dl>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Sessions from this offer</h2>
            <span class="cell-sub">{{ $offer->sessions->count() }} total</span>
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
                        <th class="num">Reworks</th>
                        <th>Invoices</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($offer->sessions as $session)
                        <tr>
                            <td><a class="mono" href="{{ route('admin.hireme.sessions.show', $session) }}">#{{ $session->sequence }}</a></td>
                            <td class="cell-sub">{{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span></td>
                            <td class="num">{{ $session->hours_worked !== null ? number_format($session->hours_worked, 2) : '—' }}</td>
                            <td class="num">{{ $session->amount !== null ? number_format($session->amount) : '—' }}</td>
                            <td class="num">{{ (int) $session->rework_count }}</td>
                            <td class="cell-sub">
                                {{ $session->invoices->map(fn ($invoice) => $invoice->number)->join(', ') ?: '—' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No sessions have been created from this offer.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
