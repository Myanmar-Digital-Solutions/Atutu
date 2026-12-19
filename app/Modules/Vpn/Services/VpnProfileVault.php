<?php

declare(strict_types=1);

namespace App\Modules\Vpn\Services;

use App\Modules\Shared\Support\EncryptedValue;
use App\Modules\Users\Models\User;
use App\Modules\Vpn\Models\VpnServer;
use App\Modules\Vpn\Support\ShadowsocksLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Where a member's servers are written, and the only place the password is ever assembled.
 *
 * Every mutation goes through here so the rules cannot be bypassed by a client that posts a
 * prettier payload: the link is parsed before it is stored (never after), the parsed columns
 * and the ciphertext are always written in the same statement, and the default flag is moved
 * as one transaction rather than two requests a flaky phone might interrupt halfway.
 *
 * Nothing in this class touches the network. Atutu is not an exit node and does not probe the
 * servers its members bring, which is also why no endpoint here can be made to connect to an
 * address the caller chose.
 */
final class VpnProfileVault
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $user, array $input): VpnServer
    {
        $this->guardQuota($user);
        $link = $this->parse($input['link']);

        return DB::transaction(function () use ($user, $input, $link): VpnServer {
            $first = VpnServer::query()->for($user)->count() === 0;

            $server = VpnServer::query()->create([
                'user_id' => $user->id,
                ...$this->parsedColumns($link),
                'link_cipher' => EncryptedValue::encrypt($link->link),
                ...$this->optionColumns($input, defaults: true),
                'is_default' => $first,
                'sort_order' => $this->nextOrder($user),
            ]);

            return $server;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(VpnServer $server, array $input): VpnServer
    {
        $columns = $this->optionColumns($input, defaults: false);

        if (filled($input['link'] ?? null)) {
            $link = $this->parse((string) $input['link']);
            $columns = [...$this->parsedColumns($link), 'link_cipher' => EncryptedValue::encrypt($link->link)];
        }

        $server->fill($columns)->save();

        return $server->refresh();
    }

    /**
     * The profile a fresh tunnel should use when nothing was chosen. Exactly one row keeps
     * the flag, because a client that had to guess between two "defaults" would guess
     * differently on each platform.
     */
    public function makeDefault(User $user, int $serverId): VpnServer
    {
        return DB::transaction(function () use ($user, $serverId): VpnServer {
            $server = VpnServer::query()->for($user)->findOrFail($serverId);
            VpnServer::query()->for($user)->where('id', '!=', $server->id)->update(['is_default' => false]);
            $server->forceFill(['is_default' => true])->save();

            return $server;
        });
    }

    /**
     * Rearrange in one write. Missing ids are refused rather than appended, so a list two
     * devices edited at once cannot silently drop someone's server.
     *
     * @param  list<int>  $ids
     */
    public function reorder(User $user, array $ids): void
    {
        $owned = VpnServer::query()->for($user)->pluck('id')->all();

        if (count($ids) !== count($owned) || array_diff($ids, $owned) !== []) {
            throw ValidationException::withMessages([
                'order' => 'Send every server id, exactly once, in the order you want them.',
            ]);
        }

        DB::transaction(static function () use ($ids): void {
            foreach (array_values($ids) as $index => $id) {
                VpnServer::query()->whereKey($id)->update(['sort_order' => $index + 1]);
            }
        });
    }

    /**
     * A connect is counted, not logged: how often a profile gets used is a fact the member
     * wants; what they did through it is not the platform's to keep.
     */
    public function recordConnect(VpnServer $server): void
    {
        $server->forceFill([
            'connect_count' => (int) $server->connect_count + 1,
            'last_connected_at' => now(),
        ])->save();
    }

    /**
     * The link a tunnel needs. A row that cannot be decrypted is reported as such rather
     * than answered with null, because "paste it again" is actionable and "no link" is not.
     */
    public function reveal(VpnServer $server): string
    {
        $link = $server->link();

        if ($link === null || $link === '') {
            throw ValidationException::withMessages([
                'link' => 'This profile can no longer be decrypted. Remove it and paste the link again.',
            ]);
        }

        return $link;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function optionColumns(array $input, bool $defaults): array
    {
        $columns = [];

        // A label the member chose, kept separate from the link so renaming a server after
        // the fact never means re-pasting its password.
        if (filled($remark = $input['remark'] ?? null)) {
            $columns['remark'] = mb_substr(trim((string) $remark), 0, 180);
        }

        if (filled($mode = $input['mode'] ?? null)) {
            if (! in_array($mode, VpnServer::MODES, true)) {
                throw ValidationException::withMessages(['mode' => 'Choose vpn or proxy.']);
            }
            $columns['mode'] = $mode;
        } elseif ($defaults) {
            $columns['mode'] = VpnServer::MODE_VPN;
        }

        foreach (['bypass_local_networks', 'dns_through_tunnel'] as $switch) {
            if (array_key_exists($switch, $input)) {
                $columns[$switch] = (bool) $input[$switch];
            } elseif ($defaults) {
                $columns[$switch] = true;
            }
        }

        if (array_key_exists('blocked_apps', $input)) {
            $columns['blocked_apps'] = $this->packageNames($input['blocked_apps'] ?? []);
        }

        if (array_key_exists('bypass_subnets', $input)) {
            $columns['bypass_subnets'] = $this->cidrs($input['bypass_subnets'] ?? []);
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function packageNames(mixed $packages): array
    {
        $limit = max(1, (int) config('atutu.vpn.max_bypass_apps', 128));

        if (! is_array($packages)) {
            throw ValidationException::withMessages(['blocked_apps' => 'Send a list of app package names.']);
        }

        if (count($packages) > $limit) {
            throw ValidationException::withMessages([
                'blocked_apps' => "You can exclude up to {$limit} apps from the tunnel.",
            ]);
        }

        $clean = [];

        foreach ($packages as $package) {
            $package = is_string($package) ? trim($package) : '';

            // Android's own shape for a package name, which is what the engine's
            // `blockedApps` list is matched against. Anything else is a typo that would
            // silently fail to exclude the app it was named for.
            if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}(\.[A-Za-z][A-Za-z0-9_]{0,31})+$/', $package)) {
                throw ValidationException::withMessages([
                    // Quoted because an entry can be an ordinary word: "not" reads as a
                    // grammar fault until it is in marks that show it is the pasted value.
                    'blocked_apps' => "'".($package === '' ? 'empty' : $package)."' is not an app package name."
                        .' Use the form com.facebook.katana.',
                ]);
            }

            $clean[] = $package;
        }

        return array_values(array_unique($clean));
    }

    /**
     * @return list<string>
     */
    private function cidrs(mixed $cidrs): array
    {
        $limit = max(1, (int) config('atutu.vpn.max_bypass_subnets', 64));

        if (! is_array($cidrs)) {
            throw ValidationException::withMessages(['bypass_subnets' => 'Send a list of CIDR ranges.']);
        }

        if (count($cidrs) > $limit) {
            throw ValidationException::withMessages([
                'bypass_subnets' => "You can bypass up to {$limit} ranges.",
            ]);
        }

        $clean = [];

        foreach ($cidrs as $cidr) {
            $cidr = is_string($cidr) ? strtolower(trim($cidr)) : '';
            [$network, $prefix] = array_pad(explode('/', $cidr, 2), 2, '');
            $bits = str_contains($network, ':') ? 128 : 32;

            if ($network === '' || ! filter_var($network, FILTER_VALIDATE_IP)
                || ! ctype_digit((string) $prefix) || (int) $prefix > $bits) {
                throw ValidationException::withMessages([
                    'bypass_subnets' => "'".($cidr === '' ? 'empty' : $cidr)."' is not a CIDR range"
                        .' such as 192.168.0.0/16 or fc00::/7.',
                ]);
            }

            $clean[] = $network.'/'.$prefix;
        }

        return array_values(array_unique($clean));
    }

    private function parse(mixed $value): ShadowsocksLink
    {
        try {
            return ShadowsocksLink::parse((string) $value);
        } catch (\InvalidArgumentException $error) {
            throw ValidationException::withMessages(['link' => $error->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parsedColumns(ShadowsocksLink $link): array
    {
        return [
            'remark' => mb_substr($link->remark, 0, 180),
            'host' => mb_substr($link->host, 0, 255),
            'port' => $link->port,
            'cipher' => mb_substr($link->cipher, 0, 64),
            'transport' => $link->transport === null ? null : mb_substr($link->transport, 0, 24),
            'is_ipv6' => $link->isIpv6,
            'password_length' => $link->passwordLength,
        ];
    }

    private function nextOrder(User $user): int
    {
        return (int) VpnServer::query()->for($user)->max('sort_order') + 1;
    }

    private function guardQuota(User $user): void
    {
        $limit = max(1, (int) config('atutu.vpn.max_servers', 24));
        $held = VpnServer::query()->for($user)->count();

        if ($held >= $limit) {
            throw ValidationException::withMessages([
                'link' => "Your library holds {$limit} servers. Remove one before adding another.",
            ]);
        }
    }
}
