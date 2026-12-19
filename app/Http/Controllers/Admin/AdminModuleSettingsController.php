<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Settings\Services\SettingsGroupEditor;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminModuleSettingsController extends Controller
{
    private const LABELS = [
        'ads' => 'Advertise',
        'approvals' => 'Approvals',
        'audit' => 'Audit log',
        'business' => 'Business accounts',
        'calls' => 'Calls',
        'conversations' => 'Conversations',
        'devices' => 'Devices',
        'donations' => 'Donations',
        'harvest' => 'Internet harvest',
        'hireme' => 'HireMe',
        'learning' => 'Learning',
        'locations' => 'Locations',
        'marketplace' => 'Marketplace',
        'market-prices' => 'Market prices',
        'memberships' => 'Memberships',
        'miniapps' => 'Mini apps',
        'notifications' => 'Notifications',
        'otps' => 'OTP logs',
        'payments' => 'Payments',
        'reports' => 'Reports',
        'savings' => 'Savings',
        'shop' => 'Shop',
        'taxi' => 'Taxi',
        'trades' => 'Trade',
        'users' => 'Users',
        'vpn' => 'VPN',
        'wallets' => 'Wallets',
        'weather' => 'Natural disasters & alerts',
        'webhooks' => 'Webhooks',
    ];

    public function __construct(private readonly SettingsGroupEditor $editor) {}

    public function show(Request $request, string $module, string $group): View
    {
        $payload = $this->editor->read($request, $group);

        return view('admin.modules.settings', [
            'module' => $module,
            'moduleLabel' => self::LABELS[$module] ?? ($payload['definition']['label'] ?? 'Settings'),
            'groupSlug' => $group,
            'group' => $payload['definition'],
            'fields' => $payload['fields'],
            'values' => $payload['values'],
            'configured' => $payload['configured'],
            'secretSet' => $payload['secretSet'],
            'options' => $payload['options'],
        ]);
    }

    public function update(Request $request, string $module, string $group, AuditLogger $audit): RedirectResponse
    {
        $this->editor->save($request, $group, $audit);

        return redirect()
            ->route('admin.'.$module.'.settings')
            ->with('status', 'Settings saved.');
    }
}
