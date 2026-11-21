@extends('admin.layouts.app')

@section('title', 'Job employers')
@section('heading', 'Jobs')
@section('subheading', 'Everyone who has published a job posting')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Employers</span>
            <span class="stat-value">{{ number_format($stats['employers']) }}</span>
            <span class="stat-hint">Members who posted a job</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">With open roles</span>
            <span class="stat-value">{{ number_format($stats['with_open']) }}</span>
            <span class="stat-hint">At least one live posting</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Postings</span>
            <span class="stat-value">{{ number_format($stats['postings']) }}</span>
            <span class="stat-hint">Published by employers</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($stats['applications']) }}</span>
            <span class="stat-hint">Received by employers</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Average postings</span>
            <span class="stat-value">{{ number_format((float) $stats['average'], 1) }}</span>
            <span class="stat-hint">Per employer</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.jobs.employers.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search by name, phone, email or username">
                <button class="btn" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ route('admin.jobs.employers.index') }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($employers->total()) }} employers</span>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Employer</th>
                        <th class="num">Postings</th>
                        <th class="num">Business</th>
                        <th class="num">Open</th>
                        <th class="num">Featured</th>
                        <th class="num">Applications</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($employers as $employer)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.users.show', $employer->id) }}">{{ $employer->displayName() }}</a></div>
                                <div class="cell-sub">{{ $employer->email ?: ($employer->phone ?: 'No contact details') }}</div>
                            </td>
                            <td class="num">{{ number_format($employer->postings_count) }}</td>
                            <td class="num">
                                @if ((int) $employer->business_postings_count > 0)
                                    <span class="badge is-blue">{{ number_format($employer->business_postings_count) }}</span>
                                @else
                                    <span class="cell-sub">0</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ((int) $employer->open_postings_count > 0)
                                    <span class="badge is-green">{{ number_format($employer->open_postings_count) }}</span>
                                @else
                                    <span class="cell-sub">0</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($employer->featured_postings_count) }}</td>
                            <td class="num">{{ number_format($employer->applications_count) }}</td>
                            <td>
                                <div class="profile-actions">
                                    <a class="btn btn-sm" href="{{ route('admin.jobs.postings', ['q' => $employer->displayName()]) }}">Postings</a>
                                    <a class="btn btn-sm" href="{{ route('admin.users.show', $employer->id) }}">View member</a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No employers match this search.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $employers])
        </div>
    </section>
@endsection
