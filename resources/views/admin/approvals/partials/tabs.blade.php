@php
    $approvalTabs = [
        ['tab' => 'overview', 'label' => 'Overview', 'count' => null],
        ['tab' => 'topups', 'label' => 'Top-up receipts', 'count' => $counts['topups'] ?? null],
        ['tab' => 'methods', 'label' => 'Payment methods', 'count' => $counts['methods'] ?? null],
        ['tab' => 'withdrawals', 'label' => 'Withdrawals', 'count' => $counts['withdrawals'] ?? null],
    ];
@endphp

<nav class="tabs" aria-label="Approval sections">
    @foreach ($approvalTabs as $item)
        <a class="tab {{ ($tab ?? null) === $item['tab'] ? 'is-active' : '' }}" href="{{ route('admin.approvals.index', ['tab' => $item['tab']]) }}">
            {{ $item['label'] }}
            @if ($item['count'] !== null && (int) $item['count'] > 0)
                <span class="tab-count">{{ number_format((int) $item['count']) }}</span>
            @endif
        </a>
    @endforeach
    <a class="tab {{ request()->routeIs('admin.approvals.settings') ? 'is-active' : '' }}" href="{{ route('admin.approvals.settings') }}">
        Settings
    </a>
</nav>
