<div class="stat-grid">
    <div class="stat">
        <span class="stat-label">Total installs</span>
        <span class="stat-value">{{ number_format($stats['total']) }}</span>
        <span class="stat-hint">All registered devices</span>
    </div>
    <div class="stat is-green">
        <span class="stat-label">Claimed</span>
        <span class="stat-value">{{ number_format($stats['claimed']) }}</span>
        <span class="stat-hint">Linked to a user</span>
    </div>
    <div class="stat is-amber">
        <span class="stat-label">Anonymous</span>
        <span class="stat-value">{{ number_format($stats['anonymous']) }}</span>
        <span class="stat-hint">Not yet signed in</span>
    </div>
    <div class="stat is-blue">
        <span class="stat-label">Active 24h</span>
        <span class="stat-value">{{ number_format($stats['active_24h']) }}</span>
        <span class="stat-hint">Recently seen</span>
    </div>
    <div class="stat is-violet">
        <span class="stat-label">Android · iOS · Web</span>
        <span class="stat-value">{{ number_format($stats['android']) }} · {{ number_format($stats['ios']) }} · {{ number_format($stats['web']) }}</span>
        <span class="stat-hint">Split by platform</span>
    </div>
    <div class="stat is-red">
        <span class="stat-label">Uninstalled</span>
        <span class="stat-value">{{ number_format($stats['uninstalled']) }}</span>
        <span class="stat-hint">Churned installs</span>
    </div>
</div>
