@extends('admin.layouts.app')

@section('title', $user->displayName())
@section('heading', 'Members')
@section('subheading', 'Account #'.$user->id.' · '.$user->phone)

@section('content')
    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <x-admin-avatar :user="$user" size="lg" />
                <div>
                    <div class="profile-name">
                        {{ $user->displayName() }}
                        @if ($user->isAdmin())
                            <span class="badge is-blue">Admin</span>
                        @endif
                        @if ($user->isVerified())
                            <span class="badge is-violet">Verified</span>
                        @endif
                        <span class="badge is-gray">{{ $user->accountTypeLabel() }}</span>
                        @if ($user->isBanned())
                            <span class="badge is-red">Banned</span>
                        @elseif ($user->isDeactivated())
                            <span class="badge is-amber">Deactivated</span>
                        @else
                            <span class="badge is-green">Active</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        {{ $user->phone }}
                        @if ($user->username)
                            · {{ '@'.$user->username }}
                        @endif
                        · joined {{ $user->created_at?->format('M j, Y') }}
                    </div>
                </div>
            </div>

            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.users.index') }}">Back to users</a>
                <a class="btn" href="{{ route('admin.suite.user', $user) }}">Business Suite</a>
                <a class="btn" href="{{ route('admin.users.export', $user) }}">Export data</a>
                <form method="POST" action="{{ route('admin.users.verify', $user) }}">
                    @csrf
                    @if ($user->isVerified())
                        <button class="btn" type="submit">Remove verification</button>
                    @else
                        <button class="btn btn-success" type="submit">Verify user</button>
                    @endif
                </form>
                @if ($user->id !== auth()->id())
                    <form method="POST" action="{{ route('admin.users.logout', $user) }}"
                          onsubmit="return confirm('Sign this user out of every device?');">
                        @csrf
                        <button class="btn" type="submit">Force logout</button>
                    </form>
                @endif
                @if (! $user->isAdmin() && $user->id !== auth()->id())
                    <form method="POST" action="{{ route('admin.users.ban', $user) }}"
                          onsubmit="return confirm('{{ $user->isBanned() ? 'Restore access for this user?' : 'Ban this user and revoke their sessions?' }}');">
                        @csrf
                        @if ($user->isBanned())
                            <button class="btn btn-success" type="submit">Unban user</button>
                        @else
                            <button class="btn btn-danger" type="submit">Ban user</button>
                        @endif
                    </form>
                @endif
            </div>
        </div>

        @if ($user->isBanned())
            <div class="profile-note">
                <div class="notice">
                    This account is suspended. API tokens and web sessions were revoked
                    {{ $user->banned_at?->diffForHumans() }}.
                </div>
            </div>
        @endif
    </section>

    @include('admin.users.partials.tabs')

    <div class="user-panel" id="panel-overview" data-user-panel="overview" role="tabpanel">
        <div class="stat-grid">
            <div class="stat">
                <span class="stat-label">Messages sent</span>
                <span class="stat-value">{{ number_format($user->messages_count) }}</span>
                <span class="stat-hint">Across all conversations</span>
            </div>
            <div class="stat is-blue">
                <span class="stat-label">Conversations</span>
                <span class="stat-value">{{ number_format($user->conversations_count) }}</span>
                <span class="stat-hint">Chats this user belongs to</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Orders placed</span>
                <span class="stat-value">{{ number_format($user->orders_count) }}</span>
                <span class="stat-hint">{{ number_format($spent) }} lifetime spend</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">Calls made</span>
                <span class="stat-value">{{ number_format($counts['calls_made']) }}</span>
                <span class="stat-hint">{{ number_format($counts['calls_received']) }} received</span>
            </div>
            <div class="stat is-amber">
                <span class="stat-label">Contacts</span>
                <span class="stat-value">{{ number_format($counts['contacts']) }}</span>
                <span class="stat-hint">Synced address book</span>
            </div>
            <div class="stat is-blue">
                <span class="stat-label">Last seen</span>
                <span class="stat-value" style="font-size: 20px;">{{ $user->last_seen_at?->diffForHumans() ?? 'Never' }}</span>
                <span class="stat-hint">{{ $user->last_seen_at?->format('M j, Y H:i') ?? 'No presence data' }}</span>
            </div>
        </div>

        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Profile details</h2>
                    <span class="badge is-gray">{{ $user->isVerified() ? 'Verified' : 'Unverified' }}</span>
                </div>
                <div class="panel-body">
                    <dl class="detail-grid" style="padding: 0;">
                        <div style="grid-column: 1 / -1;">
                            <dt class="detail-label">About</dt>
                            <dd class="detail-value" style="font-weight: 500;">{{ $user->about ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Account type</dt>
                            <dd class="detail-value">{{ $user->accountTypeLabel() }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Username</dt>
                            <dd class="detail-value mono">{{ $user->username ? '@'.$user->username : '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Email</dt>
                            <dd class="detail-value mono">{{ $user->email ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Date of birth</dt>
                            <dd class="detail-value">{{ $user->date_of_birth?->format('M j, Y') ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Gender</dt>
                            <dd class="detail-value">{{ $user->genderLabel() ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Location</dt>
                            <dd class="detail-value">{{ $user->location ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Website</dt>
                            <dd class="detail-value mono">
                                @if ($user->website)
                                    <a href="{{ $user->website }}" target="_blank" rel="noopener noreferrer">{{ $user->website }}</a>
                                @else
                                    —
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt class="detail-label">Verified at</dt>
                            <dd class="detail-value">{{ $user->verified_at?->format('M j, Y H:i') ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Updated</dt>
                            <dd class="detail-value">{{ $user->updated_at?->diffForHumans() ?? '—' }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Privacy &amp; preferences</h2>
                </div>
                <div class="panel-body">
                    <dl class="detail-grid" style="padding: 0;">
                        <div>
                            <dt class="detail-label">Discoverable</dt>
                            <dd class="detail-value">{{ $user->discoverable ? 'Yes' : 'No' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Read receipts</dt>
                            <dd class="detail-value">{{ $user->read_receipts ? 'On' : 'Off' }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Who can message</dt>
                            <dd class="detail-value">{{ ucfirst($user->message_privacy) }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Who can call</dt>
                            <dd class="detail-value">{{ ucfirst($user->call_privacy) }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Last seen visibility</dt>
                            <dd class="detail-value">{{ ucfirst($user->last_seen_visibility) }}</dd>
                        </div>
                        <div>
                            <dt class="detail-label">Profile photo visibility</dt>
                            <dd class="detail-value">{{ ucfirst($user->profile_photo_visibility) }}</dd>
                        </div>
                    </dl>
                </div>
            </section>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Account status</h2>
                <span class="badge {{ $user->isBanned() ? 'is-red' : ($user->isDeactivated() ? 'is-amber' : 'is-green') }}">
                    {{ $user->isBanned() ? 'Banned' : ($user->isDeactivated() ? 'Deactivated' : 'Active') }}
                </span>
            </div>
            <div class="panel-body">
                <dl class="detail-grid" style="padding: 0;">
                    <div>
                        <dt class="detail-label">Joined</dt>
                        <dd class="detail-value">{{ $user->created_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="detail-label">Last seen</dt>
                        <dd class="detail-value">{{ $user->last_seen_at?->format('M j, Y H:i') ?? 'Never online' }}</dd>
                    </div>
                    <div>
                        <dt class="detail-label">Banned at</dt>
                        <dd class="detail-value">{{ $user->banned_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="detail-label">Deactivated at</dt>
                        <dd class="detail-value">{{ $user->deactivated_at?->format('M j, Y H:i') ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt class="detail-label">Payments</dt>
                        <dd class="detail-value">{{ number_format($user->payments_count) }}</dd>
                    </div>
                    <div>
                        <dt class="detail-label">Moments</dt>
                        <dd class="detail-value">{{ number_format($user->moments_count) }}</dd>
                    </div>
                </dl>
            </div>
        </section>
    </div>

    <div class="user-panel" id="panel-activity" data-user-panel="activity" role="tabpanel" hidden>
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent messages</h2>
                <span class="badge is-gray">Latest 12</span>
            </div>
            <div class="panel-body flush">
                @forelse ($recentMessages as $message)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                <a href="{{ route('admin.conversations.show', $message->conversation_id) }}">Chat #{{ $message->conversation_id }}</a>
                                <span class="badge is-gray tiny">{{ $message->type }}</span>
                                @if ($message->client_id)
                                    <span class="badge is-gray tiny">client</span>
                                @endif
                            </div>
                            <div class="cell-sub" style="white-space: normal; color: #334155;">{{ \Illuminate\Support\Str::limit($message->body, 140) }}</div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $message->created_at?->format('M j, H:i') }}</span>
                    </div>
                @empty
                    <div class="empty">This user has not sent any messages.</div>
                @endforelse
            </div>
        </section>

        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Conversations</h2>
                    <span class="badge is-gray">{{ number_format($user->conversations_count) }}</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($conversations as $conversation)
                        <div class="list-row">
                            <div class="list-main">
                                <div class="cell-main">
                                    <a href="{{ route('admin.conversations.show', $conversation) }}">Chat #{{ $conversation->id }}</a>
                                    <span class="badge is-gray tiny">{{ $conversation->type }}</span>
                                </div>
                                <div class="cell-sub">
                                    {{ number_format($conversation->messages_count) }} messages ·
                                    {{ $conversation->last_message_at?->diffForHumans() ?? 'no activity' }}
                                </div>
                            </div>
                            <a class="btn btn-sm" href="{{ route('admin.conversations.show', $conversation) }}">Open</a>
                        </div>
                    @empty
                        <div class="empty">This user has no conversations.</div>
                    @endforelse
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Recent calls</h2>
                    <span class="badge is-gray">Latest 8</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($recentCalls as $call)
                        <div class="list-row">
                            <div class="list-main">
                                <div class="cell-main">
                                    <a href="{{ route('admin.conversations.show', $call->conversation_id) }}">Chat #{{ $call->conversation_id }}</a>
                                    <span class="badge is-gray tiny">{{ $call->status }}</span>
                                    @if ($call->ended_reason)
                                        <span class="badge is-gray tiny">{{ str_replace('_', ' ', $call->ended_reason) }}</span>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $call->caller_id === $user->id ? 'Outgoing' : 'Incoming' }}
                                    · {{ $call->caller_id === $user->id ? $call->callee?->displayName() : $call->caller?->displayName() }}
                                </div>
                            </div>
                            <span class="cell-sub" style="margin: 0;">{{ $call->created_at?->diffForHumans() }}</span>
                        </div>
                    @empty
                        <div class="empty">No calls for this user.</div>
                    @endforelse
                </div>
            </section>
        </div>
    </div>

    <div class="user-panel" id="panel-orders" data-user-panel="orders" role="tabpanel" hidden>
        <div class="stat-grid">
            <div class="stat is-blue">
                <span class="stat-label">Orders placed</span>
                <span class="stat-value">{{ number_format($user->orders_count) }}</span>
                <span class="stat-hint">All time</span>
            </div>
            <div class="stat is-green">
                <span class="stat-label">Lifetime spend</span>
                <span class="stat-value">{{ number_format($spent) }}</span>
                <span class="stat-hint">Paid orders only</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Payments</span>
                <span class="stat-value">{{ number_format($user->payments_count) }}</span>
                <span class="stat-hint">Recorded transactions</span>
            </div>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Recent orders</h2>
                <span class="badge is-gray">{{ number_format($user->orders_count) }} total</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Status</th>
                            <th>Payment</th>
                            <th class="num">Discount</th>
                            <th class="num">Total</th>
                            <th>Placed</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentOrders as $order)
                            <tr>
                                <td class="cell-main">
                                    <a href="{{ route('admin.shop.orders.show', $order) }}">#{{ $order->id }}</a>
                                </td>
                                <td><span class="badge is-gray">{{ ucfirst(str_replace('_', ' ', $order->status)) }}</span></td>
                                <td><span class="badge {{ $order->payment_status === 'paid' ? 'is-green' : 'is-amber' }}">{{ ucfirst($order->payment_status) }}</span></td>
                                <td class="num">{{ number_format($order->discount_total) }}</td>
                                <td class="num">{{ \App\Modules\Wallet\Support\Money::format($order->total, $order->currency) }}</td>
                                <td class="cell-sub">{{ $order->created_at?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="empty">This user has not placed any orders.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <div class="user-panel" id="panel-money" data-user-panel="money" role="tabpanel" hidden>
        <div class="stat-grid">
            <div class="stat is-green">
                <span class="stat-label">Wallet balance</span>
                <span class="stat-value">{{ $wallet ? number_format($wallet->balance) : '—' }}</span>
                <span class="stat-hint">
                    @if ($wallet)
                        <a href="{{ route('admin.wallets.show', $wallet) }}">{{ $wallet->currency }} · open ledger</a>
                    @else
                        No wallet
                    @endif
                </span>
            </div>
            <div class="stat is-amber">
                <span class="stat-label">Loyalty points</span>
                <span class="stat-value">{{ $loyalty ? number_format($loyalty->points_balance) : '0' }}</span>
                <span class="stat-hint">
                    @if ($loyalty)
                        <a href="{{ route('admin.loyalty.show', $user->id) }}">{{ number_format($loyalty->lifetime_points) }} lifetime</a>
                    @else
                        Not enrolled
                    @endif
                </span>
            </div>
            <div class="stat is-blue">
                <span class="stat-label">Lifetime spend</span>
                <span class="stat-value">{{ number_format($spent) }}</span>
                <span class="stat-hint">{{ number_format($user->orders_count) }} orders placed</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Membership</span>
                <span class="stat-value">{{ $membership ? $membership->plan?->name ?? 'Custom' : 'None' }}</span>
                <span class="stat-hint">
                    @if ($membership)
                        {{ ucfirst(str_replace('_', ' ', $membership->status)) }}
                        @if ($membership->ends_at) · ends {{ $membership->ends_at->format('M j, Y') }} @endif
                    @else
                        <a href="{{ route('admin.memberships.index') }}">Review plans</a>
                    @endif
                </span>
            </div>
            <div class="stat is-blue">
                <span class="stat-label">Vendor storefront</span>
                <span class="stat-value">{{ $vendor ? $vendor->name : '—' }}</span>
                <span class="stat-hint">
                    @if ($vendor)
                        <a href="{{ route('admin.vendors.show', $vendor) }}">{{ ucfirst($vendor->status) }} · manage</a>
                    @else
                        Not a vendor
                    @endif
                </span>
            </div>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Wallet ledger</h2>
                @if ($wallet)
                    <a class="btn btn-sm" href="{{ route('admin.wallets.show', $wallet) }}">Open full ledger</a>
                @endif
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Entry</th>
                            <th>Type</th>
                            <th>Reason</th>
                            <th class="num">Amount</th>
                            <th class="num">Balance after</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($walletTransactions as $transaction)
                            <tr>
                                <td class="cell-main">#{{ $transaction->id }}</td>
                                <td>
                                    <span class="badge {{ $transaction->type === 'credit' ? 'is-green' : 'is-red' }}">{{ ucfirst($transaction->type) }}</span>
                                </td>
                                <td class="cell-sub">
                                    {{ ucfirst(str_replace('_', ' ', $transaction->reason)) }}
                                    @if ($transaction->description)
                                        <div style="margin-top: 1px;">{{ $transaction->description }}</div>
                                    @endif
                                </td>
                                <td class="num">{{ $transaction->type === 'credit' ? '+' : '−' }}{{ number_format($transaction->amount) }}</td>
                                <td class="num">{{ number_format($transaction->balance_after) }}</td>
                                <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="empty">{{ $wallet ? 'No ledger entries yet.' : 'This user has no wallet.' }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Membership</h2>
                    <span class="badge is-gray">{{ number_format($user->membership_subscriptions_count) }} subscriptions</span>
                </div>
                <div class="panel-body">
                    @if ($membership)
                        <dl class="detail-grid" style="padding: 0;">
                            <div>
                                <dt class="detail-label">Plan</dt>
                                <dd class="detail-value">{{ $membership->plan?->name ?? 'Custom plan' }}</dd>
                            </div>
                            <div>
                                <dt class="detail-label">Status</dt>
                                <dd class="detail-value">{{ ucfirst(str_replace('_', ' ', $membership->status)) }}</dd>
                            </div>
                            <div>
                                <dt class="detail-label">Started</dt>
                                <dd class="detail-value">{{ $membership->starts_at?->format('M j, Y') ?? '—' }}</dd>
                            </div>
                            <div>
                                <dt class="detail-label">Ends</dt>
                                <dd class="detail-value">{{ $membership->ends_at?->format('M j, Y') ?? '—' }}</dd>
                            </div>
                        </dl>
                    @else
                        <div class="empty" style="padding: 18px;">No active membership.</div>
                    @endif
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Vendor storefront</h2>
                </div>
                <div class="panel-body">
                    @if ($vendor)
                        <dl class="detail-grid" style="padding: 0;">
                            <div>
                                <dt class="detail-label">Storefront</dt>
                                <dd class="detail-value"><a href="{{ route('admin.vendors.show', $vendor) }}">{{ $vendor->name }}</a></dd>
                            </div>
                            <div>
                                <dt class="detail-label">Status</dt>
                                <dd class="detail-value">{{ ucfirst($vendor->status) }}</dd>
                            </div>
                        </dl>
                    @else
                        <div class="empty" style="padding: 18px;">This user does not run a storefront.</div>
                    @endif
                </div>
            </section>
        </div>
    </div>

    <div class="user-panel" id="panel-network" data-user-panel="network" role="tabpanel" hidden>
        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Synced contacts</h2>
                    <span class="badge is-gray">{{ number_format($counts['contacts']) }}</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($contacts as $contact)
                        <div class="list-row">
                            <div class="list-main">
                                <div class="cell-main">
                                    {{ $contact->name }}
                                    @if ($contact->matchedUser)
                                        <span class="badge is-green tiny">Matched</span>
                                    @endif
                                </div>
                                <div class="cell-sub mono" style="margin-top: 2px; font-weight: 500;">{{ $contact->phone }}</div>
                            </div>
                            <span class="cell-sub" style="margin: 0;">{{ $contact->last_synced_at?->diffForHumans() ?? '' }}</span>
                        </div>
                    @empty
                        <div class="empty">No synced contacts.</div>
                    @endforelse
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Blocked members</h2>
                    <span class="badge is-gray">{{ number_format($counts['blocks_given']) }}</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($blockedUsers as $blocked)
                        <div class="list-row">
                            <div class="user-cell">
                                <x-admin-avatar :user="$blocked" size="sm" />
                                <div class="list-main">
                                    <div class="cell-main">
                                        <a href="{{ route('admin.users.show', $blocked) }}">{{ $blocked->displayName() }}</a>
                                    </div>
                                    <div class="cell-sub mono" style="margin-top: 2px;">{{ $blocked->phone }}</div>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="empty">This user has not blocked anyone.</div>
                    @endforelse
                </div>
            </section>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Blocked by</h2>
                <span class="badge is-gray">{{ number_format($counts['blocks_received']) }}</span>
            </div>
            <div class="panel-body flush">
                @forelse ($blockedBy as $blocker)
                    <div class="list-row">
                        <div class="user-cell">
                            <x-admin-avatar :user="$blocker" size="sm" />
                            <div class="list-main">
                                <div class="cell-main">
                                    <a href="{{ route('admin.users.show', $blocker) }}">{{ $blocker->displayName() }}</a>
                                </div>
                                <div class="cell-sub mono" style="margin-top: 2px;">{{ $blocker->phone }}</div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="empty">No one has blocked this user.</div>
                @endforelse
            </div>
        </section>
    </div>

    <div class="user-panel" id="panel-devices" data-user-panel="devices" role="tabpanel" hidden>
        <div class="stat-grid">
            <div class="stat is-blue">
                <span class="stat-label">Active sessions</span>
                <span class="stat-value">{{ number_format($counts['sessions']) }}</span>
                <span class="stat-hint">API tokens issued</span>
            </div>
            <div class="stat is-violet">
                <span class="stat-label">Push devices</span>
                <span class="stat-value">{{ number_format($counts['devices']) }}</span>
                <span class="stat-hint">Registered notification tokens</span>
            </div>
        </div>

        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Active sessions</h2>
                    <span class="badge is-gray">{{ number_format($counts['sessions']) }}</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($sessions as $session)
                        <div class="list-row">
                            <div class="list-main">
                                <div class="cell-main">
                                    {{ $session->name ?: 'Unnamed device' }}
                                    @if ($session->expires_at && $session->expires_at->isPast())
                                        <span class="badge is-red tiny">Expired</span>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $session->ip_address ?: 'Unknown IP' }}
                                    · {{ \Illuminate\Support\Str::limit($session->user_agent ?: 'Unknown agent', 60) }}
                                </div>
                            </div>
                            <span class="cell-sub" style="margin: 0;">{{ $session->last_used_at?->diffForHumans() ?? 'Never used' }}</span>
                        </div>
                    @empty
                        <div class="empty">No active API sessions.</div>
                    @endforelse
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Push devices</h2>
                    <span class="badge is-gray">{{ number_format($counts['devices']) }}</span>
                </div>
                <div class="panel-body flush">
                    @forelse ($devices as $device)
                        <div class="list-row">
                            <div class="list-main">
                                <div class="cell-main">
                                    {{ $device->device_name ?: 'Unnamed device' }}
                                    <span class="badge is-gray tiny">{{ $device->platform }}</span>
                                </div>
                                <div class="cell-sub mono" style="margin-top: 2px;">{{ \Illuminate\Support\Str::limit($device->token, 46) }}</div>
                            </div>
                            <span class="cell-sub" style="margin: 0;">{{ $device->last_used_at?->diffForHumans() ?? 'Never used' }}</span>
                        </div>
                    @empty
                        <div class="empty">No push devices registered.</div>
                    @endforelse
                </div>
            </section>
        </div>
    </div>

    <div class="user-panel" id="panel-safety" data-user-panel="safety" role="tabpanel" hidden>
        <div class="stat-grid">
            <div class="stat is-red">
                <span class="stat-label">Reports against</span>
                <span class="stat-value">{{ number_format($reportsAgainst) }}</span>
                <span class="stat-hint">Submitted about this user</span>
            </div>
            <div class="stat is-amber">
                <span class="stat-label">Reports filed</span>
                <span class="stat-value">{{ number_format($reportsFiled) }}</span>
                <span class="stat-hint">Submitted by this user</span>
            </div>
            <div class="stat">
                <span class="stat-label">Audit entries</span>
                <span class="stat-value">{{ number_format($auditLogs->count()) }}</span>
                <span class="stat-hint">Latest activity shown below</span>
            </div>
        </div>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Reports against this user</h2>
                <span class="badge is-gray">Latest 10</span>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Report</th>
                            <th>Reporter</th>
                            <th>Category</th>
                            <th>Status</th>
                            <th>Description</th>
                            <th>Filed</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reportsAgainstList as $report)
                            <tr>
                                <td class="cell-main">
                                    <a href="{{ route('admin.reports.show', $report) }}">#{{ $report->id }}</a>
                                </td>
                                <td>
                                    @if ($report->reporter)
                                        <a class="cell-main" href="{{ route('admin.users.show', $report->reporter) }}">{{ $report->reporter->displayName() }}</a>
                                        <div class="cell-sub mono">{{ $report->reporter->phone }}</div>
                                    @else
                                        <span class="cell-sub">Deleted member</span>
                                    @endif
                                </td>
                                <td><span class="badge is-amber">{{ ucfirst(str_replace('_', ' ', $report->category)) }}</span></td>
                                <td><span class="badge is-gray">{{ ucfirst($report->status) }}</span></td>
                                <td class="cell-sub" style="white-space: normal;">{{ \Illuminate\Support\Str::limit((string) $report->description, 120) ?: '—' }}</td>
                                <td class="cell-sub">{{ $report->created_at?->format('M j, Y') }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="empty">No reports have been filed against this user.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Audit trail</h2>
                <span class="badge is-gray">Latest 12</span>
            </div>
            <div class="panel-body flush">
                @forelse ($auditLogs as $log)
                    <div class="list-row">
                        <div class="list-main">
                            <div class="cell-main">
                                {{ str_replace(['.', '_'], [' · ', ' '], $log->action) }}
                                @if ($log->actor_id === $user->id)
                                    <span class="badge is-blue tiny">by user</span>
                                @else
                                    <span class="badge is-gray tiny">by admin #{{ $log->actor_id ?? 'system' }}</span>
                                @endif
                            </div>
                            <div class="cell-sub">
                                {{ $log->ip_address ?: 'Unknown IP' }}
                                @if ($log->request_id)
                                    · request {{ $log->request_id }}
                                @endif
                                @if ($log->metadata)
                                    · {{ \Illuminate\Support\Str::limit(json_encode($log->metadata), 120) }}
                                @endif
                            </div>
                        </div>
                        <span class="cell-sub" style="margin: 0;">{{ $log->created_at?->format('M j, H:i') }}</span>
                    </div>
                @empty
                    <div class="empty">No audit entries for this user.</div>
                @endforelse
            </div>
        </section>
    </div>

    <script>
        (function () {
            const nav = document.getElementById('user-tabs');
            if (!nav) {
                return;
            }

            const tabs = Array.from(nav.querySelectorAll('[data-user-tab]'));
            const panels = Array.from(document.querySelectorAll('[data-user-panel]'));
            const known = tabs.map((tab) => tab.dataset.userTab);

            function activate(name, push) {
                if (!known.includes(name)) {
                    name = 'overview';
                }

                tabs.forEach((tab) => {
                    const active = tab.dataset.userTab === name;
                    tab.classList.toggle('is-active', active);
                    tab.setAttribute('aria-selected', active ? 'true' : 'false');
                });

                panels.forEach((panel) => {
                    panel.hidden = panel.dataset.userPanel !== name;
                });

                if (push && window.history && window.history.pushState) {
                    window.history.pushState({ tab: name }, '', '#' + name);
                }
            }

            function fromHash() {
                return (window.location.hash || '#overview').slice(1);
            }

            tabs.forEach((tab, index) => {
                tab.addEventListener('click', (event) => {
                    event.preventDefault();
                    activate(tab.dataset.userTab, true);
                });

                tab.addEventListener('keydown', (event) => {
                    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
                        return;
                    }

                    event.preventDefault();
                    const next = event.key === 'ArrowRight'
                        ? (index + 1) % tabs.length
                        : (index - 1 + tabs.length) % tabs.length;
                    tabs[next].focus();
                    activate(tabs[next].dataset.userTab, true);
                });
            });

            window.addEventListener('popstate', () => activate(fromHash(), false));
            window.addEventListener('hashchange', () => activate(fromHash(), false));

            activate(fromHash(), false);
        })();
    </script>
@endsection
