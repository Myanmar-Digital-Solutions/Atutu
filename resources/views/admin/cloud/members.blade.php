@extends('admin.layouts.app')

@php
    $bytes = fn (?int $value): string => \App\Modules\Cloud\Support\CloudBytes::format($value);
    $GB = \App\Modules\Cloud\Support\CloudBytes::GB;
@endphp

@section('title', 'Cloud storage by member')
@section('heading', 'Cloud storage')
@section('subheading', 'Who is holding bytes, what they pay for, and what the policy would do about it')

@section('content')
    @include('admin.cloud.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Give space without a charge</h2>
            <span class="help">A grant raises the member's allowance for its window and never touches their wallet.</span>
        </div>
        <form method="POST" action="{{ route('admin.cloud.grant') }}">
            @csrf
            <div class="form-grid">
                <div class="field">
                    <label for="grant-user">Member ID</label>
                    <input class="input mono" id="grant-user" type="number" name="user_id" min="1" required>
                    <div class="cell-sub">Find the id on the members table below or the member's page.</div>
                </div>
                <div class="field">
                    <label for="grant-gb">Gigabytes</label>
                    <input class="input" id="grant-gb" type="number" name="gigabytes" min="1" max="1024" value="1" required>
                </div>
                <div class="field">
                    <label for="grant-days">Days</label>
                    <input class="input" id="grant-days" type="number" name="days" min="1" max="3650" value="30" required>
                    <div class="cell-sub">Auto-renew is off: when the window ends, the allowance ends with it.</div>
                </div>
                <div class="field">
                    <label>&nbsp;</label>
                    <button class="btn btn-primary" type="submit">Grant storage</button>
                </div>
            </div>
        </form>
    </section>

    @if ($errors->any())
        <div class="error-box">{{ $errors->first() }}</div>
    @endif

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.cloud.members') }}">
                <input class="input" type="search" name="q" value="{{ request('q') }}" placeholder="Search member by phone, email, name or @handle">
                <select class="select" name="over" onchange="this.form.submit()">
                    <option value="">Everyone</option>
                    <option value="1" @selected(request('over') === '1')>Over allowance only</option>
                </select>
                <select class="select" name="sort" onchange="this.form.submit()">
                    <option value="bytes" @selected($sort[0] === 'bytes')>Most bytes</option>
                    <option value="locker" @selected($sort[0] === 'locker')>Locker bytes</option>
                    <option value="quota" @selected($sort[0] === 'quota')>Largest allowance</option>
                    <option value="counted" @selected($sort[0] === 'counted')>Recently read</option>
                </select>
                <button class="btn" type="submit">Filter</button>
                @if (request('q') || request('over'))
                    <a class="btn btn-muted" href="{{ route('admin.cloud.members') }}">Reset</a>
                @endif
            </form>
            <a class="btn" href="{{ route('admin.cloud.members.export') }}">Export CSV</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th class="num">Files</th>
                        <th class="num">Locker</th>
                        <th class="num">Metered</th>
                        <th class="num">Allowance</th>
                        <th>Used</th>
                        <th>Read</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($members as $usage)
                        @php
                            $allowance = $allowances[(int) $usage->user_id] ?? ['gb' => $freeGb, 'bytes' => $freeGb * $GB];
                            $used = (int) $usage->metered_bytes;
                            $percent = $allowance['bytes'] > 0 ? min(100, (int) round($used / $allowance['bytes'] * 100)) : ($used > 0 ? 100 : 0);
                        @endphp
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
                            <td class="num">{{ number_format((int) ($fileCounts[(int) $usage->user_id] ?? 0)) }}</td>
                            <td class="num mono">{{ $bytes((int) $usage->locker_bytes) }}</td>
                            <td class="num mono">{{ $bytes($used) }}</td>
                            <td class="num mono">
                                {{ $bytes($allowance['bytes']) }}
                                <div class="cell-sub">{{ $allowance['gb'] }} GB ({{ $freeGb }} free)</div>
                            </td>
                            <td>
                                <div class="bar-track">
                                    <div class="bar-fill {{ $percent >= 100 ? 'is-red' : ($percent >= 80 ? 'is-amber' : '') }}" style="width: {{ max(2, $percent) }}%"></div>
                                </div>
                                <span class="cell-sub">
                                    {{ $percent }}%
                                    @if ($usage->over_since)
                                        · over since {{ $usage->over_since->format('M j') }}
                                    @endif
                                </span>
                            </td>
                            <td class="cell-sub">
                                {{ $usage->counted_at?->diffForHumans() ?? 'never' }}
                                @if (! $usage->is_complete)
                                    <div class="badge is-amber tiny">Partial reading</div>
                                @endif
                            </td>
                            <td>
                                <details class="quick-actions">
                                    <summary class="btn btn-sm">Manage</summary>
                                    <div class="quick-actions-body">
                                        <form method="POST" action="{{ route('admin.cloud.enforce') }}">
                                            @csrf
                                            <input type="hidden" name="user_id" value="{{ $usage->user_id }}">
                                            <button class="btn btn-sm" type="submit">Re-check quota</button>
                                        </form>
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.users.show', $usage->user_id) }}">Open member</a>
                                    </div>
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No member has a storage reading yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $members])
        </div>
    </section>

    <p class="help">
        The allowance column is live: free tier ({{ $freeGb }} GB) plus every window still in period. The metered column is
        the last reading the platform took, which is why it can be a few minutes behind. Over-quota handling follows the
        <strong>{{ ucfirst($policy) }}</strong> policy set in Settings › Cloud Storage.
    </p>
@endsection
