@extends('admin.layouts.app')

@section('title', 'Trade verifications')
@section('heading', 'Trade')
@section('subheading', 'KYB queue for supplier and buyer organizations')

@section('content')
    @include('admin.trades.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-amber">
            <span class="stat-label">Pending</span>
            <span class="stat-value">{{ number_format($stats['pending']) }}</span>
            <span class="stat-hint">Awaiting review</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Approved</span>
            <span class="stat-value">{{ number_format($stats['approved']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Rejected</span>
            <span class="stat-value">{{ number_format($stats['rejected']) }}</span>
            <span class="stat-hint">All time</span>
        </div>
        <div class="stat">
            <span class="stat-label">Verified organizations</span>
            <span class="stat-value">{{ number_format($stats['verified_organizations']) }}</span>
            <span class="stat-hint">of {{ number_format($stats['organizations']) }} registered</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring soon</span>
            <span class="stat-value">{{ number_format($stats['expiring_organizations']) }}</span>
            <span class="stat-hint">Within {{ $reminderDays }} days</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Expired</span>
            <span class="stat-value">{{ number_format($stats['expired_organizations']) }}</span>
            <span class="stat-hint">Renewal needed</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Expiring verifications</h2>
                <p class="panel-sub">Approvals lapsing within {{ $reminderDays }} days. Reminders run daily.</p>
            </div>
            <form method="POST" action="{{ route('admin.trades.verifications.sweep') }}">
                @csrf
                <button class="btn" type="submit">Run reminder &amp; expiry sweep</button>
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Organization</th>
                        <th>Tier</th>
                        <th>Expires</th>
                        <th>Days left</th>
                        <th>Renewal</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($expiring as $organization)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $organization->name }}</div>
                                <div class="cell-sub">{{ $organization->country_code }} · org #{{ $organization->id }}</div>
                            </td>
                            <td class="cell-main">{{ ucfirst($organization->tier) }}</td>
                            <td class="cell-sub">{{ optional($organization->verification_expires_at)->format('M j, Y') }}</td>
                            <td class="cell-sub">{{ (int) ceil(max(0, $organization->verification_expires_at->timestamp - now()->timestamp) / 86400) }}</td>
                            <td>
                                @if ($organization->pending_verifications_count > 0)
                                    <span class="badge is-amber">In review</span>
                                @else
                                    <span class="badge is-gray">Not submitted</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No verified organizations are expiring in this window.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.trades.verifications') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search organization or level">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Trade\Models\TradeVerification::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <select class="select" name="level" onchange="this.form.submit()">
                    <option value="all" @selected($level === 'all')>All levels</option>
                    @foreach (\App\Modules\Trade\Models\TradeVerification::LEVELS as $option)
                        <option value="{{ $option }}" @selected($level === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $status !== \App\Modules\Trade\Models\TradeVerification::STATUS_PENDING || $level !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.trades.verifications') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($verifications->total()) }} requests</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Organization</th>
                        <th>Level</th>
                        <th>Documents</th>
                        <th>Submitted</th>
                        <th>Review</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($verifications as $verification)
                        <tr>
                            <td>
                                @if ($verification->organization)
                                    <div class="cell-main">{{ $verification->organization->name }}</div>
                                    <div class="cell-sub">
                                        {{ ucfirst($verification->organization->kind) }}
                                        · {{ $verification->organization->country_code }}
                                        · org #{{ $verification->organization_id }}
                                    </div>
                                @else
                                    <span class="badge is-gray">Deleted organization</span>
                                @endif
                            </td>
                            <td class="cell-main">{{ ucfirst(str_replace('_', ' ', $verification->level)) }}</td>
                            <td>
                                @php($documents = is_array($verification->documents) ? $verification->documents : [])
                                @forelse ($documents as $document)
                                    <div class="cell-sub">
                                        <span class="badge is-gray">{{ is_array($document) ? ($document['label'] ?? 'Document') : 'Document' }}</span>
                                        @if (is_array($document) && ! empty($document['path']))
                                            <span class="mono">{{ \Illuminate\Support\Str::limit((string) $document['path'], 60) }}</span>
                                        @endif
                                    </div>
                                @empty
                                    <span class="cell-sub">No files</span>
                                @endforelse
                            </td>
                            <td class="cell-sub">
                                {{ optional($verification->submitted_at)->format('M j, Y H:i') ?? '—' }}
                                @if ($verification->submitter)
                                    <div>{{ $verification->submitter->displayName() }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($verification->reviewer)
                                    <div>{{ $verification->reviewer->displayName() }}</div>
                                    <div>{{ optional($verification->reviewed_at)->format('M j, Y H:i') }}</div>
                                @else
                                    —
                                @endif
                                @if ($verification->review_note)
                                    <div>{{ \Illuminate\Support\Str::limit($verification->review_note, 80) }}</div>
                                @endif
                            </td>
                            <td>
                                @php($verificationBadge = match ($verification->status) {
                                    'approved' => 'is-green',
                                    'rejected' => 'is-red',
                                    'expired' => 'is-gray',
                                    default => 'is-amber',
                                })
                                <span class="badge {{ $verificationBadge }}">{{ ucfirst($verification->status) }}</span>
                                @if ($verification->expires_at)
                                    <div class="cell-sub">Expires {{ $verification->expires_at->format('M j, Y') }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($verification->status === \App\Modules\Trade\Models\TradeVerification::STATUS_PENDING)
                                    <form method="POST" action="{{ route('admin.trades.verifications.approve', $verification) }}"
                                          style="display:flex;gap:6px;align-items:center;margin-bottom:6px;">
                                        @csrf
                                        <input class="input" type="text" name="note" maxlength="500" placeholder="Approval note (optional)" style="min-width:180px;">
                                        <button class="btn btn-sm btn-primary" type="submit">Approve</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.trades.verifications.reject', $verification) }}"
                                          style="display:flex;gap:6px;align-items:center;">
                                        @csrf
                                        <input class="input" type="text" name="reason" maxlength="500" placeholder="Rejection reason" required style="min-width:180px;">
                                        <button class="btn btn-sm" type="submit">Reject</button>
                                    </form>
                                @else
                                    <span class="cell-sub">Reviewed</span>
                                @endif
                                @if ($verification->organization)
                                    <form method="POST" action="{{ route('admin.trades.organizations.screen', $verification->organization) }}" style="margin-top:6px;">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">Screen sanctions</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No verification requests match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $verifications])
        </div>
    </section>
@endsection
