<?php

namespace App\Modules\MiniApps\Support\Bundle;

use RuntimeException;

/**
 * Ed25519 over the bytes of a bundle artifact.
 *
 * The transport is already TLS, so the signature is not there to protect the download
 * from eavesdropping — it is there so a phone can prove a bundle came from this server
 * even when the URL it was handed is served by a CDN, a mirror, or an attacker who
 * managed to rewrite one field of a cached catalog response. The verifying half ships
 * inside the app, which is why rotation is additive rather than a replacement.
 */
final class BundleSigner
{
    private const KEY_BYTES = SODIUM_CRYPTO_SIGN_SEEDBYTES;

    public function __construct(
        private readonly ?string $seed = null,
        private readonly array $verifyKeys = [],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            seed: self::readSecret((string) config('atutu.platform.release_signing_seed', '')),
            verifyKeys: (array) config('atutu.platform.release_verify_keys', []),
        );
    }

    public function canSign(): bool
    {
        return $this->seed !== null;
    }

    /**
     * The key the phone should verify with, so one release can outlive a rotation.
     */
    public function keyId(): ?string
    {
        if ($this->seed === null) {
            return null;
        }

        return self::keyIdFor($this->publicKey());
    }

    /**
     * Base64 public key for the current seed.
     */
    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey($this->keyPair()));
    }

    /**
     * @return array{signature: string, key_id: string}
     */
    public function sign(string $bytes): array
    {
        if ($this->seed === null) {
            throw new RuntimeException(
                'No bundle signing seed is configured. Set ATUTU_BUNDLE_SIGNING_SEED, or generate one with `php artisan mini-app:keys --seed`.',
            );
        }

        return [
            'signature' => base64_encode(sodium_crypto_sign_detached($bytes, sodium_crypto_sign_secretkey($this->keyPair()))),
            'key_id' => self::keyIdFor($this->publicKey()),
        ];
    }

    /**
     * True only when a configured key both matches `$keyId` and opens `$signature`.
     *
     * Keys are listed by whatever name a deployment finds convenient, so the id is
     * derived from the public half on demand: an operator pins one key in the app and
     * the phone still recognises it.
     */
    public function verify(string $bytes, ?string $signature, ?string $keyId): bool
    {
        if ($signature === null || $signature === '' || $keyId === null || $keyId === '') {
            return false;
        }

        foreach ($this->verifyKeys as $public) {
            $public = trim((string) $public);

            if ($public === '' || self::keyIdFor($public) !== $keyId) {
                continue;
            }

            return $this->opens($bytes, $signature, $public);
        }

        return false;
    }

    /**
     * The key ids a phone pinned to this deployment's verify list would accept.
     *
     * A release signed with a key outside this list installs on no device, which is why
     * the release desk asks the question per row instead of waiting for a member to
     * report an error page.
     *
     * @return list<string>
     */
    public function trustedKeyIds(): array
    {
        $ids = [];

        foreach ($this->verifyKeys as $public) {
            $public = trim((string) $public);

            if ($public !== '') {
                $ids[] = self::keyIdFor($public);
            }
        }

        return array_values(array_unique($ids));
    }

    private function opens(string $bytes, string $signature, string $publicKeyBase64): bool
    {
        $decoded = base64_decode($publicKeyBase64, true);
        $raw = base64_decode($signature, true);

        if ($decoded === false || $raw === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($raw, $bytes, $decoded);
        } catch (\SodiumException) {
            return false;
        }
    }

    /**
     * A seed the operator can paste into `.env`, plus the public key to pin in the app.
     *
     * @return array{seed: string, public_key: string, key_id: string}
     */
    public static function generate(): array
    {
        $seed = random_bytes(self::KEY_BYTES);
        $public = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));

        return [
            'seed' => bin2hex($seed),
            'public_key' => $public,
            'key_id' => self::keyIdFor($public),
        ];
    }

    private function keyPair(): string
    {
        return sodium_crypto_sign_seed_keypair($this->seedBytes());
    }

    private function seedBytes(): string
    {
        $value = (string) $this->seed;
        $bytes = preg_match('/^[0-9a-f]{64}$/i', $value) === 1 ? (string) hex2bin($value) : $value;

        if (strlen($bytes) !== self::KEY_BYTES) {
            throw new RuntimeException('The bundle signing seed must be 32 bytes, as hex or as raw bytes.');
        }

        return $bytes;
    }

    /**
     * Accepts a hex seed or a `@/path/to/file` pointer, so a deployment can keep the
     * secret out of the environment where `phpinfo()` and queue payloads leak it. A
     * relative pointer is resolved against the project root, because a web request runs
     * from `public/` and would otherwise look for the key in the wrong folder entirely.
     */
    private static function readSecret(string $configured): ?string
    {
        $value = trim($configured);

        if ($value === '') {
            return null;
        }

        if (! str_starts_with($value, '@')) {
            return $value;
        }

        $path = substr($value, 1);
        $absolute = preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $path) === 1 ? $path : base_path($path);

        return is_readable($absolute) ? trim((string) file_get_contents($absolute)) : null;
    }

    private static function keyIdFor(string $publicKeyBase64): string
    {
        return substr(hash('sha256', $publicKeyBase64), 0, 12);
    }
}
