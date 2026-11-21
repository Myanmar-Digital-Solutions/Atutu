<?php

namespace App\Modules\Wallet\Support\Manifests;

use App\Modules\MiniApps\Support\Manifest\AbstractMiniAppModule;
use App\Modules\MiniApps\Support\Manifest\MiniAppLink;
use App\Modules\MiniApps\Support\StatusTone;
use App\Modules\Users\Models\User;
use App\Modules\Wallet\Models\RedPacket;

/**
 * Lucky money handed friend to friend.
 *
 * A packet is drawn from the wallet, so the tile only borrows the charge capability
 * rather than moving balances itself.
 */
final class RedPacketManifest extends AbstractMiniAppModule
{
    protected string $slug = 'red-packet';

    protected string $name = 'Red Pocket';

    protected string $description = 'Send and open lucky money with friends.';

    protected string $icon = 'redeem';

    protected string $color = '#E23A3A';

    protected int $position = 14;

    protected string $module = 'Wallet';

    protected bool $financial = true;

    public function consumes(): array
    {
        return ['wallet.charge', 'chat.share'];
    }

    /**
     * @return array<string, MiniAppLink>
     */
    public function links(): array
    {
        return [
            'home' => MiniAppLink::make('home', 'red-packets', label: 'Red Packets'),
            'packet' => MiniAppLink::make('packet', 'red-packets', ['red_packet_id', 'code'], label: 'Red Packet'),
        ];
    }

    public function entities(): array
    {
        return ['wallet.red_packet'];
    }

    public function relatedApps(): array
    {
        return ['wallet', 'rewards', 'moments'];
    }

    /**
     * @return array{label: string, tone: string, badge: int|null}|null
     */
    public function statusFor(User $user): ?array
    {
        $count = RedPacket::query()
            ->where('sender_id', $user->id)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();

        return $count > 0 ? $this->entry($count.' unopened', StatusTone::INFO, $count) : null;
    }
}
