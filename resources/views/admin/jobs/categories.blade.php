@extends('admin.layouts.app')

@section('title', 'Job categories')
@section('heading', 'Jobs')
@section('subheading', 'Demand and application volume for every job board category')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Categories in use</span>
            <span class="stat-value">{{ number_format($stats['categories']) }}</span>
            <span class="stat-hint">of {{ number_format(count(\App\Modules\Jobs\Models\JobPosting::CATEGORIES)) }} defined</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Postings</span>
            <span class="stat-value">{{ number_format($stats['postings']) }}</span>
            <span class="stat-hint">Across all categories</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Open now</span>
            <span class="stat-value">{{ number_format($stats['open']) }}</span>
            <span class="stat-hint">Accepting applications</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Applications</span>
            <span class="stat-value">{{ number_format($stats['applications']) }}</span>
            <span class="stat-hint">Across all categories</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Busiest category</span>
            <span class="stat-value">{{ number_format($stats['peak']) }}</span>
            <span class="stat-hint">Most postings in one category</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Category breakdown</h2>
            <a class="btn btn-sm" href="{{ route('admin.jobs.postings') }}">All postings</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Category</th>
                        <th class="num">Postings</th>
                        <th class="num">Open</th>
                        <th class="num">Featured</th>
                        <th class="num">Applications</th>
                        <th>Share</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($categories as $category)
                        @php
                            $share = $stats['postings'] > 0
                                ? (int) round($category['postings'] / $stats['postings'] * 100)
                                : 0;
                        @endphp
                        <tr>
                            <td class="cell-main">{{ $category['label'] }}</td>
                            <td class="num">{{ number_format($category['postings']) }}</td>
                            <td class="num">
                                @if ($category['open'] > 0)
                                    <span class="badge is-green">{{ number_format($category['open']) }}</span>
                                @else
                                    <span class="cell-sub">0</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($category['featured']) }}</td>
                            <td class="num">{{ number_format($category['applications']) }}</td>
                            <td>
                                <div class="bar-track" style="min-width:120px;">
                                    <div class="bar-fill" style="width: {{ max(2, $share) }}%;"></div>
                                </div>
                                <span class="cell-sub">{{ $share }}%</span>
                            </td>
                            <td>
                                <a class="btn btn-sm" href="{{ route('admin.jobs.postings', ['category' => $category['value']]) }}">View postings</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
