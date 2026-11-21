@php
    $donationActiveCampaigns = \App\Modules\Donations\Models\DonationCampaign::query()
        ->visible()
        ->count();
    $donationActiveRecurring = \App\Modules\Donations\Models\DonationRecurringPlan::query()
        ->where('status', \App\Modules\Donations\Models\DonationRecurringPlan::STATUS_ACTIVE)
        ->count();

    $donationTabs = [
        ['route' => 'admin.donations.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.donations.index'), 'count' => null],
        ['route' => 'admin.donations.campaigns', 'label' => 'Campaigns', 'active' => request()->routeIs(['admin.donations.campaigns', 'admin.donations.show']), 'count' => $donationActiveCampaigns],
        ['route' => 'admin.donations.records', 'label' => 'Donations', 'active' => request()->routeIs('admin.donations.records'), 'count' => null],
        ['route' => 'admin.donations.recurring', 'label' => 'Recurring', 'active' => request()->routeIs('admin.donations.recurring'), 'count' => $donationActiveRecurring],
        ['route' => 'admin.donations.donors', 'label' => 'Donors', 'active' => request()->routeIs('admin.donations.donors'), 'count' => null],
        ['route' => 'admin.donations.reports', 'label' => 'Reports', 'active' => request()->routeIs('admin.donations.reports'), 'count' => null],
        ['route' => 'admin.donations.settings', 'label' => 'Settings', 'active' => request()->routeIs('admin.donations.settings'), 'count' => null],
    ];
@endphp

<nav class="tabs" aria-label="Donation sections">
    @foreach ($donationTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">
            {{ $tab['label'] }}
            @if ($tab['count'] !== null && (int) $tab['count'] > 0)
                <span class="tab-count">{{ number_format((int) $tab['count']) }}</span>
            @endif
        </a>
    @endforeach
</nav>
