@extends('admin.layouts.app')

@section('title', 'Claim #'.$claim->id)
@section('heading', 'Claim #'.$claim->id)
@section('subheading', ($claim->post?->title ?? 'Deleted post').' · opened '.$claim->created_at?->format('M j, Y H:i'))

@section('content')
    @php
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
        $resolvable = in_array($claim->status, [
            \App\Modules\LostFound\Models\LostFoundClaim::STATUS_ACCEPTED,
            \App\Modules\LostFound\Models\LostFoundClaim::STATUS_DISPUTED,
        ], true);
    @endphp

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        Claim #{{ $claim->id }}
                        <span class="badge {{ $claimBadges[$claim->status] ?? 'is-gray' }}">{{ $claim->statusLabel() }}</span>
                        @if ($claim->hasHeldReward())
                            <span class="badge is-violet">Reward escrowed</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        @if ($claim->post)
                            <a href="{{ route('admin.lost-found.posts.show', $claim->post) }}">{{ $claim->post->number }}</a>
                            · {{ ucfirst($claim->post->type) }} post
                        @else
                            Post deleted
                        @endif
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.lost-found.index') }}">Back to Lost &amp; Found</a>
                @if ($claim->post)
                    <a class="btn" href="{{ route('admin.lost-found.posts.show', $claim->post) }}">View post</a>
                @endif
            </div>
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-violet">
            <span class="stat-label">Reward</span>
            <span class="stat-value">{{ number_format((int) $claim->reward_amount) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($claim->reward_currency ?: $currency) }} · {{ $claim->hasHeldReward() ? 'held in escrow' : 'not held' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Handover code</span>
            <span class="stat-value">{{ $claim->handover_code ?: '—' }}</span>
            <span class="stat-hint">Given to the receiver</span>
        </div>
        <div class="stat {{ $claim->isDisputed() ? 'is-red' : '' }}">
            <span class="stat-label">Status</span>
            <span class="stat-value" style="font-size: 1.1rem;">{{ $claim->statusLabel() }}</span>
            <span class="stat-hint">Claim workflow state</span>
        </div>
        <div class="stat">
            <span class="stat-label">Handover deadline</span>
            <span class="stat-value">{{ $claim->expires_at?->format('M j') ?? '—' }}</span>
            <span class="stat-hint">{{ $claim->expires_at?->format('Y H:i') ?? 'No deadline set' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Participants</h2>
        </div>
        <div class="detail-grid panel-body">
            <div>
                <div class="detail-label">Claimant</div>
                <div class="detail-value">
                    @if ($claim->claimant)
                        <a href="{{ route('admin.users.show', $claim->claimant_id) }}">{{ $claim->claimant->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Post owner</div>
                <div class="detail-value">
                    @if ($claim->post?->user)
                        <a href="{{ route('admin.users.show', $claim->post->user_id) }}">{{ $claim->post->user->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Contact phone</div>
                <div class="detail-value">{{ $claim->contact_phone ?: '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Opened</div>
                <div class="detail-value">{{ $claim->created_at?->format('M j, Y H:i') }}</div>
            </div>
            <div>
                <div class="detail-label">Accepted</div>
                <div class="detail-value">{{ $claim->accepted_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Completed</div>
                <div class="detail-value">{{ $claim->completed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Disputed</div>
                <div class="detail-value">{{ $claim->disputed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Expires</div>
                <div class="detail-value">{{ $claim->expires_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Claim message</h2>
        </div>
        <div class="detail-grid panel-body">
            <div style="grid-column: 1 / -1;">
                <div class="detail-label">Message</div>
                <div class="detail-value" style="white-space: pre-line;">{{ $claim->message }}</div>
            </div>
            <div style="grid-column: 1 / -1;">
                <div class="detail-label">Proof note</div>
                <div class="detail-value" style="white-space: pre-line;">{{ $claim->proof_note ?: '—' }}</div>
            </div>
            @if ($claim->rejection_reason)
                <div style="grid-column: 1 / -1;">
                    <div class="detail-label">Rejection reason</div>
                    <div class="detail-value">{{ $claim->rejection_reason }}</div>
                </div>
            @endif
            @if ($claim->dispute_reason)
                <div style="grid-column: 1 / -1;">
                    <div class="detail-label">Dispute reason</div>
                    <div class="detail-value">{{ $claim->dispute_reason }}</div>
                </div>
            @endif
            @if ($claim->resolution_note)
                <div style="grid-column: 1 / -1;">
                    <div class="detail-label">Resolution note</div>
                    <div class="detail-value">{{ $claim->resolution_note }}</div>
                </div>
            @endif
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Reward state</h2>
        </div>
        <div class="detail-grid panel-body">
            <div>
                <div class="detail-label">Escrowed</div>
                <div class="detail-value">{{ $claim->reward_escrowed_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Released</div>
                <div class="detail-value">{{ $claim->reward_released_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Refunded</div>
                <div class="detail-value">{{ $claim->reward_refunded_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Escrow transaction</div>
                <div class="detail-value">{{ $claim->reward_escrow_transaction_id ? '#'.$claim->reward_escrow_transaction_id : '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Payout transaction</div>
                <div class="detail-value">{{ $claim->payout_transaction_id ? '#'.$claim->payout_transaction_id : '—' }}</div>
            </div>
        </div>
    </section>

    @if ($resolvable)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Resolve this case</h2>
                <span class="cell-sub">Releasing pays the receiver. Refunding returns every held reward and closes the post.</span>
            </div>
            <div class="panel-body">
                @error('claim')
                    <div class="flash" role="alert">{{ $message }}</div>
                @enderror
                <div class="filters">
                    <form method="POST" action="{{ route('admin.lost-found.claims.resolve', $claim) }}" class="filters" onsubmit="return confirm('Release the escrowed reward and complete this claim?');">
                        @csrf
                        <input type="hidden" name="outcome" value="release">
                        <input class="input" type="text" name="note" maxlength="255" placeholder="Internal note (optional)">
                        <button class="btn btn-primary" type="submit">Release reward</button>
                    </form>
                    <form method="POST" action="{{ route('admin.lost-found.claims.resolve', $claim) }}" class="filters" onsubmit="return confirm('Refund all held rewards and close this post?');">
                        @csrf
                        <input type="hidden" name="outcome" value="refund">
                        <input class="input" type="text" name="note" maxlength="255" placeholder="Internal note (optional)">
                        <button class="btn btn-danger" type="submit">Refund &amp; close</button>
                    </form>
                </div>
            </div>
        </section>
    @endif
@endsection
