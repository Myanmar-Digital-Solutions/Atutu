@extends('admin.layouts.app')

@section('title', $wallet->isSystem() ? 'System account' : 'Wallet')
@section('heading', 'Wallets')
@section('subheading', ($wallet->isSystem() ? 'System account · '.$wallet->label() : 'Wallet · '.($wallet->user?->displayName() ?? 'Deleted member')).' · '.($wallet->isSystem() ? 'Contra ledger · '.$wallet->code : 'Ledger for customer #'.$wallet->user_id))

@section('content')
    @include('admin.wallets.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Balance</span>
            <span class="stat-value">{{ number_format($wallet->balance) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($wallet->currency) }} available</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Lifetime credits</span>
            <span class="stat-value">{{ number_format($stats['credits']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($wallet->currency) }} received</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Lifetime debits</span>
            <span class="stat-value">{{ number_format($stats['debits']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($wallet->currency) }} spent</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Transactions</span>
            <span class="stat-value">{{ number_format($stats['entries']) }}</span>
            <span class="stat-hint">{{ $stats['last_activity'] ? \Illuminate\Support\Carbon::parse($stats['last_activity'])->diffForHumans() : 'No activity' }}</span>
        </div>
    </div>

    <section class="panel">
        <div class="profile">
            <div class="profile-id">
                <div>
                    <div class="profile-name">
                        {{ \App\Modules\Wallet\Support\Money::format($wallet->balance, $wallet->currency) }}
                        <span class="badge {{ $wallet->isSystem() ? 'is-gray' : 'is-green' }}">{{ $wallet->isSystem() ? 'Contra account' : 'Available balance' }}</span>
                        @if (! $wallet->isSystem() && $wallet->isRestricted())
                            <span class="badge is-red">Frozen</span>
                        @endif
                    </div>
                    <div class="profile-sub">
                        @if ($wallet->isSystem())
                            {{ $wallet->name }} · <span class="mono">{{ $wallet->code }}</span>
                        @elseif ($wallet->user)
                            <a href="{{ route('admin.users.show', $wallet->user_id) }}">{{ $wallet->user->displayName() }}</a> · {{ $wallet->user->phone }}
                        @else
                            Deleted member
                        @endif
                        · wallet #{{ $wallet->id }}
                    </div>
                </div>
            </div>
            <div class="profile-actions">
                <a class="btn" href="{{ $wallet->isSystem() ? route('admin.wallets.system.index') : route('admin.wallets.accounts.index') }}">Back to wallets</a>
            </div>
        </div>
    </section>

    <div class="grid-2">
        @if ($wallet->isSystem())
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Contra account</h2>
                </div>
                <div class="panel-body">
                    <p class="cell-sub" style="margin: 0;">System accounts are read-only. They receive the other leg of every customer wallet movement, so the ledger balances without manual adjustments.</p>
                </div>
            </section>
        @else
            @php
                $adjustType = old('type', 'credit');
                $adjustAmount = old('amount');
                $initialAmount = is_numeric($adjustAmount) ? (int) $adjustAmount : null;
                $initialAfter = $initialAmount === null
                    ? null
                    : ($adjustType === 'debit' ? (int) $wallet->balance - $initialAmount : (int) $wallet->balance + $initialAmount);
            @endphp
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Adjust balance</h2>
                    <span class="badge is-gray">{{ \App\Modules\Wallet\Support\Money::format($wallet->balance, $wallet->currency) }} available</span>
                </div>
                @if ($errors->has('wallet'))
                    <div class="panel-body" style="padding-bottom: 0;"><div class="error-box" style="margin-bottom: 0;">{{ $errors->first('wallet') }}</div></div>
                @endif
                <form method="POST" action="{{ route('admin.wallets.adjust', $wallet) }}" id="wallet-adjust" data-balance="{{ (int) $wallet->balance }}" data-currency="{{ $wallet->currency }}">
                    @csrf
                    <div class="form-grid">
                        <div class="field">
                            <label for="adjust-type">Direction</label>
                            <select class="select" id="adjust-type" name="type" required>
                                <option value="credit" @selected($adjustType === 'credit')>Credit (add funds)</option>
                                <option value="debit" @selected($adjustType === 'debit')>Debit (remove funds)</option>
                            </select>
                            @error('type')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field">
                            <label for="adjust-amount">Amount ({{ \App\Modules\Wallet\Support\Money::label($wallet->currency) }})</label>
                            <input class="input" id="adjust-amount" type="number" name="amount" step="1" inputmode="numeric" min="1" max="100000000" value="{{ $adjustAmount }}" required>
                            <div class="quick-amounts" role="group" aria-label="Quick amounts">
                                @foreach ([1000, 10000, 100000, 1000000] as $quick)
                                    <button type="button" class="quick-chip" data-adjust-amount="{{ $quick }}">{{ number_format($quick) }}</button>
                                @endforeach
                                @if ((int) $wallet->balance > 0)
                                    <button type="button" class="quick-chip is-debit" data-adjust-all>Debit all</button>
                                @endif
                            </div>
                            @error('amount')<p class="field-error">{{ $message }}</p>@enderror
                            <p class="field-help" id="adjust-warning" hidden></p>
                        </div>
                        <div class="field full">
                            <label for="adjust-description">Reason shown to the customer</label>
                            <input class="input" id="adjust-description" type="text" name="description" maxlength="255" value="{{ old('description') }}" placeholder="Goodwill credit for order delay" required>
                            @error('description')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <div class="field full">
                            <div class="adjust-preview" id="adjust-preview">
                                <div>
                                    <div class="detail-label">Current balance</div>
                                    <div class="adjust-value" id="adjust-before">{{ \App\Modules\Wallet\Support\Money::format($wallet->balance, $wallet->currency) }}</div>
                                </div>
                                <span class="adjust-arrow" aria-hidden="true">→</span>
                                <div>
                                    <div class="detail-label">New balance</div>
                                    <div class="adjust-value" id="adjust-after">{{ $initialAfter === null ? '—' : \App\Modules\Wallet\Support\Money::format($initialAfter, $wallet->currency) }}</div>
                                </div>
                            </div>
                            <p class="field-help">Posts a matching entry to the manual adjustments ledger account and notifies the customer.</p>
                        </div>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" id="adjust-submit">Apply adjustment</button>
                    </div>
                </form>
            </section>

            <script>
                (function () {
                    const form = document.getElementById('wallet-adjust');
                    if (!form) {
                        return;
                    }

                    const balance = Number(form.dataset.balance || 0);
                    const currency = form.dataset.currency || '';
                    const type = document.getElementById('adjust-type');
                    const amount = document.getElementById('adjust-amount');
                    const description = document.getElementById('adjust-description');
                    const after = document.getElementById('adjust-after');
                    const warning = document.getElementById('adjust-warning');
                    const preview = document.getElementById('adjust-preview');
                    const submit = document.getElementById('adjust-submit');
                    const chips = Array.from(document.querySelectorAll('.quick-chip'));
                    const fmt = (value) => Number(value).toLocaleString('en-US');

                    function state() {
                        const isDebit = type.value === 'debit';
                        const value = Math.max(0, Math.floor(Number(amount.value) || 0));

                        return { isDebit, value, next: isDebit ? balance - value : balance + value };
                    }

                    function render() {
                        const { isDebit, value, next } = state();
                        const over = isDebit && value > balance;
                        const hasAmount = value > 0;

                        after.textContent = hasAmount ? fmt(next) + ' ' + currency : '—';
                        after.classList.toggle('is-negative', hasAmount && next < 0);
                        preview.classList.toggle('is-blocked', over);

                        warning.hidden = !over;
                        warning.textContent = over
                            ? 'Amount exceeds the available balance of ' + fmt(balance) + ' ' + currency + '.'
                            : '';

                        amount.setCustomValidity(over ? 'Amount exceeds the available balance.' : '');
                        submit.disabled = over;
                        submit.title = over ? 'Reduce the amount to the available balance.' : '';

                        chips.forEach((chip) => {
                            const all = chip.hasAttribute('data-adjust-all');
                            chip.classList.toggle(
                                'is-active',
                                all ? isDebit && value === balance && balance > 0 : Number(chip.dataset.adjustAmount) === value,
                            );
                        });
                    }

                    amount.addEventListener('input', render);
                    type.addEventListener('change', render);

                    chips.forEach((chip) => {
                        chip.addEventListener('click', () => {
                            if (chip.hasAttribute('data-adjust-all')) {
                                type.value = 'debit';
                                amount.value = String(balance);
                            } else {
                                amount.value = chip.dataset.adjustAmount;
                            }

                            render();
                            amount.focus();
                        });
                    });

                    form.addEventListener('submit', (event) => {
                        const { isDebit, value, next } = state();

                        if (isDebit && value > balance) {
                            event.preventDefault();
                            amount.reportValidity();

                            return;
                        }

                        if (!form.checkValidity()) {
                            event.preventDefault();
                            form.reportValidity();

                            return;
                        }

                        const message = [
                            (isDebit ? 'Debit ' : 'Credit ') + fmt(value) + ' ' + currency + '?',
                            '',
                            'Current balance: ' + fmt(balance) + ' ' + currency,
                            'New balance: ' + fmt(next) + ' ' + currency,
                            'Reason: ' + description.value.trim(),
                        ].join('\n');

                        if (!window.confirm(message)) {
                            event.preventDefault();
                        }
                    });

                    render();
                })();
            </script>
        @endif

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Summary</h2>
            </div>
            <div class="panel-body">
                <div class="detail-grid" style="padding: 0;">
                    <div>
                        <div class="detail-label">Lifetime credits</div>
                        <div class="detail-value">{{ number_format($stats['credits']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Lifetime debits</div>
                        <div class="detail-value">{{ number_format($stats['debits']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Transactions</div>
                        <div class="detail-value">{{ number_format($stats['entries']) }}</div>
                    </div>
                    <div>
                        <div class="detail-label">Last activity</div>
                        <div class="detail-value">{{ $stats['last_activity'] ? \Illuminate\Support\Carbon::parse($stats['last_activity'])->diffForHumans() : '—' }}</div>
                    </div>
                    <div>
                        <div class="detail-label">{{ $wallet->isSystem() ? 'Opened' : 'Customer since' }}</div>
                        <div class="detail-value">{{ $wallet->created_at?->format('M j, Y') }}</div>
                    </div>
                    @unless ($wallet->isSystem())
                        <div>
                            <div class="detail-label">Wallet number</div>
                            <div class="detail-value mono">{{ $account['number'] ?? '—' }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Transaction PIN</div>
                            <div class="detail-value">{{ $pinSet ? 'Configured' : 'Not set' }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Status</div>
                            <div class="detail-value">{{ $wallet->isRestricted() ? 'Frozen' : 'Active' }}</div>
                        </div>
                    @endunless
                </div>
            </div>
        </section>
    </div>

    @unless ($wallet->isSystem())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Wallet controls</h2>
                <span class="badge {{ $wallet->isRestricted() ? 'is-red' : 'is-green' }}">{{ $wallet->isRestricted() ? 'Frozen' : 'Active' }}</span>
            </div>
            <div class="panel-body">
                @if ($wallet->isRestricted())
                    <p class="cell-sub" style="margin-top: 0;">Debits, transfers and withdrawals are blocked. Credits, refunds and adjustments can still post to the ledger.</p>
                    <div class="detail-grid" style="padding: 0; margin-bottom: 12px;">
                        <div>
                            <div class="detail-label">Restricted at</div>
                            <div class="detail-value">{{ $wallet->restricted_at?->format('M j, Y H:i') ?? '—' }}</div>
                        </div>
                        <div>
                            <div class="detail-label">Reason</div>
                            <div class="detail-value">{{ $wallet->restriction_reason ?: '—' }}</div>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.wallets.unfreeze', $wallet) }}" onsubmit="return confirm('Lift this wallet restriction?');">
                        @csrf
                        <button class="btn btn-success" type="submit">Lift restriction</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.wallets.freeze', $wallet) }}" onsubmit="return confirm('Freeze this wallet? The customer will not be able to send or withdraw funds.');" style="display: flex; gap: 8px; align-items: flex-end; flex-wrap: wrap;">
                        @csrf
                        <div class="field" style="flex: 1; min-width: 240px; margin: 0;">
                            <label for="freeze-reason">Reason shown to the customer</label>
                            <input class="input" id="freeze-reason" type="text" name="reason" maxlength="255" required placeholder="Suspicious activity under review">
                            @error('reason')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                        <button class="btn btn-danger" type="submit">Freeze wallet</button>
                    </form>
                    <p class="field-help" style="margin-bottom: 0;">Blocks debits, transfers and withdrawals. Credits and refunds still post to the ledger.</p>
                @endif
            </div>
        </section>
    @endunless

    <section class="panel">
        <div class="panel-head">
            <form class="filters" method="GET" action="{{ route('admin.wallets.show', $wallet) }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Search description">
                <select class="select" name="type" onchange="this.form.submit()">
                    <option value="all" @selected($type === 'all')>Both directions</option>
                    <option value="credit" @selected($type === 'credit')>Credits only</option>
                    <option value="debit" @selected($type === 'debit')>Debits only</option>
                </select>
                <select class="select" name="reason" onchange="this.form.submit()">
                    <option value="all" @selected($reason === 'all')>All reasons</option>
                    @foreach ($reasons as $option)
                        <option value="{{ $option }}" @selected($reason === $option)>{{ ucfirst(str_replace('_', ' ', $option)) }}</option>
                    @endforeach
                </select>
                @include('admin.partials.date-filter')
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $type !== 'all' || $reason !== 'all' || request('from') || request('to'))
                    <a class="btn btn-muted" href="{{ route('admin.wallets.show', $wallet) }}">Reset</a>
                @endif
            </form>
            <span class="badge is-gray">{{ number_format($transactions->total()) }} entries</span>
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
                        <th>Reference</th>
                        <th>Counterparty</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($transactions as $transaction)
                        <tr data-record="{{ route('admin.records.show', ['wallet-transaction', $transaction->id]) }}">
                            <td class="cell-main">#{{ $transaction->id }}</td>
                            <td>
                                <span class="badge {{ $transaction->type === 'credit' ? 'is-green' : 'is-red' }}">{{ ucfirst($transaction->type) }}</span>
                            </td>
                            <td class="cell-sub">
                                {{ ucfirst($transaction->reason) }}
                                @if ($transaction->description)
                                    <div style="margin-top: 1px;">{{ $transaction->description }}</div>
                                @endif
                            </td>
                            <td class="num">{{ $transaction->type === 'credit' ? '+' : '−' }}{{ number_format($transaction->amount) }}</td>
                            <td class="num">{{ number_format($transaction->balance_after) }}</td>
                            <td class="cell-sub mono">
                                @if ($transaction->reference_type)
                                    {{ class_basename($transaction->reference_type) }} #{{ $transaction->reference_id }}
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">
                                @if ($transaction->counterpartyWallet)
                                    @if ($transaction->counterpartyWallet->isSystem())
                                        {{ $transaction->counterpartyWallet->label() }}
                                        <div class="mono">{{ $transaction->counterpartyWallet->code }}</div>
                                    @else
                                        <a href="{{ route('admin.wallets.show', $transaction->counterpartyWallet) }}">{{ $transaction->counterpartyWallet->user?->displayName() ?? 'Deleted member' }}</a>
                                    @endif
                                @else
                                    —
                                @endif
                            </td>
                            <td class="cell-sub">{{ $transaction->created_at?->format('M j, Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="empty">No ledger entries yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            @include('admin.partials.pagination', ['paginator' => $transactions])
        </div>
    </section>
@endsection
