@php
    $notificationUnread = \App\Modules\Notifications\Models\UserNotification::query()
        ->whereNull('read_at')
        ->count();
    $notificationRecipients = \App\Modules\Notifications\Models\UserNotification::query()
        ->distinct()
        ->count('user_id');
    $notificationTypes = \App\Modules\Notifications\Models\UserNotification::query()
        ->distinct()
        ->count('type');

    $notificationTabs = [
        ['route' => 'admin.notifications.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.notifications.index'), 'count' => null],
        ['route' => 'admin.notifications.feed', 'label' => 'Feed', 'active' => request()->routeIs('admin.notifications.feed'), 'count' => null],
        ['route' => 'admin.notifications.unread', 'label' => 'Unread', 'active' => request()->routeIs('admin.notifications.unread'), 'count' => $notificationUnread],
        ['route' => 'admin.notifications.recipients', 'label' => 'Recipients', 'active' => request()->routeIs('admin.notifications.recipients'), 'count' => $notificationRecipients],
        ['route' => 'admin.notifications.compose', 'label' => 'Broadcast', 'active' => request()->routeIs('admin.notifications.compose'), 'count' => null],
        ['route' => 'admin.notifications.types', 'label' => 'Types', 'active' => request()->routeIs('admin.notifications.types'), 'count' => $notificationTypes],
        ['route' => 'admin.notifications.deliveries', 'label' => 'Delivery', 'active' => request()->routeIs('admin.notifications.deliveries'), 'count' => null],
        ['route' => 'admin.notifications.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.notifications.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Notification sections">
    @foreach ($notificationTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
