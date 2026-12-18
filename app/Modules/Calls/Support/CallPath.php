<?php

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\Call;
use App\Modules\Users\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Which network the two phones are really on, from what the signalling already carries.
 *
 * The server cannot see a device's radio, but it sees the egress address of every request and
 * the host candidates inside the SDP that passes through `/signal`, and the client can say what
 * interface it used and what `getStats()` picked once media flowed. Those four agree often enough
 * to label a call honestly instead of assuming every VoIP call is a "Wi-Fi call".
 *
 * A LAN address names a home or an office, so nothing raw is ever written: only an HMAC of the
 * /24 (or /64) is kept, which is enough to test equality between two peers and nothing else.
 */
class CallPath
{
    public const PATH_LAN = 'lan';

    public const PATH_SAME_NAT = 'same_nat';

    public const PATH_REMOTE = 'remote';

    public const PATH_UNKNOWN = 'unknown';

    public const IFACE_WIFI = 'wifi';

    public const IFACE_ETHERNET = 'ethernet';

    public const IFACE_CELLULAR = 'cellular';

    public const PAIR_RELAY = 'relay';

    public const LAN_PATHS = [self::PATH_LAN, self::PATH_SAME_NAT];

    /**
     * Segments that prove two peers can reach each other without leaving the building. 100.64/10
     * is included because a VPN or carrier-grade NAT overlay behaves like a LAN for media.
     *
     * @var list<string>
     */
    private const LAN_CIDRS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7'];

    /**
     * @var list<string>
     */
    private const IGNORED_CIDRS = ['127.0.0.0/8', '169.254.0.0/16', '::1/128', 'fe80::/10'];

    /**
     * @var list<string>
     */
    public const IFACES = [self::IFACE_WIFI, self::IFACE_ETHERNET, self::IFACE_CELLULAR];

    /**
     * @var list<string>
     */
    public const PAIRS = ['host', 'srflx', 'prflx', self::PAIR_RELAY];

    /**
     * Fold one request's evidence into the call and relabel it.
     *
     * @param  array{ip?:string|null,ip_source?:string|null,iface?:string|null,pair?:string|null,sdp?:string|null,candidate?:array<string,mixed>|string|null}  $facts
     */
    public function observe(Call $call, int $userId, array $facts = []): void
    {
        $probe = $this->probe($call);
        $peers = $probe['peers'];
        $peer = is_array($peers[$userId] ?? null) ? $peers[$userId] : [];

        $ip = self::address($facts['ip'] ?? null);

        if ($ip !== null && ! self::ignored($ip)) {
            if (self::lan($ip)) {
                $peer['subnet'] = self::digest(self::subnet($ip));
            } else {
                $peer['egress'] = self::digest($ip);
                $peer['egress_src'] = in_array($facts['ip_source'] ?? null, ['request', 'device'], true)
                    ? (string) $facts['ip_source']
                    : 'request';
            }
        }

        $lan = $this->lanFromSignalling($facts);

        if ($lan !== null) {
            $peer['subnet'] = self::digest(self::subnet($lan));
        }

        if (in_array($facts['iface'] ?? null, self::IFACES, true)) {
            $peer['iface'] = (string) $facts['iface'];
        }

        if (in_array($facts['pair'] ?? null, self::PAIRS, true)) {
            $peer['pair'] = (string) $facts['pair'];
        }

        if ($peer === []) {
            return;
        }

        $peers[$userId] = $peer;
        $probe['peers'] = $peers;

        [$path, $source] = self::derive($probe);

        if ($path === $call->media_path && $probe === $this->probe($call)) {
            return;
        }

        // Every ICE candidate arrives as its own signal, so a change-blind writer would update
        // the row dozens of times a call for a value that stopped moving after the answer.
        $call->forceFill([
            'media_path' => $path,
            'path_source' => $source,
            'path_probe' => $probe,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $probe
     * @return array{0:string,1:string|null}
     */
    public static function derive(array $probe): array
    {
        $peers = array_values(array_filter($probe['peers'] ?? [], 'is_array'));

        // A relay pair is a TURN server holding the media, which is only reached when the peers
        // could not find each other — so it outranks every earlier local-network read.
        if (self::any($peers, fn (array $peer): bool => ($peer['pair'] ?? null) === self::PAIR_RELAY)) {
            return [self::PATH_REMOTE, 'stats'];
        }

        $subnets = array_values(array_filter(array_column($peers, 'subnet')));

        if (count($subnets) >= 2 && count(array_unique($subnets)) === 1) {
            return [self::PATH_LAN, 'candidates'];
        }

        $egresses = array_values(array_filter(array_column($peers, 'egress')));

        if (count($egresses) >= 2 && count(array_unique($egresses)) === 1) {
            // Two phones behind one router look like one address to us. The media usually stays
            // inside, but we did not see the LAN addresses themselves, so the label says NAT.
            $fromDevice = self::any($peers, fn (array $peer): bool => ($peer['egress_src'] ?? 'request') === 'device');

            return [self::PATH_SAME_NAT, $fromDevice ? 'device' : 'egress'];
        }

        // Two addresses seen in the signalling of this call really are different networks. An
        // address from a device row is only where that phone was last seen, which is far too
        // stale to call a finished call remote, so an inference can match but never separate.
        $live = array_unique(array_column(
            array_values(array_filter(
                $peers,
                fn (array $peer): bool => ($peer['egress'] ?? null) !== null
                    && ($peer['egress_src'] ?? 'request') === 'request',
            )),
            'egress',
        ));

        if (count($live) >= 2) {
            return [self::PATH_REMOTE, 'egress'];
        }

        return [self::PATH_UNKNOWN, null];
    }

    /**
     * Every peer that said which radio it used: cellular anywhere kills the Wi-Fi label.
     *
     * @param  list<array<string, mixed>>  $peers
     */
    public static function overWifi(array $peers): ?bool
    {
        $reported = array_values(array_filter(array_column($peers, 'iface')));

        if ($reported === []) {
            return null;
        }

        if (in_array(self::IFACE_CELLULAR, $reported, true)) {
            return false;
        }

        return in_array(self::IFACE_WIFI, $reported, true);
    }

    /**
     * The callee's address before they have touched this call: their last live token, then their
     * last-seen device. Only an inference, so it is recorded as such and can be overwritten by
     * anything the signalling itself shows.
     */
    public function inferredEgress(int $userId): ?string
    {
        $ip = DB::table('personal_access_tokens')
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->whereNotNull('ip_address')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('last_used_at')
            ->value('ip_address');

        if ($ip === null) {
            $ip = DB::table('devices')
                ->where('user_id', $userId)
                ->whereNotNull('ip_address')
                ->where('last_seen_at', '>=', now()->subMinutes(15))
                ->orderByDesc('last_seen_at')
                ->value('ip_address');
        }

        $ip = self::address(is_string($ip) ? $ip : null);

        return $ip !== null && ! self::ignored($ip) ? $ip : null;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function lanFromSignalling(array $facts): ?string
    {
        foreach ($this->candidateLines($facts) as $line) {
            $address = self::hostAddress($line);

            if ($address !== null && self::lan($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<string>
     */
    private function candidateLines(array $facts): array
    {
        $lines = [];

        if (isset($facts['sdp']) && is_string($facts['sdp'])) {
            preg_match_all('/^a=candidate:(.+)$/mi', $facts['sdp'], $found);
            $lines = array_merge($lines, $found[1] ?? []);
        }

        $candidate = $facts['candidate'] ?? null;

        if (is_array($candidate) && isset($candidate['candidate']) && is_string($candidate['candidate'])) {
            $lines[] = $candidate['candidate'];
        } elseif (is_string($candidate)) {
            $lines[] = $candidate;
        }

        return $lines;
    }

    /**
     * The connection address of a `typ host` candidate, which is the only kind that names a local
     * interface: `srflx` is the public address a STUN reply saw, and `relay` is the TURN server.
     * A mDNS-obfuscated `.local` name simply fails to parse, which is the honest answer.
     */
    private static function hostAddress(string $line): ?string
    {
        $parts = preg_split('/\s+/', trim(str_replace('"', ' ', $line)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $typ = array_search('typ', $parts, true);

        if ($typ === false || ($parts[$typ + 1] ?? '') !== 'host') {
            return null;
        }

        return self::address($parts[4] ?? null);
    }

    /**
     * @return array{peers: array<int, array<string, mixed>>}
     */
    private function probe(Call $call): array
    {
        $raw = $call->path_probe;
        $peers = is_array($raw['peers'] ?? null) ? $raw['peers'] : [];

        return ['peers' => array_filter($peers, 'is_array') + []];
    }

    private static function address(?string $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        if ($value === null || $value === '' || $value === 'unknown') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    /**
     * @param  list<array<string, mixed>>  $peers
     */
    private static function any(array $peers, callable $test): bool
    {
        foreach ($peers as $peer) {
            if ($test($peer)) {
                return true;
            }
        }

        return false;
    }

    private static function subnet(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed !== false && strlen($packed) === 4) {
            return 'v4:'.implode('.', array_slice(explode('.', $ip), 0, 3));
        }

        if ($packed !== false) {
            return 'v6:'.bin2hex(substr((string) $packed, 0, 8));
        }

        return 'name:'.strtolower($ip);
    }

    private static function digest(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private static function lan(string $ip): bool
    {
        return self::inAny($ip, self::LAN_CIDRS);
    }

    private static function ignored(string $ip): bool
    {
        return self::inAny($ip, self::IGNORED_CIDRS);
    }

    /**
     * @param  list<string>  $cidrs
     */
    private static function inAny(string $ip, array $cidrs): bool
    {
        $address = @inet_pton($ip);

        if ($address === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $base = @inet_pton($network);

            if ($base === false || strlen($base) !== strlen($address)) {
                continue;
            }

            $bytes = (int) floor($bits / 8);
            $remainder = $bits % 8;

            if (substr($address, 0, $bytes) !== substr($base, 0, $bytes)) {
                continue;
            }

            if ($remainder === 0) {
                return true;
            }

            $mask = 0xFF << (8 - $remainder) & 0xFF;

            if ((ord($address[$bytes]) & $mask) === (ord($base[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
