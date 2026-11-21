@extends('admin.layouts.app')

@section('title', $team->name)
@section('heading', 'Jobs')
@section('subheading', 'Crew profile, payout plan, engagements and reviews')

@section('content')
    @include('admin.jobs.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <div>
                <div class="cell-main" style="font-size:1.15rem;">
                    {{ $team->name }}
                    @if ($team->is_verified)
                        <span class="badge is-blue">Verified</span>
                    @endif
                    @if ($team->suspended_at !== null)
                        <span class="badge is-red">Suspended</span>
                    @elseif (! $team->is_active)
                        <span class="badge is-gray">Inactive</span>
                    @else
                        <span class="badge is-green">Active</span>
                    @endif
                    <span class="badge is-gray">{{ ucfirst($team->visibility) }}</span>
                </div>
                <div class="cell-sub">
                    {{ $team->profession }}
                    @if ($team->headline)
                        · {{ $team->headline }}
                    @endif
                </div>
                <div class="cell-sub">
                    Owner:
                    @if ($team->owner)
                        <a href="{{ route('admin.users.show', $team->owner_id) }}">{{ $team->owner->displayName() }}</a>
                        · {{ $team->owner->phone }}
                    @else
                        unknown
                    @endif
                    · Created {{ $team->created_at?->format('M j, Y') }}
                </div>
            </div>
            <div class="profile-actions">
                <form method="POST" action="{{ route('admin.jobs.teams.verify', $team) }}">
                    @csrf
                    <input type="hidden" name="verified" value="{{ $team->is_verified ? '0' : '1' }}">
                    <button class="btn btn-sm" type="submit">{{ $team->is_verified ? 'Unverify crew' : 'Verify crew' }}</button>
                </form>
                @if ($team->suspended_at !== null)
                    <form method="POST" action="{{ route('admin.jobs.teams.reactivate', $team) }}">
                        @csrf
                        <button class="btn btn-sm btn-primary" type="submit">Reactivate</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.jobs.teams.suspend', $team) }}" onsubmit="return confirm('Suspend this crew?');">
                        @csrf
                        <input class="input" type="text" name="reason" maxlength="500" placeholder="Suspension reason" required>
                        <button class="btn btn-sm" type="submit">Suspend</button>
                    </form>
                @endif
            </div>
        </div>

        @if ($team->suspended_at !== null)
            <div class="panel-body">
                <p class="help">Suspended {{ $team->suspended_at->format('M j, Y H:i') }} — {{ $team->suspension_reason ?: 'no reason recorded' }}.</p>
            </div>
        @endif

        <div class="stat-grid">
            <div class="stat">
                <span class="stat-label">Members</span>
                <span class="stat-value">{{ number_format($team->activeMembers->count()) }}</span>
                <span class="stat-hint">{{ $team->members()->count() }} all time</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">Completed</span>
                <span class="stat-value">{{ number_format($team->completed_engagements) }}</span>
                <span class="stat-hint">{{ number_format($totals['open_engagements']) }} open now</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Member earnings</span>
                <span class="stat-value">{{ number_format($totals['earnings']) }}</span>
                <span class="stat-hint">{{ number_format($totals['gross']) }} gross · {{ number_format($totals['fees']) }} fees</span>
            </div>
            <div class="stat is-gray">
                <span class="stat-label">Rating</span>
                <span class="stat-value">{{ number_format((float) $team->rating_avg, 2) }}</span>
                <span class="stat-hint">{{ number_format($team->reviews_count) }} published reviews</span>
            </div>
        </div>

        @if ($team->description || $team->about || ! empty($team->skills))
            <div class="panel-body">
                @if ($team->description)
                    <p>{{ $team->description }}</p>
                @endif
                @if ($team->about)
                    <p class="help">{{ \Illuminate\Support\Str::limit($team->about, 600) }}</p>
                @endif
                @if (! empty($team->skills))
                    <p>
                        @foreach ($team->skills as $skill)
                            <span class="badge is-gray tiny">{{ $skill }}</span>
                        @endforeach
                    </p>
                @endif
            </div>
        @endif
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Members and payout plan</strong>
            <span class="help">Weights are basis points of the crew payout. The lead takes the remainder.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Role</th>
                        <th>Title</th>
                        <th>Hourly rate</th>
                        <th>Payout share</th>
                        <th>Per 100,000 payout</th>
                        <th>Completed</th>
                        <th>Joined</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($team->activeMembers as $member)
                        @php($planRow = collect($payoutPlan)->firstWhere('user_id', $member->user_id))
                        <tr>
                            <td>
                                @if ($member->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $member->user_id) }}">{{ $member->user->displayName() }}</a></div>
                                    <div class="cell-sub">{{ $member->user->phone }}</div>
                                @else
                                    <span class="badge is-gray">Unknown</span>
                                @endif
                            </td>
                            <td><span class="badge {{ $member->isOwner() ? 'is-violet' : 'is-gray' }} tiny">{{ ucfirst($member->role) }}</span></td>
                            <td class="cell-sub">{{ $member->title ?: '—' }}</td>
                            <td class="num">{{ $member->hourly_rate !== null ? number_format($member->hourly_rate) : '—' }}</td>
                            <td class="num">{{ number_format(((int) ($planRow['bps'] ?? 0)) / 100, 2) }}%</td>
                            <td class="num">{{ number_format(((int) ($planRow['bps'] ?? 0)) * 10) }}</td>
                            <td class="num">{{ number_format($member->completed_count) }}</td>
                            <td class="cell-sub">{{ $member->joined_at?->format('M j, Y') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">This crew has no active members.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.teams.show', $team) }}">
                <select class="select" name="engagement_status" onchange="this.form.submit()">
                    <option value="all" @selected($engagementStatus === 'all')>All engagements</option>
                    @foreach (\App\Modules\Jobs\Models\JobTeamEngagement::STATUSES as $option)
                        <option value="{{ $option }}" @selected($engagementStatus === $option)>{{ str_replace('_', ' ', ucfirst($option)) }}</option>
                    @endforeach
                </select>
                @foreach ($engagementCounts as $statusName => $count)
                    <span class="badge is-gray tiny">{{ str_replace('_', ' ', (string) $statusName) }}: {{ number_format((int) $count) }}</span>
                @endforeach
            </form>
            <span class="badge is-gray">{{ number_format($engagements->total()) }} engagements</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Work</th>
                        <th>Kind</th>
                        <th>Lead</th>
                        <th>Agreed</th>
                        <th>Net payout</th>
                        <th>Status</th>
                        <th>Updated</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($engagements as $engagement)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($engagement->job)
                                        <a href="{{ route('admin.jobs.show', $engagement->job) }}">{{ $engagement->job->title }}</a>
                                    @elseif ($engagement->hireRequest)
                                        {{ $engagement->hireRequest->title }}
                                    @else
                                        #{{ $engagement->id }}
                                    @endif
                                </div>
                                <div class="cell-sub">Engagement #{{ $engagement->id }}{{ $engagement->hireRequest?->city ? ' · '.$engagement->hireRequest->city : '' }}</div>
                            </td>
                            <td><span class="badge is-gray tiny">{{ ucfirst($engagement->kind) }}</span></td>
                            <td class="cell-sub">{{ $engagement->lead?->displayName() ?? '—' }}</td>
                            <td class="num">{{ $engagement->agreed_amount !== null ? number_format($engagement->agreed_amount) : ($engagement->proposed_amount !== null ? number_format($engagement->proposed_amount).' proposed' : '—') }}</td>
                            <td class="num">{{ $engagement->net !== null ? number_format($engagement->net) : '—' }}</td>
                            <td>
                                @php($statusClass = match ($engagement->status) {
                                    'completed' => 'is-green',
                                    'declined', 'withdrawn', 'cancelled' => 'is-red',
                                    'accepted', 'in_progress' => 'is-blue',
                                    default => 'is-gray',
                                })
                                <span class="badge {{ $statusClass }}">{{ str_replace('_', ' ', $engagement->status) }}</span>
                            </td>
                            <td class="cell-sub">{{ $engagement->updated_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No engagements match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $engagements])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Payout audit</strong>
            <span class="help">Each row is one member share of a settled crew invoice.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>Invoice</th>
                        <th>Role</th>
                        <th>Share</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Paid</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($earnings as $earning)
                        <tr>
                            <td>
                                @if ($earning->user)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $earning->user_id) }}">{{ $earning->user->displayName() }}</a></div>
                                @else
                                    <span class="badge is-gray">Unknown</span>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $earning->invoice?->number ?? '#'.$earning->invoice_id }}</td>
                            <td class="cell-sub">{{ ucfirst($earning->role) }}</td>
                            <td class="num">{{ number_format($earning->bps / 100, 2) }}%</td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($earning->amount, $earning->currency) }}</td>
                            <td>
                                <span class="badge {{ $earning->status === 'paid' ? 'is-green' : 'is-gray' }}">{{ $earning->status }}</span>
                            </td>
                            <td class="cell-sub">{{ $earning->paid_at?->format('M j, Y H:i') ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No crew payouts yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $earnings])
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <strong>Reviews</strong>
            <div class="profile-actions">
                @foreach ($reviewCounts as $reviewStatus => $count)
                    <span class="badge is-gray tiny">{{ $reviewStatus }}: {{ number_format((int) $count) }}</span>
                @endforeach
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Rating</th>
                        <th>Work</th>
                        <th>Author</th>
                        <th>Comment</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reviews as $review)
                        <tr>
                            <td class="num">
                                {{ $review->rating }}/5
                                <div class="cell-sub">{{ $review->work_quality ? 'Q'.$review->work_quality : '' }}{{ $review->timeliness ? ' T'.$review->timeliness : '' }}{{ $review->communication ? ' C'.$review->communication : '' }}</div>
                            </td>
                            <td class="cell-sub">{{ $review->job?->title ?? ($review->engagement_id ? 'Engagement #'.$review->engagement_id : '—') }}</td>
                            <td class="cell-sub">{{ $review->author?->displayName() ?? '—' }}</td>
                            <td class="cell-sub">{{ \Illuminate\Support\Str::limit($review->comment ?: '—', 120) }}</td>
                            <td>
                                <span class="badge {{ $review->isPublished() ? 'is-green' : 'is-gray' }}">{{ $review->status }}</span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.jobs.teams.reviews.status', [$team, $review]) }}">
                                    @csrf
                                    <input type="hidden" name="status" value="{{ $review->isPublished() ? 'hidden' : 'published' }}">
                                    <button class="btn btn-sm" type="submit">{{ $review->isPublished() ? 'Hide' : 'Publish' }}</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No reviews yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $reviews])
        </div>
    </section>
@endsection
