<?php

namespace App\Modules\Auth\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Verifies Firebase Authentication ID tokens (RS256) against Google's public
 * securetoken JWKS. Only phone-provider tokens for the configured project are
 * accepted; no service-account credentials are required.
 */
class FirebaseIdTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private const CACHE_KEY = 'firebase:securetoken:jwks';

    /**
     * @return array<string, mixed> Verified token claims.
     */
    public function verify(string $idToken): array
    {
        $projectId = trim((string) config('services.firebase.project_id', ''));

        if ($projectId === '') {
            $this->reject('Firebase phone authentication is not configured.');
        }

        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            $this->reject('Invalid Firebase token.');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header = json_decode(self::base64UrlDecode($headerB64), true);
        $claims = json_decode(self::base64UrlDecode($payloadB64), true);
        $signature = self::base64UrlDecode($signatureB64);

        if (! is_array($header) || ! is_array($claims) || $signature === '') {
            $this->reject('Invalid Firebase token.');
        }

        if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            $this->reject('Invalid Firebase token.');
        }

        $now = time();

        if (($claims['aud'] ?? '') !== $projectId
            || ($claims['iss'] ?? '') !== 'https://securetoken.google.com/'.$projectId) {
            $this->reject('Firebase token was issued for a different project.');
        }

        if (! isset($claims['exp']) || (int) $claims['exp'] <= $now) {
            $this->reject('Firebase token has expired. Request a new code.');
        }

        if (! isset($claims['iat']) || (int) $claims['iat'] > $now + 60) {
            $this->reject('Invalid Firebase token.');
        }

        if (empty($claims['sub']) || ! is_string($claims['sub'])) {
            $this->reject('Invalid Firebase token.');
        }

        if (($claims['firebase']['sign_in_provider'] ?? '') !== 'phone') {
            $this->reject('Firebase token was not issued by phone verification.');
        }

        if (empty($claims['phone_number']) || ! is_string($claims['phone_number'])) {
            $this->reject('Firebase token is missing a verified phone number.');
        }

        $key = $this->signingKey((string) $header['kid']);

        $valid = openssl_verify(
            $headerB64.'.'.$payloadB64,
            $signature,
            $key,
            OPENSSL_ALGO_SHA256,
        );

        if ($valid !== 1) {
            $this->reject('Firebase token signature is invalid.');
        }

        return $claims;
    }

    /**
     * @return \OpenSSLAsymmetricKey
     */
    private function signingKey(string $kid)
    {
        $keys = $this->jwks();

        if (! isset($keys[$kid])) {
            // Google rotates signing keys; refresh once before giving up.
            Cache::forget(self::CACHE_KEY);
            $keys = $this->jwks();
        }

        if (! isset($keys[$kid])) {
            $this->reject('Firebase token was signed with an unknown key.');
        }

        $jwk = $keys[$kid];
        $modulus = self::base64UrlDecode((string) ($jwk['n'] ?? ''));
        $exponent = self::base64UrlDecode((string) ($jwk['e'] ?? ''));

        if ($modulus === '' || $exponent === '') {
            $this->reject('Firebase signing key is malformed.');
        }

        // Wrap the raw RSAPublicKey in a SubjectPublicKeyInfo structure,
        // which is what the "PUBLIC KEY" PEM format expects.
        $rsaPublicKey = self::derSequence(self::derInteger($modulus).self::derInteger($exponent));
        $algorithm = self::derSequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $bitString = "\x03".self::derLength(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $der = self::derSequence($algorithm.$bitString);
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END PUBLIC KEY-----\n";

        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            $this->reject('Firebase signing key is malformed.');
        }

        return $key;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function jwks(): array
    {
        $keys = Cache::remember(self::CACHE_KEY, now()->addHours(6), function () {
            $response = Http::timeout(10)->get(self::JWKS_URL);

            $response->throw();

            return $response->json('keys') ?? [];
        });

        $indexed = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            if (isset($key['kid'])) {
                $indexed[$key['kid']] = $key;
            }
        }

        return $indexed;
    }

    private static function base64UrlDecode(string $value): string
    {
        return base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true) ?: '';
    }

    private static function derInteger(string $bytes): string
    {
        if (ord($bytes[0]) > 0x7F) {
            $bytes = "\x00".$bytes;
        }

        return "\x02".self::derLength(strlen($bytes)).$bytes;
    }

    private static function derSequence(string $bytes): string
    {
        return "\x30".self::derLength(strlen($bytes)).$bytes;
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['id_token' => [$message]]);
    }
}