@extends('admin.layouts.app')

@section('title', 'Payment #'.$payment->id)
@section('heading', 'Payments')
@section('subheading', 'Payment #'.$payment->id.' · '.($payment->description ?: 'Payment detail'))

@section('content')
    @include('admin.payments.partials.tabs')

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ \App\Modules\Wallet\Support\Money::format($payment->amount, $payment->currency) }}
                        <span class="badge {{ $payment->status === 'succeeded' ? 'is-green' : ($payment->status === 'failed' ? 'is-red' : ($payment->status === 'refunded' ? 'is-violet' : 'is-amber')) }}">
                            {{ ucfirst($payment->status) }}
                        </span>
                    </div>
                    <div class="profile-sub mono">{{ $payment->gateway_reference ?: 'No gateway reference' }}</div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ route('admin.payments.transactions') }}">Back to transactions</a>
                @if ($payment->user)
                    <a class="btn" href="{{ route('admin.users.show', $payment->user_id) }}">View customer</a>
                @endif
            </div>
        </div>

        <div class="detail-grid">
            <div>
                <div class="detail-label">Customer</div>
                <div class="detail-value">
                    @if ($payment->user)
                        <a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user->displayName() }}</a>
                    @else
                        Deleted member
                    @endif
                </div>
            </div>
            <div>
                <div class="detail-label">Gateway</div>
                <div class="detail-value mono">{{ $payment->gateway }}</div>
            </div>
            <div>
                <div class="detail-label">Method</div>
                <div class="detail-value">{{ $payment->paymentMethod?->label() ?? 'Wallet balance' }}</div>
            </div>
            <div>
                <div class="detail-label">Paid at</div>
                <div class="detail-value">{{ $payment->paid_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Refunded at</div>
                <div class="detail-value">{{ $payment->refunded_at?->format('M j, Y H:i') ?? '—' }}</div>
            </div>
            <div>
                <div class="detail-label">Created</div>
                <div class="detail-value">{{ $payment->created_at?->format('M j, Y H:i') }}</div>
            </div>
            @if ($payment->failure_reason)
                <div>
                    <div class="detail-label">Failure reason</div>
                    <div class="detail-value">{{ $payment->failure_reason }}</div>
                </div>
            @endif
            @if ($payment->subject_type)
                <div>
                    <div class="detail-label">Subject</div>
                    <div class="detail-value">
                        {{ class_basename($payment->subject_type) }} #{{ $payment->subject_id }}
                        @if ($order)
                            · <a href="{{ route('admin.shop.orders.show', $order) }}">View order</a>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </section>

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Customer paid</span>
            <span class="stat-value">{{ number_format($customerPaid) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($payment->currency) }} lifetime success</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Refunded</span>
            <span class="stat-value">{{ number_format($customerRefunded) }}</span>
            <span class="stat-hint">Returned to this customer</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Failed attempts</span>
            <span class="stat-value">{{ number_format($customerFailed) }}</span>
            <span class="stat-hint">Declined charges</span>
        </div>
        <div class="stat">
            <span class="stat-label">This payment</span>
            <span class="stat-value">{{ number_format($payment->amount) }}</span>
            <span class="stat-hint">{{ ucfirst($payment->status) }} · {{ $payment->gateway }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Wallet account</h2>
                @if ($wallet)
                    <span class="badge {{ $wallet->isRestricted() ? 'is-red' : 'is-green' }}">{{ $wallet->isRestricted() ? 'Frozen' : 'Active' }}</span>
                @endif
            </div>
            @if ($wallet)
                <a class="btn btn-sm" href="{{ route('admin.wallets.show', $wallet) }}">Open wallet ledger</a>
            @endif
        </div>

        @if ($wallet)
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Available balance</div>
                    <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($wallet->balance, $wallet->currency) }}</div>
                </div>
                <div>
                    <div class="detail-label">Wallet number</div>
                    <div class="detail-value mono">{{ trim(chunk_split((string) $wallet->account_number, 4, ' ')) ?: '—' }}</div>
                </div>
                <div>
                    <div class="detail-label">Account holder</div>
                    <div class="detail-value">
                        @if ($payment->user)
                            <a href="{{ route('admin.users.show', $payment->user_id) }}">{{ $payment->user->displayName() }}</a>
                        @else
                            Deleted member
                        @endif
                    </div>
                </div>
                <div>
                    <div class="detail-label">Transaction PIN</div>
                    <div class="detail-value">{{ $payment->user?->hasWalletPin() ? 'Configured' : 'Not set' }}</div>
                </div>
                <div>
                    <div class="detail-label">Account opened</div>
                    <div class="detail-value">{{ $wallet->created_at?->format('M j, Y') ?? '—' }}</div>
                </div>
                @if ($wallet->isRestricted())
                    <div>
                        <div class="detail-label">Restriction</div>
                        <div class="detail-value">
                            {{ $wallet->restricted_at?->format('M j, Y H:i') ?? '—' }}
                            @if ($wallet->restriction_reason)
                                · {{ $wallet->restriction_reason }}
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        @else
            <div class="panel-body">
                <div class="notice">This member has no wallet account, so nothing was posted to a ledger for this payment.</div>
            </div>
        @endif
    </section>

    @if ($wallet)
        <section class="panel">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">Wallet ledger entries</h2>
                    <span class="badge is-gray">{{ number_format($walletEntries->count()) }} {{ Str::plural('entry', $walletEntries->count()) }}</span>
                </div>
            </div>

            @if ($walletEntries->isEmpty())
                <div class="panel-body">
                    <div class="notice">
                        @if ($payment->isPending() && $payment->isManual())
                            This top-up is waiting for approval. The credit posts to wallet #{{ $wallet->id }} once it is approved.
                        @else
                            No ledger entry has been posted for this payment.
                        @endif
                    </div>
                </div>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Direction</th>
                                <th>Account</th>
                                <th>Reason</th>
                                <th class="num">Amount</th>
                                <th class="num">Balance after</th>
                                <th>Counterparty</th>
                                <th>Posted</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($walletEntries as $entry)
                                <tr>
                                    <td>
                                        <span class="badge {{ $entry->type === 'credit' ? 'is-green' : 'is-red' }}">{{ ucfirst($entry->type) }}</span>
                                    </td>
                                    <td>
                                        <div class="cell-main">
                                            @if ($entry->wallet?->isSystem())
                                                {{ $entry->wallet->label() }}
                                            @else
                                                {{ $entry->wallet?->user?->displayName() ?? 'Deleted member' }}
                                            @endif
                                        </div>
                                        <div class="cell-sub mono">
                                            {{ $entry->wallet?->isSystem() ? $entry->wallet->code : 'wallet #'.$entry->wallet_id }}
                                            @if ($entry->wallet_id === $wallet->id)
                                                · this account
                                            @endif
                                        </div>
                                    </td>
                                    <td class="cell-sub">
                                        {{ ucfirst(str_replace('_', ' ', $entry->reason)) }}
                                        @if ($entry->description)
                                            <div>{{ $entry->description }}</div>
                                        @endif
                                    </td>
                                    <td class="num">{{ $entry->type === 'credit' ? '+' : '−' }}{{ number_format($entry->amount) }}</td>
                                    <td class="num">{{ number_format($entry->balance_after) }}</td>
                                    <td class="cell-sub">
                                        @if ($entry->counterpartyWallet)
                                            @if ($entry->counterpartyWallet->isSystem())
                                                {{ $entry->counterpartyWallet->label() }}
                                                <div class="mono">{{ $entry->counterpartyWallet->code }}</div>
                                            @else
                                                <a href="{{ route('admin.wallets.show', $entry->counterpartyWallet) }}">{{ $entry->counterpartyWallet->user?->displayName() ?? 'Deleted member' }}</a>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="cell-sub">{{ $entry->created_at?->format('M j, Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="panel-foot">
                    <p class="field-help" style="margin: 0;">Both legs of the posting are shown, so the customer account and the contra account can be reconciled from this payment alone.</p>
                </div>
            @endif
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Customer payment history</h2>
            @if ($payment->user)
                <a class="btn btn-sm" href="{{ route('admin.payments.transactions', ['q' => $payment->user->phone]) }}">Filter payments</a>
            @endif
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Payment</th>
                        <th class="num">Amount</th>
                        <th>Status</th>
                        <th>Gateway</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($customerPayments as $entry)
                        <tr>
                            <td>
                                <div class="cell-main"><a href="{{ route('admin.payments.show', $entry) }}">#{{ $entry->id }}</a></div>
                                <div class="cell-sub">{{ $entry->description ?: '—' }}</div>
                            </td>
                            <td class="num">{{ \App\Modules\Wallet\Support\Money::format($entry->amount, $entry->currency) }}</td>
                            <td>
                                <span class="badge {{ $entry->status === 'succeeded' ? 'is-green' : ($entry->status === 'failed' ? 'is-red' : ($entry->status === 'refunded' ? 'is-violet' : 'is-amber')) }}">
                                    {{ ucfirst($entry->status) }}
                                </span>
                            </td>
                            <td class="cell-sub mono">{{ $entry->gateway }}</td>
                            <td class="cell-sub">{{ $entry->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No other payments for this customer.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($payment->status === \App\Modules\Payments\Models\Payment::STATUS_SUCCEEDED && $payment->gateway !== 'wallet')
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Refund this payment</h2>
            </div>
            <form method="POST" action="{{ route('admin.payments.refund', $payment) }}" onsubmit="return confirm('Refund this payment?');">
                @csrf
                <div class="form-grid">
                    <div class="field">
                        <label for="amount">Amount (blank = full {{ number_format($payment->amount) }})</label>
                        <input class="input" id="amount" type="number" name="amount" min="1" max="{{ $payment->amount }}">
                    </div>
                    <div class="field">
                        <label for="reason">Reason</label>
                        <input class="input" id="reason" type="text" name="reason" maxlength="255" placeholder="Customer request">
                    </div>
                </div>
                <div class="form-actions">
                    <button class="btn btn-danger" type="submit">Refund payment</button>
                </div>
            </form>
        </section>
    @elseif ($payment->gateway === 'wallet')
        <section class="panel">
            <div class="panel-body">
                <div class="notice">Wallet-funded payments are refunded by cancelling the related order, which credits the wallet automatically.</div>
            </div>
        </section>
    @endif

    @if ($order)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Related order</h2>
                <a class="btn btn-sm" href="{{ route('admin.shop.orders.show', $order) }}">Open order</a>
            </div>
            <div class="detail-grid">
                <div>
                    <div class="detail-label">Order number</div>
                    <div class="detail-value mono">{{ $order->number }}</div>
                </div>
                <div>
                    <div class="detail-label">Fulfilment</div>
                    <div class="detail-value">{{ ucfirst($order->status) }}</div>
                </div>
                <div>
                    <div class="detail-label">Order payment</div>
                    <div class="detail-value">{{ ucfirst($order->payment_status) }}</div>
                </div>
                <div>
                    <div class="detail-label">Subtotal</div>
                    <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($order->subtotal, $order->currency) }}</div>
                </div>
                <div>
                    <div class="detail-label">Discount</div>
                    <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($order->discount_total, $order->currency) }}</div>
                </div>
                <div>
                    <div class="detail-label">Total</div>
                    <div class="detail-value">{{ \App\Modules\Wallet\Support\Money::format($order->total, $order->currency) }}</div>
                </div>
            </div>
        </section>
    @endif

    @if ($payment->metadata)
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Gateway metadata</h2>
            </div>
            <div class="panel-body">
                <pre class="mono" style="margin: 0; white-space: pre-wrap;">{{ json_encode($payment->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </div>
        </section>
    @endif
@endsection
