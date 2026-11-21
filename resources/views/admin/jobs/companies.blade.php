@extends('admin.layouts.app')

@section('title', 'Company pages')
@section('heading', 'Jobs')
@section('subheading', 'LinkedIn-style company pages, their followers and verification')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Company pages</span>
            <span class="stat-value">{{ number_format($stats['companies']) }}</span>
            <span class="stat-hint">Created by employers and businesses</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Public</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible on the job board</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Verified</span>
            <span class="stat-value">{{ number_format($stats['verified']) }}</span>
            <span class="stat-hint">Carrying the trust badge</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">With open roles</span>
            <span class="stat-value">{{ number_format($stats['with_open']) }}</span>
            <span class="stat-hint">At least one live posting</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Followers</span>
            <span class="stat-value">{{ number_format($stats['followers']) }}</span>
            <span class="stat-hint">Company alert subscriptions</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Easy Apply jobs</span>
            <span class="stat-value">{{ number_format($stats['easy_apply']) }}</span>
            <span class="stat-hint">Open postings using candidate profiles</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.companies.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search by name, slug, industry or headquarters">
                <select class="input" name="industry">
                    <option value="">All industries</option>
                    @foreach ($industries as $row)
                        <option value="{{ $row->industry }}" @selected($industry === $row->industry)>
                            {{ $row->industry }} ({{ number_format((int) $row->total) }})
                        </option>
                    @endforeach
                </select>
                <select class="input" name="status">
                    @foreach ([
                        'all' => 'Any status',
                        'active' => 'Public only',
                        'inactive' => 'Hidden only',
                        'verified' => 'Verified only',
                        'unverified' => 'Unverified only',
                    ] as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $industry !== '' || $status !== 'all')
                    <a class="btn btn-muted" href="{{ route('admin.jobs.companies.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($companies->total()) }} pages</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Company</th>
                        <th>Owner</th>
                        <th class="num">Open</th>
                        <th class="num">Postings</th>
                        <th class="num">Followers</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($companies as $company)
                        <tr>
                            <td>
                                <div class="cell-main">{{ $company->name }}</div>
                                <div class="cell-sub">
                                    /{{ $company->slug }}
                                    @if ($company->industry)
                                        · {{ $company->industry }}
                                    @endif
                                    @if ($company->headquarters)
                                        · {{ $company->headquarters }}
                                    @endif
                                </div>
                            </td>
                            <td>
                                @if ($company->business_id)
                                    <div class="cell-main"><a href="{{ route('admin.miniapps.businesses.show', $company->business_id) }}">{{ $company->business?->name ?: 'Business #'.$company->business_id }}</a></div>
                                    <div class="cell-sub">Business page</div>
                                @elseif ($company->creator)
                                    <div class="cell-main"><a href="{{ route('admin.users.show', $company->created_by) }}">{{ $company->creator->displayName() }}</a></div>
                                    <div class="cell-sub">Employer created</div>
                                @else
                                    <span class="cell-sub">System created</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ((int) $company->open_postings_count > 0)
                                    <span class="badge is-green">{{ number_format($company->open_postings_count) }}</span>
                                @else
                                    <span class="cell-sub">0</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($company->postings_count) }}</td>
                            <td class="num">{{ number_format($company->follows_count) }}</td>
                            <td>
                                <span class="badge {{ $company->is_active ? 'is-green' : 'is-gray' }}">{{ $company->is_active ? 'Public' : 'Hidden' }}</span>
                                @if ($company->isVerified())
                                    <span class="badge is-blue">Verified</span>
                                @endif
                                @if ($company->company_size && $company->company_size !== \App\Modules\Jobs\Models\JobCompany::SIZE_UNKNOWN)
                                    <div class="cell-sub">{{ $company->company_size }} employees</div>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.jobs.postings', ['q' => $company->name]) }}">Postings</a>
                                    <form method="POST" action="{{ route('admin.jobs.companies.toggle', $company) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $company->is_active ? 'Hide' : 'Publish' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.jobs.companies.verify', $company) }}">
                                        @csrf
                                        <button class="btn btn-sm" type="submit">{{ $company->isVerified() ? 'Remove badge' : 'Verify' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No company pages match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $companies])
        </div>
    </section>
@endsection
