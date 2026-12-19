@extends('admin.layouts.app')

@php
    $bytes = fn (?int $value): string => \App\Modules\Cloud\Support\CloudBytes::format($value);
    $money = fn (?int $value): string => \App\Modules\Wallet\Support\Money::format((int) $value, $quota->currency());
@endphp

@section('title', 'Cloud storage')
@section('heading', 'Cloud storage')
@section('subheading', 'The paid locker — what members hold, what they pay, and what happens when they hold more')

@section('content')
    @include('admin.cloud.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Bytes held</span>
            <span class="stat-value">{{ $bytes($stats['bytes']) }}</span>
            <span class="stat-hint">{{ number_format($stats['files']) }} files · {{ number_format($stats['members_storing']) }} members</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Paying members</span>
            <span class="stat-value">{{ number_format($stats['paying_members']) }}</span>
            <span class="stat-hint">{{ number_format($stats['gb_sold']) }} GB of windows in period</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Lifetime revenue</span>
            <span class="stat-value">{{ $money($stats['revenue']) }}</span>
            <span class="stat-hint">Every wallet charge for storage</span>
        </div>
        <div class="stat">
            <span class="stat-label">Est. MRR</span>
            <span class="stat-value">{{ $money($stats['mrr']) }}</span>
            <span class="stat-hint">Current windows at their monthly rate</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">In the trash</span>
            <span class="stat-value">{{ $bytes($stats['trash_bytes']) }}</span>
            <span class="stat-hint">Still paying rent until the window closes</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Over quota</span>
            <span class="stat-value">{{ number_format($stats['over_quota']) }}</span>
            <span class="stat-hint">{{ ucfirst($quota->policy()) }} policy · {{ $stats['purged_files'] }} files already purged</span>
        </div>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">New purchases</h2>
                <a class="btn btn-sm" href="{{ route('admin.cloud.revenue') }}">Revenue</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $series, 'label' => 'Storage purchases'])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Storage revenue</h2>
                <a class="btn btn-sm" href="{{ route('admin.cloud.members.export') }}">Export members CSV</a>
            </div>
            <div class="panel-body">
                @include('admin.partials.chart', ['series' => $revenueSeries, 'label' => 'Storage revenue'])
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Bytes by file kind</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $kindBreakdown])
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Bytes by where they came from</h2>
            </div>
            <div class="panel-body">
                @include('admin.partials.bar-list', ['items' => $sourceBreakdown])
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What the product is right now</h2>
            <a class="btn btn-sm" href="{{ route('admin.settings.show', 'cloud') }}">Edit in Settings</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Free allowance</th>
                        <td>{{ $quota->freeGb() }} GB per member</td>
                        <th>Price</th>
                        <td>{{ $money($quota->ratePerGb()) }} per GB per month</td>
                    </tr>
                    <tr>
                        <th>Over-quota policy</th>
                        <td>{{ ucfirst($quota->policy()) }}</td>
                        <th>Grace</th>
                        <td>{{ (int) config('atutu.cloud.over_quota.grace_days', 30) }} days before trimming</td>
                    </tr>
                    <tr>
                        <th>Counted sources</th>
                        @php
                            $counted = collect(['docscan', 'grabit', 'chat', 'moments', 'voice'])
                                ->filter(fn (string $key): bool => (bool) config('atutu.cloud.meter.'.$key, false))
                                ->values()
                                ->all();
                        @endphp
                        <td colspan="3">
                            locker{{ $counted === [] ? '' : ' · '.implode(' · ', $counted) }}
                            @if ($counted === [])
                                <span class="cell-sub">Nothing outside the locker is metered.</span>
                            @endif
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Largest lockers</h2>
                <a class="btn btn-sm" href="{{ route('admin.cloud.members') }}">All members</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th class="num">Holding</th>
                            <th class="num">Allowance</th>
                            <th>Used</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($topConsumers as $row)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        @if ($row['user'])
                                            <a href="{{ route('admin.users.show', $row['user']->id) }}">{{ $row['user']->displayName() }}</a>
                                        @else
                                            Deleted member
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">#{{ $row['user_id'] }}</div>
                                </td>
                                <td class="num mono">{{ $bytes($row['bytes']) }}</td>
                                <td class="num mono">{{ $bytes($row['allowance']) }}</td>
                                <td>
                                    <div class="bar-track">
                                        <div class="bar-fill {{ $row['percent'] >= 100 ? 'is-red' : ($row['percent'] >= 80 ? 'is-amber' : '') }}" style="width: {{ max(2, $row['percent']) }}%"></div>
                                    </div>
                                    <span class="cell-sub">{{ $row['percent'] }}%{{ $row['over_since'] ? ' · over since '.$row['over_since']->format('M j') : '' }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="empty">Nobody has stored anything yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Windows ending soon</h2>
                <a class="btn btn-sm" href="{{ route('admin.cloud.windows', ['status' => 'current']) }}">All purchases</a>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Member</th>
                            <th class="num">GB</th>
                            <th>Ends</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($expiringSoon as $subscription)
                            <tr>
                                <td>
                                    <div class="cell-main">
                                        @if ($subscription->user)
                                            <a href="{{ route('admin.users.show', $subscription->user_id) }}">{{ $subscription->user->displayName() }}</a>
                                        @else
                                            Deleted member
                                        @endif
                                    </div>
                                    <div class="cell-sub mono">{{ $subscription->plan?->name ?? 'Per-gigabyte purchase' }}</div>
                                </td>
                                <td class="num">{{ (int) $subscription->gigabytes }}</td>
                                <td>
                                    <div class="cell-main">{{ $subscription->ends_at?->format('M j, Y') ?? '—' }}</div>
                                    <div class="cell-sub">{{ $subscription->daysRemaining() }} days left · {{ $subscription->auto_renew ? 'auto-renews' : 'ends as is' }}</div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="empty">Nothing expires in the next week.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Members over their allowance</h2>
            <span class="help">Writes are blocked for these accounts; what happens to their bytes follows the policy above.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th class="num">Holding</th>
                        <th class="num">Allowance stamped</th>
                        <th>Over since</th>
                        <th>Last enforced</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($overQuota as $usage)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    @if ($usage->user)
                                        <a href="{{ route('admin.users.show', $usage->user_id) }}">{{ $usage->user->displayName() }}</a>
                                    @else
                                        Deleted member
                                    @endif
                                </div>
                                <div class="cell-sub mono">#{{ $usage->user_id }}</div>
                            </td>
                            <td class="num mono">{{ $bytes((int) $usage->metered_bytes) }}</td>
                            <td class="num mono">{{ $bytes((int) $usage->quota_bytes) }}</td>
                            <td>{{ $usage->over_since?->format('M j, Y') ?? '—' }}</td>
                            <td>{{ $usage->enforced_at?->format('M j, Y') ?? 'never' }}</td>
                            <td>
                                <form method="POST" action="{{ route('admin.cloud.enforce') }}">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $usage->user_id }}">
                                    <button class="btn btn-sm" type="submit">Re-check now</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">Every member is inside their allowance.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
