@extends('admin.layouts.app')

@section('title', 'Creator books')
@section('heading', 'Shop')
@section('subheading', 'Review eBooks uploaded by authors and publishers without a seller account')

@section('content')
    @include('admin.shop.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($totals['draft']) }}</span>
            <span class="stat-hint">Not submitted yet</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Awaiting review</span>
            <span class="stat-value">{{ number_format($totals['pending']) }}</span>
            <span class="stat-hint">Submitted for approval</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Live</span>
            <span class="stat-value">{{ number_format($totals['approved']) }}</span>
            <span class="stat-hint">Approved and on sale</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Returned</span>
            <span class="stat-value">{{ number_format($totals['rejected']) }}</span>
            <span class="stat-hint">Waiting on the creator</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.shop.contributors.index') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title or creator">
                <select class="select" name="status" onchange="this.form.submit()">
                    <option value="pending" @selected($status === 'pending')>Awaiting review</option>
                    <option value="draft" @selected($status === 'draft')>Drafts</option>
                    <option value="approved" @selected($status === 'approved')>Live</option>
                    <option value="rejected" @selected($status === 'rejected')>Returned</option>
                    <option value="all" @selected($status === 'all')>All contributions</option>
                </select>
            </form>
            <a class="btn btn-muted btn-sm" href="{{ route('admin.shop.ebooks.index') }}">All eBooks</a>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Book</th>
                        <th>Creator</th>
                        <th>Price</th>
                        <th>Royalties</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($books as $book)
                        @php
                            $isDraft = $book->submission_status === \App\Modules\Shop\Models\Product::SUBMISSION_PENDING && $book->submitted_at === null;
                            $isPending = $book->submission_status === \App\Modules\Shop\Models\Product::SUBMISSION_PENDING && $book->submitted_at !== null;
                            $splitTotal = (int) $book->royaltySplits->sum('share_bps');
                        @endphp
                        <tr>
                            <td>
                                <div style="display:flex;gap:10px;align-items:center;">
                                    @if ($book->image_url)
                                        <img src="{{ $book->image_url }}" alt="" class="thumb">
                                    @endif
                                    <div>
                                        <strong>{{ $book->name }}</strong>
                                        <div class="muted small">
                                            {{ $book->slug }}
                                            @if ($book->publisher)
                                                · {{ $book->publisher->name }}
                                            @endif
                                        </div>
                                        @if ($book->review_note)
                                            <div class="muted small">Note: {{ $book->review_note }}</div>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td>
                                @if ($book->contributor)
                                    {{ $book->contributor->name }}
                                    <div class="muted small">{{ $book->contributor->phone }}</div>
                                @else
                                    <span class="muted small">Account removed</span>
                                @endif
                            </td>
                            <td>{{ \App\Modules\Wallet\Support\Money::format((int) $book->effectivePrice(), $book->currency) }}</td>
                            <td>
                                @if ($book->royaltySplits->isEmpty())
                                    <span class="muted small">No credits</span>
                                @else
                                    {{ number_format($splitTotal / 100, 2) }}%
                                    <div class="muted small">{{ $book->royaltySplits->count() }} credit(s)</div>
                                @endif
                            </td>
                            <td>
                                @if ($isDraft)
                                    <span class="badge tiny">Draft</span>
                                @elseif ($isPending)
                                    <span class="badge tiny is-amber">Awaiting review</span>
                                @elseif ($book->submission_status === \App\Modules\Shop\Models\Product::SUBMISSION_APPROVED)
                                    <span class="badge tiny {{ $book->is_active ? 'is-green' : 'is-red' }}">
                                        {{ $book->is_active ? 'Live' : 'Hidden' }}
                                    </span>
                                @else
                                    <span class="badge tiny is-red">Returned</span>
                                @endif
                            </td>
                            <td>
                                <span class="muted small">
                                    {{ $book->submitted_at?->format('Y-m-d H:i') ?? '—' }}
                                </span>
                            </td>
                            <td class="row-actions">
                                <a class="btn btn-sm" href="{{ route('admin.shop.products.edit', $book) }}">Inspect</a>
                                @if ($isPending || $book->submission_status === \App\Modules\Shop\Models\Product::SUBMISSION_APPROVED)
                                    <form method="POST" action="{{ route('admin.shop.contributors.approve', $book) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-primary" type="submit">Approve</button>
                                    </form>
                                @endif
                                @if ($isPending || $book->submission_status === \App\Modules\Shop\Models\Product::SUBMISSION_APPROVED)
                                    <form method="POST" action="{{ route('admin.shop.contributors.reject', $book) }}" class="inline-form">
                                        @csrf
                                        <input class="input" type="text" name="note" maxlength="500" required
                                            placeholder="Why return it?">
                                        <button class="btn btn-sm btn-muted" type="submit">
                                            {{ $isPending ? 'Return' : 'Unpublish' }}
                                        </button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="muted">No creator books in this view.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($books->count())
            <div class="panel-body">
                @include('admin.partials.pagination', ['paginator' => $books])
            </div>
        @endif
    </section>
@endsection
