@extends('admin.layouts.app')

@section('title', 'Recurring donations')
@section('heading', 'Donations')
@section('subheading', 'Schedules, pledge value and donor retention')

@section('content')
    @php($currency = config('atutu.donations.currency', 'MMK'))

    @include('admin.donations.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Plans</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">All recurring schedules</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Active</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Charged on schedule</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Paused</span>
            <span class="stat-value">{{ number_format($stats['paused']) }}</span>
            <span class="stat-hint">Temporarily stopped</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Cancelled</span>
            <span class="stat-value">{{ number_format($stats['cancelled']) }}</span>
            <span class="stat-hint">Ended by donor or admin</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Pledged per run</span>
            <span class="stat-value">{{ number_format($stats['pledged']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} from active plans</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.donations.recurring') }}">
                <select class="select" name="campaign_id" onchange="this.form.submit()">
                    <option value="0">All campaigns</option>
                    @foreach ($campaignOptions as $option)
                        <option value="{{ $option->id }}" @selected($campaignId === $option->id)>{{ $option->title }}</option>
                    @endforeach
                </select>
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="all" @selected($status === 'all')>All statuses</option>
                    @foreach (\App\Modules\Donations\Models\DonationRecurringPlan::STATUSES as $option)
                        <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($status !== 'all' || $campaignId > 0)
                    <a class="btn btn-muted" href="{{ route('admin.donations.recurring') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Donor</th>
                        <th>Campaign</th>
                        <th class="num">Amount</th>
                        <th>Frequency</th>
                        <th>Status</th>
                        <th>Next run</th>
                        <th class="num">Failures</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($plans as $plan)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $plan->user?->displayName() ?? 'Deleted member' }}</div>
                                <div class="cell-sub mono">{{ $plan->user?->phone }}</div>
                            </td>
                            <td>
                                @if ($plan->campaign)
                                    <a href="{{ route('admin.donations.show', $plan->campaign) }}">{{ $plan->campaign->title }}</a>
                                @else
                                    <span class="cell-sub">Deleted campaign</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format((int) $plan->amount) }} <span class="cell-sub">{{ \App\Modules\Wallet\Support\Money::label($plan->currency) }}</span></td>
                            <td>{{ ucfirst($plan->frequency) }}</td>
                            <td>
                                <span class="badge {{ $plan->status === 'active' ? 'is-green' : ($plan->status === 'paused' ? 'is-amber' : 'is-gray') }}">
                                    {{ ucfirst($plan->status) }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $plan->status === 'active' ? $plan->next_run_at?->format('M j, Y') : '—' }}</td>
                            <td class="num">{{ number_format((int) $plan->failures) }}</td>
                            <td>
                                @if ($plan->status !== 'cancelled')
                                    <div style="display:flex;gap:6px;">
                                        <form method="POST" action="{{ route('admin.donations.recurring.status', $plan) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="{{ $plan->status === 'active' ? 'pause' : 'resume' }}">
                                            <button class="btn btn-sm btn-muted" type="submit">
                                                {{ $plan->status === 'active' ? 'Pause' : 'Resume' }}
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.donations.recurring.status', $plan) }}">
                                            @csrf
                                            <input type="hidden" name="action" value="cancel">
                                            <button class="btn btn-sm btn-muted" type="submit">Cancel</button>
                                        </form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No recurring donations match these filters.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $plans])
        </div>
    </section>
@endsection
