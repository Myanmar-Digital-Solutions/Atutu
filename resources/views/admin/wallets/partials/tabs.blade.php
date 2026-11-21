@php
    $walletPendingWithdrawals = \App\Modules\Wallet\Models\WalletWithdrawal::query()
        ->where('status', \App\Modules\Wallet\Models\WalletWithdrawal::STATUS_PENDING)
        ->count();

    $walletTabs = [
        ['route' => 'admin.wallets.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.wallets.index'), 'count' => null],
        ['route' => 'admin.wallets.accounts.index', 'label' => 'Wallets', 'active' => request()->routeIs(['admin.wallets.accounts.*', 'admin.wallets.show']), 'count' => null],
        ['route' => 'admin.wallets.transactions.index', 'label' => 'Transactions', 'active' => request()->routeIs('admin.wallets.transactions.*'), 'count' => null],
        ['route' => 'admin.wallets.transfers.index', 'label' => 'Transfers', 'active' => request()->routeIs('admin.wallets.transfers.*'), 'count' => null],
        ['route' => 'admin.wallets.withdrawals.index', 'label' => 'Withdrawals', 'active' => request()->routeIs('admin.wallets.withdrawals.*'), 'count' => $walletPendingWithdrawals],
        ['route' => 'admin.wallets.red-packets.index', 'label' => 'Red packets', 'active' => request()->routeIs('admin.wallets.red-packets.*'), 'count' => null],
        ['route' => 'admin.wallets.system.index', 'label' => 'System accounts', 'active' => request()->routeIs('admin.wallets.system.*'), 'count' => null],
        ['route' => 'admin.wallets.reconciliations.index', 'label' => 'Reconciliation', 'active' => request()->routeIs('admin.wallets.reconciliations.*'), 'count' => null],
        ['route' => 'admin.wallets.periods.index', 'label' => 'Periods', 'active' => request()->routeIs('admin.wallets.periods.*'), 'count' => null],
        ['route' => 'admin.wallets.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.wallets.reports'), 'count' => null],
        ['route' => 'admin.wallets.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.wallets.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Wallet sections">
    @foreach ($walletTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
