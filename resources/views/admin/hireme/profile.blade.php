@extends('admin.layouts.app')

@section('title', 'HireMe profile · '.($profile->user?->displayName() ?? 'Deleted member'))
@section('heading', 'HireMe')
@section('subheading', ($profile->user?->displayName() ?? 'Deleted member').' · '.str_replace('_', ' ', ucfirst($profile->profession)))

@section('content')
    @include('admin.hireme.partials.tabs')

    @php
        $defaultCommissionBps = (int) config('atutu.hire_me.commission_bps', 1000);
        $statusBadge = $profile->status === 'approved' ? 'is-green' : ($profile->status === 'pending' ? 'is-amber' : 'is-red');
    @endphp

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Rating</span>
            <span class="stat-value">{{ number_format((float) $profile->rating_avg, 1) }}</span>
            <span class="stat-hint">{{ number_format($profile->ratings_count) }} reviews</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Jobs completed</span>
            <span class="stat-value">{{ number_format($profile->jobs_completed) }}</span>
            <span class="stat-hint">{{ number_format($profile->cancelled_jobs) }} cancelled</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Total earnings</span>
            <span class="stat-value">{{ number_format($profile->total_earnings) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($profile->currency) }} lifetime</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Hourly rate</span>
            <span class="stat-value">{{ number_format((int) $profile->hourly_rate) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($profile->currency) }} · {{ number_format($profile->effectiveCommissionBps() / 100, 2) }}% commission</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                @if ($profile->user)
                    <x-admin-avatar :user="$profile->user" size="lg" />
                @endif
                <div>
                    <div class="profile-name">
                        {{ $profile->user?->displayName() ?? 'Deleted member' }}
                        <span class="badge {{ $statusBadge }}">{{ ucfirst($profile->status) }}</span>
                        <span class="badge {{ $profile->is_online ? 'is-green' : 'is-gray' }}">
                            {{ $profile->is_online ? 'Online' : 'Offline' }}
                        </span>
                        @if ($profile->isJobsBlocked())
                            <span class="badge is-red">Jobs blocked</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $profile->user?->phone ?? 'No phone' }}
                        · {{ ucfirst($profile->provider_type) }}
                        @if ($profile->business_name)
                            · {{ $profile->business_name }}
                        @endif
                        · profile #{{ $profile->id }}
                    </div>
                </div>
            </div>

            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.hireme.index') }}">Back to HireMe</a>
                <a class="btn" href="{{ route('admin.hireme.requests.index', ['q' => $profile->user?->phone ?? '']) }}">Requests</a>
                @if ($profile->isJobsBlocked())
                    <form method="POST" action="{{ route('admin.hireme.profiles.unblock', $profile) }}" onsubmit="return confirm('Clear the jobs block for this professional?');">
                        @csrf
                        <button class="btn btn-primary" type="submit">Unblock jobs</button>
                    </form>
                @endif
                @if ($profile->user)
                    <a class="btn" href="{{ route('admin.users.show', $profile->user) }}">Member account</a>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Jobs</div>
                <div class="detail-value">{{ number_format($summary['requests']) }}</div>
            </div>
            <div>
                <div class="detail-label">Completed</div>
                <div class="detail-value">{{ number_format($summary['completed']) }}</div>
            </div>
            <div>
                <div class="detail-label">Open</div>
                <div class="detail-value">{{ number_format($summary['open']) }}</div>
            </div>
            <div>
                <div class="detail-label">Payouts</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($summary['payouts'], $profile->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Invoices</div>
                <div class="detail-value">{{ number_format($summary['invoices']) }}</div>
            </div>
            <div>
                <div class="detail-label">Outstanding</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($summary['outstanding'], $profile->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Commission owed</div>
                <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($summary['commission_owed'], $profile->currency) }}</div>
            </div>
            <div>
                <div class="detail-label">Sessions</div>
                <div class="detail-value">{{ number_format($summary['sessions']) }}</div>
            </div>
            <div>
                <div class="detail-label">Visible reviews</div>
                <div class="detail-value">{{ number_format($summary['reviews']) }}</div>
            </div>
            <div>
                <div class="detail-label">Commission</div>
                <div class="detail-value">{{ number_format($profile->effectiveCommissionBps() / 100, 2) }}%</div>
            </div>
            <div>
                <div class="detail-label">Rating</div>
                <div class="detail-value">{{ number_format((float) $profile->rating_avg, 2) }} ({{ number_format((int) $profile->ratings_count) }})</div>
            </div>
            <div>
                <div class="detail-label">Approved at</div>
                <div class="detail-value">{{ $profile->approved_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Last online</div>
                <div class="detail-value">{{ $profile->last_online_at?->diffForHumans() ?? 'Never' }}</div>
            </div>
            <div>
                <div class="detail-label">Updated</div>
                <div class="detail-value">{{ $profile->updated_at?->diffForHumans() ?? '—' }}</div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Wallet &amp; commission</h2>
            <span class="badge {{ ($wallet['balance'] ?? 0) < 0 ? 'is-red' : 'is-green' }}">
                {{ \App\Modules\Wallet\Support\Money::format((int) ($wallet['balance'] ?? 0), $wallet['currency'] ?? $profile->currency) }}
            </span>
        </div>
        <div class="stat-grid">
            <div class="stat is-violet">
                <span class="stat-label">Commission owed</span>
                <span class="stat-value">{{ number_format($summary['commission_owed']) }}</span>
                <span class="stat-hint">Pending unpaid commission</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">Lifetime payouts</span>
                <span class="stat-value">{{ number_format($summary['payouts']) }}</span>
                <span class="stat-hint">{{ number_format($summary['invoices']) }} invoices</span>
            </div>
            <div class="stat {{ $profile->isJobsBlocked() ? 'is-red' : 'is-gray' }}">
                <span class="stat-label">Job access</span>
                <span class="stat-value">{{ $profile->isJobsBlocked() ? 'Blocked' : 'Open' }}</span>
                <span class="stat-hint">{{ $profile->jobs_blocked_reason ?: 'Commission credit is healthy' }}</span>
            </div>
            <div class="stat is-blue">
                <span class="stat-label">Platform fee</span>
                <span class="stat-value">{{ number_format($profile->effectiveCommissionBps() / 100, 2) }}%</span>
                <span class="stat-hint">Applied to new invoices</span>
            </div>
        </div>

        <div class="form-grid" style="margin-top:16px;">
            <form class="field full" method="POST" action="{{ route('admin.hireme.profiles.adjust', $profile) }}">
                @csrf
                <label>Manual wallet adjustment</label>
                <div class="field-row" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;">
                    <div class="field" style="flex:0 0 140px;">
                        <label for="adjust_type">Direction</label>
                        <select class="select" id="adjust_type" name="type" required>
                            <option value="credit" @selected(old('type') === 'credit')>Credit</option>
                            <option value="debit" @selected(old('type') === 'debit')>Debit</option>
                        </select>
                    </div>
                    <div class="field" style="flex:0 0 160px;">
                        <label for="adjust_amount">Amount</label>
                        <input class="input" id="adjust_amount" type="number" name="amount" min="1" max="100000000" value="{{ old('amount') }}" required>
                    </div>
                    <div class="field" style="flex:1 1 260px;">
                        <label for="adjust_description">Reason</label>
                        <input class="input" id="adjust_description" type="text" name="description" maxlength="255" value="{{ old('description') }}" placeholder="Commission correction or goodwill credit" required>
                    </div>
                    <button class="btn btn-primary" type="submit">Apply adjustment</button>
                </div>
                @error('amount')
                    <div class="cell-sub" style="color:var(--danger);">{{ $message }}</div>
                @enderror
            </form>
        </div>

        @if ($walletTransactions->isNotEmpty())
            <div class="table-wrap" style="margin-top:12px;">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th class="num">Amount</th>
                            <th class="num">Balance after</th>
                            <th>Reason</th>
                            <th>When</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($walletTransactions as $transaction)
                            <tr>
                                <td><span class="badge {{ $transaction->type === 'credit' ? 'is-green' : 'is-red' }}">{{ ucfirst($transaction->type) }}</span></td>
                                <td class="num">{{ number_format((int) $transaction->amount) }}</td>
                                <td class="num">{{ number_format((int) $transaction->balance_after) }}</td>
                                <td class="cell-sub">{{ $transaction->description ?: ucfirst(str_replace('_', ' ', (string) $transaction->reason)) }}</td>
                                <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <form method="POST" action="{{ route('admin.hireme.profiles.update', $profile) }}">
        @csrf
        @method('PUT')

        @if ($errors->any())
            <section class="panel">
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            </section>
        @endif

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Identity &amp; credentials</h2>
                <span class="badge is-gray">Public profile fields</span>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="provider_type">Provider type</label>
                    <select class="select" id="provider_type" name="provider_type" required>
                        @foreach (\App\Modules\HireMe\Models\HireProfile::PROVIDER_TYPES as $option)
                            <option value="{{ $option }}" @selected(old('provider_type', $profile->provider_type) === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="profession">Profession</label>
                    <select class="select" id="profession" name="profession" required>
                        @foreach ($professions as $option)
                            <option value="{{ $option->code }}" @selected(old('profession', $profile->profession) === $option->code)>
                                {{ $option->name_en }}{{ filled($option->name_mm) ? ' · '.$option->name_mm : '' }}{{ $option->is_active ? '' : ' (hidden)' }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="business_name">Business name</label>
                    <input class="input" id="business_name" type="text" name="business_name" value="{{ old('business_name', $profile->business_name) }}" maxlength="160">
                </div>
                <div class="field">
                    <label for="license_number">Licence number</label>
                    <input class="input mono" id="license_number" type="text" name="license_number" value="{{ old('license_number', $profile->license_number) }}" maxlength="80">
                </div>
                <div class="field full">
                    <label for="headline">Headline</label>
                    <input class="input" id="headline" type="text" name="headline" value="{{ old('headline', $profile->headline) }}" maxlength="120" required>
                </div>
                <div class="field full">
                    <label for="bio">Bio</label>
                    <textarea class="input" id="bio" name="bio" rows="4" maxlength="4000">{{ old('bio', $profile->bio) }}</textarea>
                </div>
                <div class="field full">
                    <label for="credentials">Credentials</label>
                    <textarea class="input" id="credentials" name="credentials" rows="3" maxlength="4000">{{ old('credentials', $profile->credentials) }}</textarea>
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Pricing &amp; coverage</h2>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="hourly_rate">Hourly rate</label>
                    <input class="input" id="hourly_rate" type="number" name="hourly_rate" value="{{ old('hourly_rate', (int) $profile->hourly_rate) }}" min="0" max="10000000" required>
                </div>
                <div class="field">
                    <label for="currency">Currency</label>
                    <input class="input mono" id="currency" type="text" name="currency" value="{{ old('currency', $profile->currency) }}" maxlength="3" required>
                </div>
                <div class="field">
                    <label for="experience_years">Experience (years)</label>
                    <input class="input" id="experience_years" type="number" name="experience_years" value="{{ old('experience_years', (int) $profile->experience_years) }}" min="0" max="70" required>
                </div>
                <div class="field">
                    <label for="service_radius_km">Service radius (km)</label>
                    <input class="input" id="service_radius_km" type="number" name="service_radius_km" value="{{ old('service_radius_km', (int) $profile->service_radius_km) }}" min="1" max="100" required>
                </div>
                <div class="field full">
                    <label for="base_address">Base address</label>
                    <input class="input" id="base_address" type="text" name="base_address" value="{{ old('base_address', $profile->base_address) }}" maxlength="255">
                </div>
                <div class="field">
                    <label for="latitude">Latitude</label>
                    <input class="input mono" id="latitude" type="number" step="0.0000001" name="latitude" value="{{ old('latitude', $profile->latitude) }}" min="-90" max="90" placeholder="21.9588000">
                </div>
                <div class="field">
                    <label for="longitude">Longitude</label>
                    <input class="input mono" id="longitude" type="number" step="0.0000001" name="longitude" value="{{ old('longitude', $profile->longitude) }}" min="-180" max="180" placeholder="96.0891000">
                </div>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Availability &amp; moderation</h2>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="status">Profile status</label>
                    <select class="select" id="status" name="status" required>
                        @foreach (\App\Modules\HireMe\Models\HireProfile::STATUSES as $option)
                            <option value="{{ $option }}" @selected(old('status', $profile->status) === $option)>{{ ucfirst($option) }}</option>
                        @endforeach
                    </select>
                    <div class="cell-sub">Approving clears the rejection history. Rejecting or suspending takes the profile offline.</div>
                </div>
                <div class="field">
                    <label for="rejection_reason">Rejection reason</label>
                    <input class="input" id="rejection_reason" type="text" name="rejection_reason" value="{{ old('rejection_reason', $profile->rejection_reason) }}" maxlength="255" placeholder="Required when status is rejected">
                </div>
                <div class="field">
                    <label for="commission_bps">Commission override (bps)</label>
                    <input class="input" id="commission_bps" type="number" name="commission_bps" value="{{ old('commission_bps', $profile->commission_bps) }}" min="0" max="5000" placeholder="{{ $defaultCommissionBps }}">
                    <div class="cell-sub">
                        Effective now: {{ number_format($profile->effectiveCommissionBps() / 100, 2) }}% ({{ $profile->effectiveCommissionBps() }} bps).
                        Empty falls back to the profession rate, then the platform default ({{ $defaultCommissionBps }} bps · {{ $defaultCommissionBps / 100 }}%).
                    </div>
                </div>
                <div class="field">
                    <label for="jobs_blocked_at">Block jobs from</label>
                    <input class="input" id="jobs_blocked_at" type="datetime-local" name="jobs_blocked_at" value="{{ old('jobs_blocked_at', $profile->jobs_blocked_at?->format('Y-m-d\TH:i')) }}">
                    <div class="cell-sub">Leave empty to unblock this professional.</div>
                </div>
                <div class="field full">
                    <label for="jobs_blocked_reason">Jobs blocked reason</label>
                    <input class="input" id="jobs_blocked_reason" type="text" name="jobs_blocked_reason" value="{{ old('jobs_blocked_reason', $profile->jobs_blocked_reason) }}" maxlength="191">
                </div>
            </div>
            <div class="form-actions" style="padding-top:0;">
                <input type="hidden" name="is_online" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_online" value="1" @checked(old('is_online', $profile->is_online))>
                    Online
                </label>
                <input type="hidden" name="available_now" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="available_now" value="1" @checked(old('available_now', $profile->available_now))>
                    Available now
                </label>
                <span class="cell-sub" style="margin:0;">Online requires an approved profile.</span>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Counters &amp; metrics</h2>
                <span class="badge is-amber">Admin override</span>
            </div>
            <div class="form-grid">
                <div class="field">
                    <label for="rating_avg">Average rating</label>
                    <input class="input" id="rating_avg" type="number" step="0.01" name="rating_avg" value="{{ old('rating_avg', $profile->rating_avg) }}" min="0" max="5" required>
                </div>
                <div class="field">
                    <label for="ratings_count">Ratings count</label>
                    <input class="input" id="ratings_count" type="number" name="ratings_count" value="{{ old('ratings_count', (int) $profile->ratings_count) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="jobs_completed">Jobs completed</label>
                    <input class="input" id="jobs_completed" type="number" name="jobs_completed" value="{{ old('jobs_completed', (int) $profile->jobs_completed) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="cancelled_jobs">Cancelled jobs</label>
                    <input class="input" id="cancelled_jobs" type="number" name="cancelled_jobs" value="{{ old('cancelled_jobs', (int) $profile->cancelled_jobs) }}" min="0" required>
                </div>
                <div class="field">
                    <label for="total_earnings">Total earnings</label>
                    <input class="input" id="total_earnings" type="number" name="total_earnings" value="{{ old('total_earnings', (int) $profile->total_earnings) }}" min="0" required>
                </div>
                <div class="field full">
                    <label for="metadata">Metadata (JSON)</label>
                    <textarea class="input mono" id="metadata" name="metadata" rows="5" placeholder="{ }">{{ old('metadata', $profile->metadata ? json_encode($profile->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '') }}</textarea>
                </div>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save profile</button>
                <a class="btn btn-muted" href="{{ route('admin.hireme.index') }}">Cancel</a>
            </div>
        </section>
    </form>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent jobs</h2>
            <a class="btn btn-sm" href="{{ route('admin.hireme.requests.index') }}">All requests</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Request</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th>Payment</th>
                        <th class="num">Agreed</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentJobs as $job)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.requests.show', $job) }}">{{ $job->code }}</a>
                                <div class="cell-sub">{{ $job->title }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $job->customer?->displayName() ?? 'Deleted customer' }}</div>
                                <div class="cell-sub mono">{{ $job->customer?->phone }}</div>
                            </td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $job->status)) }}</span></td>
                            <td>
                                <span class="badge {{ $job->payment_status === 'paid' ? 'is-green' : ($job->payment_status === 'held' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($job->payment_status) }}
                                </span>
                            </td>
                            <td class="num">{{ $job->agreed_amount ? number_format($job->agreed_amount) : '—' }}</td>
                            <td class="cell-sub">{{ $job->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">This professional has no jobs yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent sessions</h2>
            <a class="btn btn-sm" href="{{ route('admin.hireme.sessions.index', ['q' => $profile->user?->phone ?? '']) }}">All sessions</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Request</th>
                        <th>Scheduled</th>
                        <th>Status</th>
                        <th class="num">Amount</th>
                        <th class="num">Reworks</th>
                        <th>Invoices</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentSessions as $session)
                        <tr>
                            <td><a class="mono" href="{{ route('admin.hireme.sessions.show', $session) }}">#{{ $session->sequence }}</a></td>
                            <td>
                                @if ($session->request)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $session->request) }}">{{ $session->request->code }}</a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $session->scheduled_start_at?->format('M j, Y H:i') ?? '—' }}</td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $session->status)) }}</span></td>
                            <td class="num">{{ $session->amount !== null ? number_format($session->amount) : '—' }}</td>
                            <td class="num">{{ (int) $session->rework_count }}</td>
                            <td class="cell-sub">{{ $session->invoices->map(fn ($invoice) => $invoice->number)->join(', ') ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No sessions yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent invoices</h2>
            <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.index', ['q' => $profile->user?->phone ?? '']) }}">All invoices</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Request</th>
                        <th>Customer</th>
                        <th class="num">Total</th>
                        <th class="num">Payout</th>
                        <th>Commission</th>
                        <th>Status</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentInvoices as $invoice)
                        <tr>
                            <td><a class="mono" href="{{ route('admin.hireme.invoices.show', $invoice) }}">{{ $invoice->number }}</a></td>
                            <td>
                                @if ($invoice->serviceRequest)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $invoice->serviceRequest) }}">{{ $invoice->serviceRequest->code }}</a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>{{ $invoice->customer?->displayName() ?? '—' }}</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($invoice->total, $invoice->currency) }}</td>
                            <td class="num">{{ number_format($invoice->professional_payout) }}</td>
                            <td class="cell-sub">{{ ucfirst($invoice->commission_status) }}</td>
                            <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</span></td>
                            <td class="cell-sub">{{ $invoice->paid_at?->format('M j, Y') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No invoices yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Recent reviews</h2>
            <a class="btn btn-sm" href="{{ route('admin.hireme.reviews.index', ['q' => $profile->user?->phone ?? '']) }}">All reviews</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Rating</th>
                        <th>Customer</th>
                        <th>Invoice</th>
                        <th>Visibility</th>
                        <th>Comment</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentReviews as $review)
                        <tr>
                            <td>
                                <a href="{{ route('admin.hireme.reviews.show', $review) }}">
                                    <span class="badge {{ $review->rating >= 4 ? 'is-green' : ($review->rating >= 3 ? 'is-amber' : 'is-red') }}">{{ $review->rating }} / 5</span>
                                </a>
                            </td>
                            <td>{{ $review->customer?->displayName() ?? '—' }}</td>
                            <td class="mono">{{ $review->invoice?->number ?? '—' }}</td>
                            <td>
                                <span class="badge {{ $review->isHidden() ? 'is-red' : 'is-green' }}">{{ $review->isHidden() ? 'Hidden' : 'Visible' }}</span>
                            </td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $review->comment, 80) ?: '—' }}</td>
                            <td class="cell-sub">{{ $review->created_at?->format('M j, Y') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No reviews yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
