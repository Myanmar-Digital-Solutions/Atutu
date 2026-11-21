@extends('admin.layouts.app')

@section('title', 'HireMe reviews')
@section('heading', 'HireMe')
@section('subheading', 'Ratings, comments, professional replies and moderation')

@section('content')
    @include('admin.hireme.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Reviews</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['replied']) }} with a reply</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Public</span>
            <span class="stat-value">{{ number_format($stats['public']) }}</span>
            <span class="stat-hint">Visible on profiles</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Removed by moderation</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Average rating</span>
            <span class="stat-value">{{ number_format($stats['average'], 2) }}</span>
            <span class="stat-hint">Visible reviews only</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Review history</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.reviews.export', request()->query()) }}">Export CSV</a>
            </div>
        </div>
        <form class="filters" method="GET" action="{{ route('admin.hireme.reviews.index') }}">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Comment, customer, professional or request">
            <select class="select" name="visibility" onchange="this.form.submit()">
                <option value="">All visibility</option>
                <option value="visible" @selected($visibility === 'visible')>Visible</option>
                <option value="hidden" @selected($visibility === 'hidden')>Hidden</option>
            </select>
            <select class="select" name="rating" onchange="this.form.submit()">
                <option value="">All ratings</option>
                @foreach ([5, 4, 3, 2, 1] as $option)
                    <option value="{{ $option }}" @selected($rating === (string) $option)>{{ $option }} star{{ $option === 1 ? '' : 's' }}</option>
                @endforeach
            </select>
            <input class="input" type="date" name="from" value="{{ request('from') }}" aria-label="From date">
            <input class="input" type="date" name="to" value="{{ request('to') }}" aria-label="To date">
            <button class="btn" type="submit">Filter</button>
            <a class="btn btn-muted" href="{{ route('admin.hireme.reviews.index') }}">Reset</a>
        </form>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Review</th>
                        <th>Rating</th>
                        <th>Customer</th>
                        <th>Professional</th>
                        <th>Request</th>
                        <th>Invoice</th>
                        <th>Visibility</th>
                        <th>Replied</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reviews as $review)
                        <tr>
                            <td>
                                <a class="mono" href="{{ route('admin.hireme.reviews.show', $review) }}">Review #{{ $review->id }}</a>
                                <div class="cell-sub">{{ \Illuminate\Support\Str::limit((string) $review->comment, 70) ?: 'No comment' }}</div>
                            </td>
                            <td>
                                <span class="badge {{ $review->rating >= 4 ? 'is-green' : ($review->rating >= 3 ? 'is-amber' : 'is-red') }}">
                                    {{ $review->rating }} / 5
                                </span>
                            </td>
                            <td>
                                <div class="cell-main">{{ $review->customer?->displayName() ?? 'Deleted customer' }}</div>
                                <div class="cell-sub mono">{{ $review->customer?->phone }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $review->professional?->displayName() ?? 'Deleted professional' }}</div>
                                <div class="cell-sub mono">{{ $review->professional?->phone }}</div>
                            </td>
                            <td>
                                @if ($review->serviceRequest)
                                    <a class="mono" href="{{ route('admin.hireme.requests.show', $review->serviceRequest) }}">{{ $review->serviceRequest->code }}</a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                @if ($review->invoice)
                                    <a class="mono" href="{{ route('admin.hireme.invoices.show', $review->invoice) }}">{{ $review->invoice->number }}</a>
                                @else
                                    <span class="cell-sub">—</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $review->isHidden() ? 'is-red' : 'is-green' }}">
                                    {{ $review->isHidden() ? 'Hidden' : 'Visible' }}
                                </span>
                                @if (! $review->is_public && ! $review->isHidden())
                                    <div class="cell-sub">Not public</div>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $review->professional_reply ? 'is-blue' : 'is-gray' }}">
                                    {{ $review->professional_reply ? 'Yes' : 'No' }}
                                </span>
                            </td>
                            <td class="cell-sub">{{ $review->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="empty">No reviews match this filter.</td>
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
