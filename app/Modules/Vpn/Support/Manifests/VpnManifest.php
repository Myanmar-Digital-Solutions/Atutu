<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Support\Manifests;

use App\Modules\MiniApps\Support\Bundle\BundleTier;
use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Vpn\Models\VpnServer;

/**
 * Bring your own Shadowsocks.
 *
 * The tile is a vault, not a service. Atutu never runs an exit node and never probes a server
 * a member added: what lives here is the member's own `ss://` links, encrypted at rest so a
 * database copy is not a list of passwords, plus the tunnel shape they want on each one. The
 * phone is what connects; the web console manages the library and reads its diagnostics,
 * because a browser cannot open a VPN and this app will not pretend otherwise.
 *
 * No `searches()` on purpose. A private server library belongs in the one screen the owner
 * opened, not in a global results rail that could surface a hostname where they did not look
 * for it.
 */
final class VpnManifest extends AbstractMiniAppModule
{
    protected string $slug = 'vpn';

    protected string $name = 'VPN';

    protected string $description = 'Keep your own Shadowsocks servers, tuned per server, on every device you sign in from.';

    protected string $icon = 'shield';

    protected string $color = '#0B6BCB';

    protected int $position = 57;

    protected string $module = 'Vpn';

    /**
     * The tunnel is a native core on the phone; the web console is part of the shell. Nothing
     * here is a downloadable bundle.
     */
    protected string $delivery = BundleTier::NATIVE;

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'vpn', label: 'VPN'),
            'server' => MiniAppLink::make('server', 'vpn-server', ['server'], label: 'Server'),
            'add' => MiniAppLink::make('add', 'vpn-add', label: 'Add server'),
        ];
    }

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return ['vpn.server'];
    }

    /**
     * @return list<string>
     */
    public function relatedApps(): array
    {
        return ['cloud-storage', 'doc-scanner', 'wallet'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $servers = VpnServer::query()->for($user)->count();

        if ($servers === 0) {
            return $this->entry('No server yet', StatusTone::NEUTRAL);
        }

        $default = VpnServer::query()->for($user)->where('is_default', true)->first();

        if ($default instanceof VpnServer) {
            return $this->entry('Ready · '.$default->remark, StatusTone::POSITIVE, $servers);
        }

        return $this->entry($this->count($servers, 'server'), StatusTone::NEUTRAL, $servers);
    }
}
