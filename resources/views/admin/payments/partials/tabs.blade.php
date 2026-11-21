@php
    $paymentPendingTopUps = \App\Modules\Payments\Models\Payment::query()
        ->where('gateway', 'manual')
        ->where('status', \App\Modules\Payments\Models\Payment::STATUS_PENDING)
        ->count();
    $paymentPendingMethods = \App\Modules\Payments\Models\PaymentMethod::query()
        ->where('status', \App\Modules\Payments\Models\PaymentMethod::STATUS_PENDING_REVIEW)
        ->count();

    $paymentTabs = [
        ['route' => 'admin.payments.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.payments.index'), 'count' => null],
        ['route' => 'admin.payments.transactions', 'label' => 'Transactions', 'active' => request()->routeIs(['admin.payments.transactions', 'admin.payments.show']), 'count' => null],
        ['route' => 'admin.payments.refunds', 'label' => 'Refunds', 'active' => request()->routeIs('admin.payments.refunds'), 'count' => null],
        ['route' => 'admin.payments.topups', 'label' => 'Top-ups', 'active' => request()->routeIs('admin.payments.topups'), 'count' => $paymentPendingTopUps],
        ['route' => 'admin.payments.methods.index', 'label' => 'Payment methods', 'active' => request()->routeIs('admin.payments.methods.*'), 'count' => $paymentPendingMethods],
        ['route' => 'admin.payments.gateways', 'label' => 'Gateways', 'active' => request()->routeIs('admin.payments.gateways'), 'count' => null],
        ['route' => 'admin.payments.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.payments.reports'), 'count' => null],
        ['route' => 'admin.payments.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.payments.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Payment sections">
    @foreach ($paymentTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
