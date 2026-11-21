@extends('admin.layouts.app')

@section('title', $post->number)
@section('heading', $post->title)
@section('subheading', ucfirst($post->type).' · '.$post->number.' · posted '.$post->created_at?->format('M j, Y H:i'))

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

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ $post->title }}
                        <span class="badge {{ $post->type === 'lost' ? 'is-blue' : 'is-amber' }}">{{ ucfirst($post->type) }}</span>
                        <span class="badge {{ $postBadges[$post->status] ?? 'is-gray' }}">{{ $post->statusLabel() }}</span>
                        @if ($post->hasHeldReward())
                            <span class="badge is-violet">Reward escrowed</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ ucfirst(str_replace('_', ' ', $post->category)) }} · {{ $post->location_label }}
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.lost-found.index') }}">Back to Lost &amp; Found</a>
                @if ($post->user)
                    <a class="btn" href="{{ route('admin.users.show', $post->user_id) }}">View member</a>
                @endif
                @if (! $post->isClosed())
                    <form method="POST" action="{{ route('admin.lost-found.posts.cancel', $post) }}" class="filters" onsubmit="return confirm('Cancel this post and refund any held reward?');">
                        @csrf
                        <input class="input" type="text" name="reason" maxlength="255" placeholder="Reason (optional)">
                        <button class="btn btn-danger" type="submit">Cancel post</button>
                    </form>
                @endif
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-blue">
            <span class="stat-label">Claims</span>
            <span class="stat-value">{{ number_format($post->claims->count()) }}</span>
            <span class="stat-hint">{{ number_format($post->claims->where('status', 'pending')->count()) }} pending</span>
        </div>
        <div class="stat">
            <span class="stat-label">Views</span>
            <span class="stat-value">{{ number_format((int) $post->views_count) }}</span>
            <span class="stat-hint">Member visits</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Reward</span>
            <span class="stat-value">{{ number_format((int) $post->reward_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($post->reward_currency ?: $currency) }} · {{ $post->hasHeldReward() ? 'held in escrow' : 'not held' }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Expires</span>
            <span class="stat-value">{{ $post->expires_at?->format('M j') ?? '—' }}</span>
            <span class="stat-hint">{{ $post->expires_at?->format('Y H:i') ?? 'No expiry set' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Post details</h2>
        </div>
        <div class="detail-grid panel-body">
            <div>
                <div class="detail-label">Member</div>
                <div class="detail-value">
                    @if ($post->user)
                        <a href="{{ route('admin.users.show', $post->user_id) }}">{{ $post->user->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Category</div>
                <div class="detail-value">{{ ucfirst(str_replace('_', ' ', $post->category)) }}</div>
            </div>
            <div>
                <div class="detail-label">Location</div>
                <div class="detail-value">
                    {{ $post->location_label }}
                    @if ($post->latitude !== null && $post->longitude !== null)
                        <span class="cell-sub">{{ $post->latitude }}, {{ $post->longitude }}</span>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Occurred</div>
                <div class="detail-value">{{ $post->occurred_at?->format('M j, Y') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Reward escrow</div>
                <div class="detail-value">
                    @if ($post->reward_amount > 0)
                        {{ \App\Modules\Wallet\Support\Money::format((int) $post->reward_amount, $post->reward_currency ?: $currency) }}
                        <span class="cell-sub">
                            @if ($post->reward_refunded_at)
                                Refunded {{ $post->reward_refunded_at->format('M j, Y H:i') }}
                            @elseif ($post->reward_released_at)
                                Released {{ $post->reward_released_at->format('M j, Y H:i') }}
                            @elseif ($post->reward_escrowed_at)
                                Escrowed {{ $post->reward_escrowed_at->format('M j, Y H:i') }}
                            @else
                                Not escrowed
                            @endif
                        </span>
                    @else
                        <span class="cell-sub">No reward offered</span>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Accepted claim</div>
                <div class="detail-value">
                    @if ($post->acceptedClaim)
                        <a href="{{ route('admin.lost-found.claims.show', $post->acceptedClaim) }}">Claim #{{ $post->acceptedClaim->id }}</a>
                        <span class="cell-sub">{{ $post->acceptedClaim->claimant?->displayName() ?? 'Deleted member' }}</span>
                    @else
                        <span class="cell-sub">None</span>
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Contact note</div>
                <div class="detail-value">{{ $post->contact_note ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Last updated</div>
                <div class="detail-value">{{ $post->updated_at?->format('M j, Y H:i') }}</div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Description</h2>
        </div>
        <div class="panel-body">
            <p style="white-space: pre-line; margin: 0;">{{ $post->description }}</p>
        </div>
    </section>

    @if ($photoUrl)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Photo</h2>
            </div>
            <div class="panel-body">
                <img src="{{ $photoUrl }}" alt="Lost and found photo" style="max-width: 100%; border-radius: 12px;">
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Claims on this post</h2>
            <span class="cell-sub">{{ number_format($post->claims->count()) }} total</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Claim</th>
                        <th>Claimant</th>
                        <th class="num">Reward</th>
                        <th>Status</th>
                        <th>Opened</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($post->claims as $claim)
                        <tr>
                            <td>#{{ $claim->id }}</td>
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
                        <tr><td colspan="6" class="empty">No claims yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
