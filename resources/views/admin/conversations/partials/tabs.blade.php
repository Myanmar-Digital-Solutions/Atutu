@php
    $conversationTotal = \App\Modules\Chat\Models\Conversation::query()->count();
    $conversationDirect = \App\Modules\Chat\Models\Conversation::query()->where('type', 'direct')->count();
    $conversationGroups = \App\Modules\Chat\Models\Conversation::query()->where('type', 'group')->count();
    $conversationPinned = \App\Modules\Chat\Models\Conversation::query()->whereNotNull('pinned_message_id')->count();
    $conversationActiveToday = \App\Modules\Chat\Models\Conversation::query()
        ->where('last_message_at', '>=', now()->startOfDay())
        ->count();
    $conversationLiveCalls = \App\Modules\Calls\Models\Call::query()
        ->whereIn('status', [\App\Modules\Calls\Models\Call::STATUS_RINGING, \App\Modules\Calls\Models\Call::STATUS_ACTIVE])
        ->count();

    $onList = request()->routeIs('admin.conversations.index');
    $onThread = request()->routeIs('admin.conversations.show');
    $currentType = (string) request('type', 'all');
    $currentFilter = (string) request('filter', 'all');

    $conversationTabs = [
        ['route' => 'admin.conversations.index', 'params' => [], 'label' => 'Overview', 'active' => $onThread || ($onList && $currentType === 'all' && $currentFilter === 'all'), 'count' => $conversationTotal],
        ['route' => 'admin.conversations.index', 'params' => ['type' => 'direct'], 'label' => 'Direct', 'active' => $onList && $currentType === 'direct', 'count' => $conversationDirect],
        ['route' => 'admin.conversations.index', 'params' => ['type' => 'group'], 'label' => 'Groups', 'active' => $onList && $currentType === 'group', 'count' => $conversationGroups],
        ['route' => 'admin.conversations.index', 'params' => ['filter' => 'pinned'], 'label' => 'Pinned', 'active' => $onList && $currentFilter === 'pinned', 'count' => $conversationPinned],
        ['route' => 'admin.conversations.index', 'params' => ['filter' => 'active'], 'label' => 'Active today', 'active' => $onList && $currentFilter === 'active', 'count' => $conversationActiveToday],
        ['route' => 'admin.calls.index', 'params' => [], 'label' => 'Calls', 'active' => request()->routeIs('admin.calls.*'), 'count' => $conversationLiveCalls],
        ['route' => 'admin.conversations.settings', 'params' => [], 'label' => 'Settings', 'active' => request()->routeIs('admin.conversations.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Conversation sections">
    @foreach ($conversationTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route'], $tab['params']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
