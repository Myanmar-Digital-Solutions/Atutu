@extends('admin.layouts.app')

@section('title', 'Lost & Found')
@section('heading', 'Lost & Found')
@section('subheading', 'Lost item reports, found item posts, claims and reward escrow')

@section('content')
    @php
        $postBadges = [
            'open' => 'is-green',
            'matched' => 'is-amber',
            'completed' => 'is-blue',
            'cancelled' => 'is-gray',
            'expired' => 'is-gray',
        ];
        $claimBadges = [
            'pending' => 'is-amber',
            'accepted' => 'is-blue',
            'disputed' => 'is-red',
            'completed' => 'is-green',
            'rejected' => 'is-gray',
            'withdrawn' => 'is-gray',
            'cancelled' => 'is-gray',
            'expired' => 'is-gray',
        ];
    @endphp

    @if (! $enabled)
        <div class="flash" role="status">Lost &amp; Found is currently disabled in settings. Members cannot create posts or claims.</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Posts</span>
            <span class="stat-value">{{ number_format($stats['posts']['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['posts']['open']) }} open · {{ number_format($stats['posts']['matched']) }} matched</span>
        </div>
        <div class="stat">
            <span class="stat-label">Returned</span>
            <span class="stat-value">{{ number_format($stats['posts']['completed']) }}</span>
            <span class="stat-hint">{{ number_format($stats['posts']['cancelled']) }} cancelled · {{ number_format($stats['posts']['expired']) }} expired</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Claims</span>
            <span class="stat-value">{{ number_format($stats['claims']['total']) }}</span>
            <span class="stat-hint">{{ number_format($stats['claims']['pending']) }} pending · {{ number_format($stats['claims']['accepted']) }} accepted</span>
        </div>
        <div class="stat {{ $stats['claims']['disputed'] > 0 ? 'is-red' : '' }}">
            <span class="stat-label">Disputes</span>
            <span class="stat-value">{{ number_format($stats['claims']['disputed']) }}</span>
            <span class="stat-hint">Awaiting support resolution</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Rewards held</span>
            <span class="stat-value">{{ number_format($stats['rewards']['held']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} in escrow</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Rewards paid</span>
            <span class="stat-value">{{ number_format($stats['rewards']['paid']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($currency) }} released to finders</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Filters</h2>
            <span class="cell-sub">{{ number_format($posts->total()) }} posts · {{ number_format($claims->total()) }} claims</span>
        </div>
        <form method="GET" action="{{ route('admin.lost-found.index') }}" class="filters panel-body">
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search title, number or location" maxlength="80">
            <select class="select" name="status">
                <option value="all">Any post status</option>
                @foreach ($statuses as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="type">
                <option value="all">Any type</option>
                @foreach ($types as $option)
                    <option value="{{ $option }}" @selected($type === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <select class="select" name="claim_status">
                <option value="all">Any claim status</option>
                @foreach ($claimStatuses as $option)
                    <option value="{{ $option }}" @selected($claimStatus === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary" type="submit">Apply</button>
            <a class="btn" href="{{ route('admin.lost-found.index') }}">Reset</a>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Posts</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Post</th>
                        <th>Type</th>
                        <th>Member</th>
                        <th class="num">Reward</th>
                        <th>Status</th>
                        <th class="num">Claims</th>
                        <th>Posted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($posts as $post)
                        <tr>
                            <td>
                                <a href="{{ route('admin.lost-found.posts.show', $post) }}"><strong>{{ $post->title }}</strong></a>
                                <span class="cell-sub">{{ $post->number }} · {{ ucfirst(str_replace('_', ' ', $post->category)) }}</span>
                            </td>
                            <td>
                                <span class="badge {{ $post->type === 'lost' ? 'is-blue' : 'is-amber' }}">{{ ucfirst($post->type) }}</span>
                            </td>
                            <td>
                                @if ($post->user)
                                    <a href="{{ route('admin.users.show', $post->user_id) }}">{{ $post->user->displayName() }}</a>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ($post->reward_amount > 0)
                                    {{ \App\Modules\Wallet\Support\Money::format((int) $post->reward_amount, $post->reward_currency ?: $currency) }}
                                @else
                                    <span class="cell-sub">None</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $postBadges[$post->status] ?? 'is-gray' }}">{{ $post->statusLabel() }}</span>
                            </td>
                            <td class="num">{{ number_format((int) $post->claims_count) }}</td>
                            <td>{{ $post->created_at?->format('M j, Y') }}</td>
                            <td>
                                <div class="filters">
                                    <a class="btn" href="{{ route('admin.lost-found.posts.show', $post) }}">View</a>
                                    @if (! $post->isClosed())
                                        <form method="POST" action="{{ route('admin.lost-found.posts.cancel', $post) }}" onsubmit="return confirm('Cancel this post and refund any held reward?');">
                                            @csrf
                                            <input class="input" type="text" name="reason" maxlength="255" placeholder="Reason (optional)">
                                            <button class="btn btn-danger" type="submit">Cancel</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No posts match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $posts->links() }}</div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Claims</h2>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Claim</th>
                        <th>Post</th>
                        <th>Claimant</th>
                        <th class="num">Reward</th>
                        <th>Status</th>
                        <th>Opened</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($claims as $claim)
                        <tr>
                            <td>#{{ $claim->id }}</td>
                            <td>
                                @if ($claim->post)
                                    <a href="{{ route('admin.lost-found.posts.show', $claim->post) }}"><strong>{{ $claim->post->title }}</strong></a>
                                    <span class="cell-sub">{{ $claim->post->number }} · {{ ucfirst($claim->post->type) }}</span>
                                @else
                                    <span class="cell-sub">Deleted post</span>
                                @endif
                            </td>
                            <td>
                                @if ($claim->claimant)
                                    <a href="{{ route('admin.users.show', $claim->claimant_id) }}">{{ $claim->claimant->displayName() }}</a>
                                @else
                                    <span class="cell-sub">Deleted member</span>
                                @endif
                            </td>
                            <td class="num">
                                @if ($claim->reward_amount > 0)
                                    {{ \App\Modules\Wallet\Support\Money::format((int) $claim->reward_amount, $claim->reward_currency ?: $currency) }}
                                @else
                                    <span class="cell-sub">None</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $claimBadges[$claim->status] ?? 'is-gray' }}">{{ $claim->statusLabel() }}</span>
                            </td>
                            <td>{{ $claim->created_at?->format('M j, Y') }}</td>
                            <td><a class="btn" href="{{ route('admin.lost-found.claims.show', $claim) }}">Review</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty">No claims match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="panel-body">{{ $claims->links() }}</div>
    </section>
@endsection
