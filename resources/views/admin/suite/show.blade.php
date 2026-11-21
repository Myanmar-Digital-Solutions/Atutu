@extends('admin.layouts.app')

@section('title', $workspace->name)
@section('heading', 'Workspace · '.$workspace->name)
@section('subheading', $workspace->slug.' · '.($workspace->category ? ucfirst($workspace->category) : 'No category').' · '.$workspace->currency)

@section('content')
    @php
        $roleBadges = [
            'owner' => 'is-violet',
            'admin' => 'is-blue',
            'manager' => 'is-green',
            'agent' => 'is-amber',
            'viewer' => 'is-gray',
        ];
        $statusBadges = [
            'active' => 'is-green',
            'invited' => 'is-blue',
            'suspended' => 'is-amber',
        ];
        $months = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    @endphp

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Seats used</span>
            <span class="stat-value">{{ number_format($seats['used']) }}</span>
            <span class="stat-hint">of {{ number_format($seats['allowed']) }} allowed</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Seats left</span>
            <span class="stat-value">{{ number_format($seats['remaining']) }}</span>
            <span class="stat-hint">The merchant adds people from the suite itself</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Plan</span>
            <span class="stat-value" style="font-size: 18px;">{{ $seats['plan'] ?? 'Free seats' }}</span>
            <span class="stat-hint">{{ $seats['plan'] === null ? 'No subscription behind this workspace' : 'Seat allowance comes from the subscription' }}</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Fiscal year</span>
            <span class="stat-value" style="font-size: 18px;">{{ $months[$workspace->fiscalYearStartMonth()] ?? '—' }}</span>
            <span class="stat-hint">{{ $workspace->timezone ?: 'Server timezone' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">The business behind it</h2>
            <span class="cell-sub">Private workspace detail; only what the owner chose to fill in is here</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <tbody>
                    <tr>
                        <th>Owner</th>
                        <td>
                            @if ($workspace->owner)
                                <a href="{{ route('admin.users.show', $workspace->owner) }}">{{ $workspace->owner->name }}</a>
                                <span class="cell-sub">{{ $workspace->owner->username ?? '' }}</span>
                            @else
                                <span class="cell-sub">No owner on record</span>
                            @endif
                        </td>
                        <th>Status</th>
                        <td>
                            <span class="badge {{ $workspace->status === 'active' ? 'is-green' : 'is-amber' }}">{{ ucfirst($workspace->status) }}</span>
                        </td>
                    </tr>
                    <tr>
                        <th>Directory listing</th>
                        <td>
                            @if ($workspace->directory)
                                <a href="{{ route('admin.miniapps.businesses.show', $workspace->directory) }}">{{ $workspace->directory->name }}</a>
                            @else
                                <span class="cell-sub">Not linked to a public listing</span>
                            @endif
                        </td>
                        <th>Opened</th>
                        <td><span class="cell-sub">{{ $workspace->created_at->toDayDateTimeString() }}</span></td>
                    </tr>
                    <tr>
                        <th>Industry</th>
                        <td>{{ $workspace->industry ?: '—' }}</td>
                        <th>Website</th>
                        <td>{{ $workspace->website ?: '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Who holds a seat</h2>
            <span class="cell-sub">A seat carries a workspace role and, where the merchant set one, a per-app override</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Person</th>
                        <th>Role</th>
                        <th>Job title</th>
                        <th>Per-app roles</th>
                        <th>Status</th>
                        <th>Joined</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($members as $member)
                        <tr>
                            <td>
                                @if ($member->user)
                                    <a href="{{ route('admin.users.show', $member->user) }}"><strong>{{ $member->user->name }}</strong></a>
                                @else
                                    <span class="cell-sub">Account #{{ $member->user_id }}</span>
                                @endif
                            </td>
                            <td><span class="badge {{ $roleBadges[$member->role] ?? 'is-gray' }}">{{ ucfirst($member->role) }}</span></td>
                            <td>{{ $member->job_title ?: '—' }}</td>
                            <td>
                                @forelse ($member->app_roles ?? [] as $app => $role)
                                    <span class="badge {{ $roleBadges[$role] ?? 'is-gray' }}">{{ \App\Modules\Suite\Support\SuiteApps::name((string) $app) }}: {{ ucfirst($role) }}</span>
                                @empty
                                    <span class="cell-sub">Workspace role only</span>
                                @endforelse
                            </td>
                            <td><span class="badge {{ $statusBadges[$member->status] ?? 'is-gray' }}">{{ ucfirst($member->status) }}</span></td>
                            <td><span class="cell-sub">{{ $member->joined_at?->toDateString() ?? 'Not joined yet' }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><span class="cell-sub">Nobody holds a seat in this workspace.</span></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What each app is set up to do</h2>
            <span class="cell-sub">Validated and saved by the owning app — this page only reads them back</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>App</th>
                        <th>Who may write</th>
                        <th>Who may configure</th>
                        <th class="num">Settings saved</th>
                        <th>Last touched</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($apps as $slug)
                        @php
                            $meta = \App\Modules\Suite\Support\SuiteApps::app($slug);
                            $row = $settings[$slug] ?? null;
                        @endphp
                        <tr>
                            <td><strong>{{ $meta['name'] }}</strong><span class="cell-sub">{{ $meta['module'] }} module</span></td>
                            <td><span class="badge {{ $roleBadges[$meta['write']] ?? 'is-gray' }}">{{ ucfirst($meta['write']) }} and above</span></td>
                            <td><span class="badge {{ $roleBadges[$meta['manage']] ?? 'is-gray' }}">{{ ucfirst($meta['manage']) }} and above</span></td>
                            <td class="num">{{ $row ? count($row->settings ?? []) : 0 }}</td>
                            <td><span class="cell-sub">{{ $row?->updated_at?->toDayDateTimeString() ?? 'Never configured' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="panel-body">
            <p class="cell-sub" style="margin: 0;">
                Books writes its journal here and nothing else counts the same money: the wallet stays the authority for what a
                business actually holds. A number you do not see on this page was never posted — an empty report is shown as
                empty rather than as zero.
            </p>
        </div>
    </section>

    <div class="form-actions">
        <a class="btn" href="{{ route('admin.suite.index') }}">All workspaces</a>
    </div>
@endsection
