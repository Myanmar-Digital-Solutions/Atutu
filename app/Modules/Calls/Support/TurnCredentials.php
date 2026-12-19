<?php

namespace App\Modules\Calls\Support;

/**
 * TURN relay configuration for WebRTC calls.
 *
 * A relay is the only way two phones behind symmetric NAT (most mobile networks) can
 * exchange media, and the credential that opens it must never live in a shipped client
 * bundle. With `turn_secret` set, the platform hands out the "TURN REST" shape coturn
 * accepts under `use-auth-secret` — username "<unix-expiry>:<label>", credential
 * base64(HMAC-SHA1(secret, username)) — so a leaked token expires on its own.
 */
class TurnCredentials
{
    private const MIN_TTL = 60;

    private const DEFAULT_TTL = 3600;

    private const MAX_TTL = 86400;

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return $this->parse(config('atutu.calls.turn_url', ''));
    }

    /**
     * @return list<string>
     */
    public function stunUrls(): array
    {
        return $this->parse(config('atutu.calls.stun_urls', ''));
    }

    public function available(): bool
    {
        return $this->urls() !== [];
    }

    /**
     * True when credentials are minted rather than read from a static pair.
     */
    public function rotating(): bool
    {
        return $this->available() && $this->secret() !== '';
    }

    public function ttl(): int
    {
        // A cleared admin field arrives as null, and (int) null is zero — which would
        // clamp every credential to the 60-second floor.
        return max(self::MIN_TTL, min(self::MAX_TTL, (int) (config('atutu.calls.turn_ttl') ?: self::DEFAULT_TTL)));
    }

    /**
     * One TURN entry for an `iceServers` array, plus how long it stays valid.
     *
     * Ephemeral credentials are only minted for an identified member: handing relay
     * access to an anonymous caller is a metered resource given away for free.
     *
     * @return array<string, mixed>|null
     */
    public function relay(?int $userId = null): ?array
    {
        $urls = $this->urls();

        if ($urls === []) {
            return null;
        }

        $secret = $this->secret();

        if ($userId !== null && $secret !== '') {
            $username = ($expiresAt = time() + $this->ttl()).':user-'.$userId;

            return [
                'urls' => $urls,
                'username' => $username,
                'credential' => base64_encode(hash_hmac('sha1', $username, $secret, true)),
                'expires_at' => $expiresAt,
            ];
        }

        $username = trim((string) config('atutu.calls.turn_username', ''));
        $password = (string) config('atutu.calls.turn_password', '');

        return array_filter([
            'urls' => $urls,
            'username' => $username !== '' ? $username : null,
            'credential' => $password !== '' ? $password : null,
            'expires_at' => null,
        ], fn ($value) => $value !== null);
    }

    /**
     * The complete list a client feeds to RTCPeerConnection.
     *
     * @return list<array<string, mixed>>
     */
    public function iceServers(?int $userId = null): array
    {
        $servers = [];

        $stun = $this->stunUrls();

        if ($stun !== []) {
            $servers[] = ['urls' => $stun];
        }

        // A rotating relay is only ever opened for one identified member, so a bootstrap
        // reader with no member behind it gets the STUN list and nothing more.
        if ($userId === null && $this->rotating()) {
            return $servers;
        }

        if (($relay = $this->relay($userId)) !== null) {
            $servers[] = array_diff_key(
                $relay,
                array_flip(['expires_at']),
            );
        }

        return $servers;
    }

    public function transportPolicy(): string
    {
        return config('atutu.calls.force_relay', false) ? 'relay' : 'all';
    }

    private function secret(): string
    {
        return trim((string) config('atutu.calls.turn_secret', ''));
    }

    /**
     * @return list<string>
     */
    private function parse(mixed $value): array
    {
        $entries = is_array($value) ? $value : (preg_split('/[\r\n,]+/', (string) $value) ?: []);

        return array_values(array_filter(array_map(
            static fn ($url) => trim((string) $url),
            $entries,
        ), static fn (string $url) => $url !== ''));
    }
}
