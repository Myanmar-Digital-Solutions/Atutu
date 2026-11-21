@extends('admin.layouts.app')

@section('title', 'HireMe review #'.$review->id)
@section('heading', 'HireMe')
@section('subheading', 'Review #'.$review->id.' · '.($review->professional?->displayName() ?? 'Deleted professional').' · '.$review->rating.' / 5')

@section('content')
    @include('admin.hireme.partials.tabs')

    <div class="stat-grid">
        <div class="stat {{ $review->rating >= 4 ? 'is-green' : ($review->rating >= 3 ? 'is-amber' : 'is-red') }}">
            <span class="stat-label">Rating</span>
            <span class="stat-value">{{ $review->rating }} / 5</span>
            <span class="stat-hint">{{ ucfirst($review->reviewer_role) }} review</span>
        </div>
        <div class="stat {{ $review->isHidden() ? 'is-red' : 'is-green' }}">
            <span class="stat-label">Visibility</span>
            <span class="stat-value">{{ $review->isHidden() ? 'Hidden' : 'Visible' }}</span>
            <span class="stat-hint">{{ $review->is_public ? 'Public review' : 'Private review' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Tags</span>
            <span class="stat-value">{{ number_format(count($review->tags ?? [])) }}</span>
            <span class="stat-hint">Applied to this review</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Reply</span>
            <span class="stat-value">{{ $review->professional_reply ? 'Yes' : 'No' }}</span>
            <span class="stat-hint">{{ $review->replied_at ? 'Replied '.$review->replied_at->format('M j') : 'Awaiting reply' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Review detail</h2>
            <div style="display:flex;gap:8px;">
                <a class="btn btn-sm" href="{{ route('admin.hireme.reviews.index') }}">Back to reviews</a>
                @if ($review->serviceRequest)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.requests.show', $review->serviceRequest) }}">Open request</a>
                @endif
                @if ($review->invoice)
                    <a class="btn btn-sm" href="{{ route('admin.hireme.invoices.show', $review->invoice) }}">Open invoice</a>
                @endif
            </div>
        </div>
        <div class="detail-grid">
            <div>
                <div class="detail-label">Rating</div>
                <div class="detail-value">
                    <span class="badge {{ $review->rating >= 4 ? 'is-green' : ($review->rating >= 3 ? 'is-amber' : 'is-red') }}">{{ $review->rating }} / 5</span>
                </div>
            </div>
            <div>
                <div class="detail-label">Visibility</div>
                <div class="detail-value">
                    <span class="badge {{ $review->isHidden() ? 'is-red' : 'is-green' }}">{{ $review->isHidden() ? 'Hidden' : 'Visible' }}</span>
                </div>
            </div>
            <div>
                <div class="detail-label">Public</div>
                <div class="detail-value">{{ $review->is_public ? 'Yes' : 'No' }}</div>
            </div>
            <div>
                <div class="detail-label">Reviewer role</div>
                <div class="detail-value">{{ ucfirst($review->reviewer_role) }}</div>
            </div>
            <div>
                <div class="detail-label">Customer</div>
                <div class="detail-value">{{ $review->customer?->displayName() ?? 'Deleted customer' }}</div>
            </div>
            <div>
                <div class="detail-label">Professional</div>
                <div class="detail-value">{{ $review->professional?->displayName() ?? 'Deleted professional' }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $review->created_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Hidden at</div>
                <div class="detail-value">
                    {{ $review->hidden_at?->format('M j, Y H:i') ?? '—' }}
                    @if ($review->hiddenBy)
                        <div class="cell-sub">by {{ $review->hiddenBy->displayName() }}</div>
                    @endif
                </div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Customer comment</h2>
        </div>
        <div class="panel-body">
            <p class="review-quote">{{ $review->comment ?: 'No comment provided.' }}</p>
            @if (is_array($review->tags) && $review->tags !== [])
                <div class="pill-row" style="margin-top:14px;">
                    @foreach ($review->tags as $tag)
                        <span class="badge is-gray">{{ $tag }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @if (is_array($review->dimensions) && $review->dimensions !== [])
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Rating dimensions</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Dimension</th>
                            <th class="num">Score</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($review->dimensions as $dimension => $score)
                            <tr>
                                <td>{{ ucfirst(str_replace('_', ' ', (string) $dimension)) }}</td>
                                <td class="num">{{ is_numeric($score) ? number_format((float) $score, 1) : $score }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($review->professional_reply)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Professional reply</h2>
                <span class="cell-sub">{{ $review->replied_at?->format('M j, Y H:i') ?? '' }}</span>
            </div>
            <div class="panel-body">
                <p class="review-quote">{{ $review->professional_reply }}</p>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Moderation</h2>
        </div>
        <div class="panel-body action-stack">
            @if ($review->isHidden())
                <form class="inline-form" method="POST" action="{{ route('admin.hireme.reviews.unhide', $review) }}" onsubmit="return confirm('Restore this review to the professional profile?');">
                    @csrf
                    <div class="field">
                        <label>Restore review</label>
                        <div class="cell-sub">The review becomes public again and the professional rating is recomputed.</div>
                    </div>
                    <button class="btn btn-primary" type="submit">Unhide review</button>
                </form>
            @else
                <form class="inline-form" method="POST" action="{{ route('admin.hireme.reviews.hide', $review) }}" onsubmit="return confirm('Hide this review from the professional profile?');">
                    @csrf
                    <div class="field">
                        <label for="hide_reason">Hide review</label>
                        <input class="input" id="hide_reason" type="text" name="reason" maxlength="500" placeholder="Reason shown in the audit trail" required>
                    </div>
                    <button class="btn" type="submit">Hide review</button>
                </form>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Review timeline</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Event</th>
                        <th>Actor</th>
                        <th>Message</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($events as $event)
                        <tr>
                            <td class="cell-sub">{{ $event->created_at?->format('M j, Y H:i') }}</td>
                            <td class="mono">{{ $event->type }}</td>
                            <td>{{ $event->actor?->displayName() ?? 'System' }}</td>
                            <td class="cell-sub">{{ $event->message }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="empty">No review events recorded.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
