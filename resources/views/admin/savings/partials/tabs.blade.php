@php
    $savingsMatured = \App\Modules\Savings\Models\SavingsAccount::query()
        ->where('status', \App\Modules\Savings\Models\SavingsAccount::STATUS_MATURED)
        ->count();

    $savingsTabs = [
        ['route' => 'admin.savings.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.savings.index'), 'count' => null],
        ['route' => 'admin.savings.plans.index', 'label' => 'Plans', 'active' => request()->routeIs([
            'admin.savings.plans.*',
            'admin.savings.edit',
        ]), 'count' => null],
        ['route' => 'admin.savings.accounts.index', 'label' => 'Accounts', 'active' => request()->routeIs('admin.savings.accounts.*'), 'count' => null],
        ['route' => 'admin.savings.transactions.index', 'label' => 'Transactions', 'active' => request()->routeIs('admin.savings.transactions.*'), 'count' => null],
        ['route' => 'admin.savings.maturities', 'label' => 'Maturities', 'active' => request()->routeIs('admin.savings.maturities'), 'count' => $savingsMatured],
        ['route' => 'admin.savings.interest', 'label' => 'Interest', 'active' => request()->routeIs('admin.savings.interest'), 'count' => null],
        ['route' => 'admin.savings.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.savings.reports'), 'count' => null],
        ['route' => 'admin.savings.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.savings.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Savings sections">
    @foreach ($savingsTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
