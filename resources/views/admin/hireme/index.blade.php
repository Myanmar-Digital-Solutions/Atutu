@extends('admin.layouts.app')

@section('title', 'HireMe console')
@section('heading', 'HireMe')
@section('subheading', 'Marketplace health, moderation queues, money flow and professional roster')

@section('content')
    @include('admin.hireme.partials.tabs', ['stats' => $stats])

    @php
        $needsAttention = $stats['pending_profiles'] + $stats['disputed_invoices'] + $stats['overdue_invoices'] + $stats['blocked_profiles'];
    @endphp

    @if ($needsAttention > 0)
        <div class="notice" style="margin-bottom:18px;">
            <strong>{{ number_format($needsAttention) }}</strong>
            item{{ $needsAttention === 1 ? '' : 's' }} need attention ·
            {{ number_format($stats['pending_profiles']) }} pending professional{{ $stats['pending_profiles'] === 1 ? '' : 's' }} ·
            {{ number_format($stats['disputed_invoices']) }} disputed invoice{{ $stats['disputed_invoices'] === 1 ? '' : 's' }} ·
            {{ number_format($stats['overdue_invoices']) }} overdue ·
            {{ number_format($stats['blocked_profiles']) }} blocked.
        </div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Approved professionals</span>
            <span class="stat-value">{{ number_format($stats['approved_profiles']) }}</span>
            <span class="stat-hint">{{ number_format($stats['online_profiles']) }} online · {{ number_format($stats['available_profiles']) }} available now</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Requests</span>
            <span class="stat-value">{{ number_format($stats['open_requests']) }}</span>
            <span class="stat-hint">{{ number_format($stats['requests_today']) }} new today · {{ number_format($stats['active_jobs']) }} active jobs</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Pending offers</span>
            <span class="stat-value">{{ number_format($stats['pending_offers']) }}</span>
            <span class="stat-hint">{{ number_format($stats['expiring_offers']) }} expiring within an hour · {{ number_format($stats['offer_acceptance_rate'], 1) }}% accepted</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Live sessions</span>
            <span class="stat-value">{{ number_format($stats['live_sessions']) }}</span>
            <span class="stat-hint">{{ number_format($stats['scheduled_sessions']) }} scheduled · {{ number_format($stats['sessions_awaiting_approval']) }} awaiting approval</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Open invoices</span>
            <span class="stat-value">{{ number_format($stats['open_invoices']) }}</span>
            <span class="stat-hint">{{ number_format($stats['overdue_invoices']) }} overdue · {{ number_format($stats['disputed_invoices']) }} disputed</span>
        </div>
        <div class="stat">
            <span class="stat-label">Collected</span>
            <span class="stat-value">{{ number_format($stats['gross_collected']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.hire_me.currency', 'MMK')) }} paid lifetime · {{ number_format($stats['outstanding']) }} outstanding</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Commission earned</span>
            <span class="stat-value">{{ number_format($stats['commission_earned']) }}</span>
            <span class="stat-hint">{{ number_format($stats['commission_pending']) }} pending · {{ number_format($stats['commission_waived']) }} waived</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Professional payouts</span>
            <span class="stat-value">{{ number_format($stats['payouts']) }}</span>
            <span class="stat-hint">{{ number_format($stats['settled_sessions']) }} settled sessions</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Requests created</h2>
                <span class="badge is-gray">Last 14 days</span>
            </div>
            <div class="panel-body">
                @php($requestPeak = max(1, collect($requestSeries)->max('value')))
                <div class="chart">
                    @foreach ($requestSeries as $point)
                        <div class="chart-col">
                            <span class="chart-value">{{ number_format($point['value']) }}</span>
                            <div class="chart-bar" style="height: {{ max(3, (int) round(($point['value'] / $requestPeak) * 100)) }}%"></div>
                            <span class="chart-label">{{ $point['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Invoice value collected</h2>
                <span class="badge is-green">{{ number_format(collect($invoiceSeries)->sum('value')) }}</span>
            </div>
            <div class="panel-body">
                @php($invoicePeak = max(1, collect($invoiceSeries)->max('value')))
                <div class="chart">
                    @foreach ($invoiceSeries as $point)
                        <div class="chart-col">
                            <span class="chart-value">{{ $point['value'] >= 1000 ? number_format($point['value'] / 1000, 0).'k' : number_format($point['value']) }}</span>
                            <div class="chart-bar is-alt" style="height: {{ max(3, (int) round(($point['value'] / $invoicePeak) * 100)) }}%"></div>
                            <span class="chart-label">{{ $point['label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    </div>

    <div class="queue-grid">
        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Pending professionals</h2>
                <a class="panel-link" href="{{ route('admin.hireme.profiles.index', ['status' => 'pending']) }}">Review all</a>
            </div>
            <div class="panel-body flush">
                @forelse ($pendingProfiles as $pending)
                    <div class="list-row">
                        <x-admin-avatar :user="$pending->user" size="sm" />
                        <div class="list-main">
                            <div class="cell-main"><a href="{{ route('admin.hireme.profiles.show', $pending) }}">{{ $pending->user?->displayName() ?? 'Deleted member' }}</a></div>
                            <div class="cell-sub">{{ ucfirst(str_replace('_', ' ', $pending->profession)) }} · {{ $pending->created_at?->diffForHumans() }}</div>
                        </div>
                        <form method="POST" action="{{ route('admin.hireme.profiles.approve', $pending) }}">
                            @csrf
                            <button class="btn btn-sm btn-primary" type="submit">Approve</button>
                        </form>
                    </div>
                @empty
                    <div class="queue-empty">No professionals waiting for review.</div>
                @endforelse
            </div>
        </section>

        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Disputed invoices</h2>
                <a class="panel-link" href="{{ route('admin.hireme.disputes.index') }}">Dispute queue</a>
            </div>
            <div class="panel-body flush">
                @forelse ($disputedInvoices as $disputed)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.hireme.invoices.show', $disputed) }}">{{ $disputed->number }}</a>
                                <span class="badge is-red tiny">Disputed</span>
                            </div>
                            <div class="cell-sub">{{ $disputed->serviceRequest?->code }} · {{ \App\Modules\Wallet\Support\Money::format($disputed->total, $disputed->currency) }} · {{ $disputed->disputed_at?->diffForHumans() ?? 'just now' }}</div>
                        </div>
                        <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.show', $disputed) }}">Resolve</a>
                    </div>
                @empty
                    <div class="queue-empty">No disputes open.</div>
                @endforelse
            </div>
        </section>

        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Overdue invoices</h2>
                <a class="panel-link" href="{{ route('admin.hireme.invoices.index', ['coverage' => 'overdue']) }}">All overdue</a>
            </div>
            <div class="panel-body flush">
                @forelse ($overdueInvoices as $overdue)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main"><a href="{{ route('admin.hireme.invoices.show', $overdue) }}">{{ $overdue->number }}</a></div>
                            <div class="cell-sub">
                                {{ \App\Modules\Wallet\Support\Money::format($overdue->total, $overdue->currency) }}
                                · due {{ $overdue->due_at?->diffForHumans() ?? 'no due date' }}
                                · {{ $overdue->professional?->displayName() ?? 'No professional' }}
                            </div>
                        </div>
                        <span class="badge is-amber">Overdue</span>
                    </div>
                @empty
                    <div class="queue-empty">No overdue invoices. Collections are on track.</div>
                @endforelse
            </div>
        </section>

        <section class="panel queue-card">
            <div class="panel-head">
                <h2 class="panel-title">Blocked professionals</h2>
                <a class="panel-link" href="{{ route('admin.hireme.profiles.index') }}">Roster</a>
            </div>
            <div class="panel-body flush">
                @forelse ($blockedProfiles as $blocked)
                    <div class="list-row">
                        <x-admin-avatar :user="$blocked->user" size="sm" />
                        <div class="list-main">
                            <div class="cell-main"><a href="{{ route('admin.hireme.profiles.show', $blocked) }}">{{ $blocked->user?->displayName() ?? 'Deleted member' }}</a></div>
                            <div class="cell-sub">{{ $blocked->jobs_blocked_reason ?? 'Jobs blocked' }} · {{ $blocked->jobs_blocked_at?->diffForHumans() }}</div>
                        </div>
                        <form method="POST" action="{{ route('admin.hireme.profiles.unblock', $blocked) }}">
                            @csrf
                            <input type="hidden" name="reason" value="Cleared from console queue">
                            <button class="btn btn-sm" type="submit">Unblock</button>
                        </form>
                    </div>
                @empty
                    <div class="queue-empty">No professionals are blocked from accepting jobs.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Offers expiring soon</h2>
                <a class="panel-link" href="{{ route('admin.hireme.offers.index', ['expiring' => 1]) }}">View offers</a>
            </div>
            <div class="panel-body flush">
                @forelse ($expiringOffers as $offer)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.hireme.offers.show', $offer) }}">Offer #{{ $offer->id }}</a>
                                <span class="badge is-amber tiny">{{ $offer->expires_at?->diffForHumans() }}</span>
                            </div>
                            <div class="cell-sub">
                                {{ $offer->request?->code ?? 'No request' }} · {{ \App\Modules\Wallet\Support\Money::format($offer->total_amount, $offer->currency) }}
                                · {{ $offer->professional?->displayName() ?? 'No professional' }}
                            </div>
                        </div>
                        <span class="cell-sub" style="margin:0;">{{ ucfirst($offer->offered_by) }}</span>
                    </div>
                @empty
                    <div class="queue-empty">No offers expire in the next two hours.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent activity</h2>
                <a class="panel-link" href="{{ route('admin.hireme.requests.index') }}">Request history</a>
            </div>
            <div class="panel-body flush">
                @forelse ($recentEvents as $event)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <span class="mono-cell">{{ $event->type }}</span>
                                @if ($event->serviceRequest)
                                    · <a href="{{ route('admin.hireme.requests.show', $event->serviceRequest) }}">{{ $event->serviceRequest->code }}</a>
                                @endif
                            </div>
                            <div class="cell-sub">{{ \Illuminate\Support\Str::limit($event->message, 100) }}</div>
                        </div>
                        <span class="cell-sub" style="margin:0;">{{ $event->created_at?->diffForHumans(short: true) }}</span>
                    </div>
                @empty
                    <div class="queue-empty">No HireMe activity recorded yet.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Approved professionals by profession</h2>
            </div>
            <div class="panel-body flush">
                @forelse ($professionBreakdown as $row)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">{{ $row['label'] }}</div>
                            <div class="cell-sub">{{ $row['profession'] }}</div>
                        </div>
                        <span class="badge is-gray">{{ number_format($row['total']) }}</span>
                    </div>
                @empty
                    <div class="queue-empty">No approved professionals yet.</div>
                @endforelse
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Rating distribution</h2>
                <span class="badge is-violet">{{ number_format($stats['rating_avg'], 2) }} avg · {{ number_format($stats['reviews_public']) }} public</span>
            </div>
            <div class="panel-body flush">
                @php($ratingPeak = max(1, collect($ratingDistribution)->max('total')))
                @foreach ($ratingDistribution as $band)
                    <div class="list-row">
                        <span class="badge is-gray" style="min-width:44px;justify-content:center;">{{ $band['rating'] }} ★</span>
                        <div class="list-main">
                            <div class="meter" aria-hidden="true">
                                <span style="width: {{ max(2, (int) round(($band['total'] / $ratingPeak) * 100)) }}%"></span>
                            </div>
                        </div>
                        <span class="cell-sub" style="margin:0;">{{ number_format($band['total']) }}</span>
                    </div>
                @endforeach
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Runtime configuration</h2>
            <a class="panel-link" href="{{ route('admin.settings.index') }}">Settings</a>
        </div>
        <div class="panel-body">
            <div class="metric-strip">
                <div>
                    <div class="detail-label">Default commission</div>
                    <div class="detail-value">{{ number_format($config['commission_bps'] / 100, 2) }}%</div>
                </div>
                <div>
                    <div class="detail-label">Commission credit limit</div>
                    <div class="detail-value">{{ number_format($config['commission_credit_limit']) }}</div>
                </div>
                <div>
                    <div class="detail-label">Invoice due window</div>
                    <div class="detail-value">{{ number_format($config['invoice_due_days']) }} days</div>
                </div>
                <div>
                    <div class="detail-label">Review window</div>
                    <div class="detail-value">{{ number_format($config['review_window_days']) }} days</div>
                </div>
                <div>
                    <div class="detail-label">Payment channels</div>
                    <div class="detail-value">{{ collect($config['payment_channels'])->map(fn ($channel) => str_replace('_', ' ', ucfirst($channel)))->join(', ') ?: '—' }}</div>
                </div>
            </div>
        </div>
    </section>

    <section class="panel" id="professionals">
        <div class="panel-head">
            <h2 class="panel-title">Professional roster</h2>
            <span class="badge is-gray">{{ number_format($profiles->total()) }} matching</span>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.profiles.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Name, phone, headline, licence or business">
            <select class="select" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach (\App\Modules\HireMe\Models\HireProfile::STATUSES as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="profession" onchange="this.form.submit()">
                <option value="">All professions</option>
                @foreach ($professions as $option)
                    <option value="{{ $option->code }}" @selected($profession === $option->code)>{{ $option->name_en }}</option>
                @endforeach
            </select>
            <button class="btn" type="submit">Filter</button>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Professional</th>
                        <th>Profession</th>
                        <th>Rate</th>
                        <th>Status</th>
                        <th>Availability</th>
                        <th class="num">Rating</th>
                        <th class="num">Jobs</th>
                        <th>Flags</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($profiles as $rosterProfile)
                        @php($badge = $rosterProfile->status === 'approved' ? 'is-green' : ($rosterProfile->status === 'pending' ? 'is-amber' : 'is-red'))
                        <tr>
                            <td>
                                <div class="cell-main">
                                    {{ $rosterProfile->user?->displayName() ?? 'Deleted member' }}
                                </div>
                                <div class="cell-sub mono">{{ $rosterProfile->user?->phone ?? 'No phone' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ ucfirst(str_replace('_', ' ', $rosterProfile->profession)) }}</div>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::limit($rosterProfile->headline, 54) }}</div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format((int) $rosterProfile->hourly_rate, $rosterProfile->currency) }}</td>
                            <td><span class="badge {{ $badge }}">{{ ucfirst($rosterProfile->status) }}</span></td>
                            <td>
                                <span class="badge {{ $rosterProfile->is_online ? 'is-green' : 'is-gray' }}">{{ $rosterProfile->is_online ? 'Online' : 'Offline' }}</span>
                                @if ($rosterProfile->available_now)
                                    <span class="badge is-blue">Available</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((float) $rosterProfile->rating_avg, 2) }} <span class="cell-sub">({{ number_format((int) $rosterProfile->ratings_count) }})</span></td>
                            <td class="num">{{ number_format((int) $rosterProfile->jobs_completed) }}</td>
                            <td>
                                @if ($rosterProfile->isJobsBlocked())
                                    <span class="badge is-red">Blocked</span>
                                @elseif ($rosterProfile->commission_bps !== null)
                                    <span class="badge is-violet">{{ $rosterProfile->commission_bps / 100 }}% fee</span>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td style="text-align:right;">
                                <a class="btn btn-sm" href="{{ route('admin.hireme.profiles.show', $rosterProfile) }}">Manage</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No professionals match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $profiles])
        </div>
    </section>
@endsection
