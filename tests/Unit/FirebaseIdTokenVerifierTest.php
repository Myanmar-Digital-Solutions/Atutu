<?php

namespace Tests\Unit;

use App\Modules\Auth\Services\FirebaseIdTokenVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FirebaseIdTokenVerifierTest extends TestCase
{
    private const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    // Throwaway test-only key; never used outside this suite.
    private const TEST_KEY_PEM = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC3UJRZpUKf80XM
itoR5LZCE+7L1P2vgqyBNG4/Z03cDAebQfpjjHMUsJmI38dGz+hs37jo89Gn0VDY
PjnWE7CGXbXDwXocPPjo9I2gczeQ+xNAlfgdRBd2XrPy5r3j1khj5Oy9zt/4UIhj
RYLL/hJ+bjY6qgWQMfxgYtcaxiA1Bv7h47aDjVVPLoWF+M+5wZRCbtlAukS4y3ag
saq1Kz7tePE7qCu0IB1nVqWpzomXpBPR8mBF+GKCIV+ud7Y8fAW2I6djApxdtjAf
C7UViYM9H/7E1acavaqK4lzbc6zoqg+0vL7E263Af0p8rNKpbBQoEo//pCYdI7L3
ljLzqElrAgMBAAECggEARzE4LAiOc2gbN3DFeCWG0urC1s6FJ2BsdlFSb7VC+66A
Vb+t6nNlTie3uPyPe+TKs12/hlkKl04nQ5QHCijjaYuDR98f+U+Eq5QuXJ3iep/H
vlF/5n3HTuVApZkPLijOPF1vw9dQDDPahBM+1NJ7hDZxQR8+wd1n0lcQiwlfALhp
WFnXLmTNEG6bCf+U/CS0mRc9Wr2l/7tr3Tn2Vuf9vgw9YkdBFPwKyBdMlN/oGwBx
wRDivhAeSh5jkLfMsNtBHXXCB3T7G1Pi+i2FS9ZwZPR/W7xte//5SVPSbCVCLNBf
dvuxRGUTD/9HMy6+Db7Kbh1piBgMH4Mh0pzJ0yjNQQKBgQDz+Bo9KnHeusA1jMxA
Nes2Y5BMkPWHPsMSNHNemtt/vh0DBoqkyEi8IbGbbDJttgG2tHDBkdpgT6WeEeER
JwrZ/yyJJP4JlxpP7SFwrnU0jdJoiJLSWjB294XBTTsSEM1G6LhLfUT8Sbcl8xW/
UzowREI+es/P8JcaOuxvffhpAwKBgQDAWsSw6CywLjQFS6otT1tojexI1aMtwIGJ
Y9tKCsxrzXQJGQbNU23P3r+/aAKSTADxZbzN05cvhE9IR3Zx0iIsogP1HMFmPDgJ
FzxjIG79QpXsAkm9IZ4/RS29OwX4CpHy7UxX66yBNt5wjWSH7QS1DM/1u7DZasvo
yEObyniNeQKBgHfFf6wzoD+GU0J24vdLATRsYLUWHVPOPho74b+6KrRl8vw/Q+Vt
5jdmGzmAPqmZxvGZWBnPrvPFZjtZ77JqBmvLWGPj40t2ARboBZi6LRQl4/wpwFrA
qDZfgizJ64wM75o2OfPlhe6Nifp5gl2xUEnN2O+vf0JIjQX1k4mQwFldAoGBAJa9
y0yT9olu++d2f3uYqBrMtfHyMjnlld40eiKRSdfln1yN103LZtAzUPNQMEuz8j07
LHXkrqNXPcZ38nOKaKuvoAhTq6BR6tv88J8CSNiCePkGZgEouln8/bZA7hGPPwcw
Pdbc40gz1qg/thvre/fifYqmtxX7YqcfYhRR3J2JAoGAdNvw5cICfv8l3fRATfg7
kE1qlwtNoUE+HrfyRM9VV9ef50WSF01kYF5yCVEz4JUtWkNlIY+QR3GGKVMfeqWn
3nJrYKaIPnAlyVzdChEWSce2hU/w2HZBcs+tRSxZTRenlqAvulPrl0/y/A2XdfSB
sEc1IF38VMwEdNJhNfng3zg=
-----END PRIVATE KEY-----
PEM;

    private \OpenSSLAsymmetricKey $privateKey;

    private array $jwk;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.firebase.project_id' => 'atutu-test']);
        Cache::forget('firebase:securetoken:jwks');

        $this->privateKey = openssl_pkey_get_private(self::TEST_KEY_PEM);
        $details = openssl_pkey_get_details($this->privateKey);

        $this->jwk = [
            'kty' => 'RSA',
            'kid' => 'test-key-1',
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => self::base64Url($details['rsa']['n']),
            'e' => self::base64Url($details['rsa']['e']),
        ];

        Http::fake([self::JWKS_URL => Http::response(['keys' => [$this->jwk]])]);
    }

    public function test_valid_phone_token_returns_claims(): void
    {
        $claims = $this->claims();

        $verified = (new FirebaseIdTokenVerifier)->verify($this->sign($claims));

        $this->assertSame('+959100000001', $verified['phone_number']);
        $this->assertSame('atutu-test', $verified['aud']);
    }

    public function test_token_for_another_project_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($this->claims(['aud' => 'other-project'])));
    }

    public function test_expired_token_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($this->claims(['exp' => time() - 60])));
    }

    public function test_tampered_payload_is_rejected(): void
    {
        $token = $this->sign($this->claims());
        [$header, , $signature] = explode('.', $token);
        $forged = self::base64Url(json_encode($this->claims(['phone_number' => '+959999999999'])));

        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($header.'.'.$forged.'.'.$signature);
    }

    public function test_non_phone_provider_token_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($this->claims([
            'firebase' => ['sign_in_provider' => 'anonymous'],
        ])));
    }

    public function test_token_without_phone_number_is_rejected(): void
    {
        $claims = $this->claims();
        unset($claims['phone_number']);

        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($claims));
    }

    public function test_unknown_signing_key_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($this->claims(), 'unknown-kid'));
    }

    public function test_missing_project_configuration_is_rejected(): void
    {
        config(['services.firebase.project_id' => '']);

        $this->expectException(ValidationException::class);

        (new FirebaseIdTokenVerifier)->verify($this->sign($this->claims()));
    }

    private function claims(array $overrides = []): array
    {
        $now = time();

        return array_merge([
            'iss' => 'https://securetoken.google.com/atutu-test',
            'aud' => 'atutu-test',
            'sub' => 'firebase-uid-1',
            'iat' => $now - 10,
            'exp' => $now + 3600,
            'phone_number' => '+959100000001',
            'firebase' => ['sign_in_provider' => 'phone'],
        ], $overrides);
    }

    private function sign(array $claims, string $kid = 'test-key-1'): string
    {
        $header = self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]));
        $payload = self::base64Url(json_encode($claims));

        openssl_sign($header.'.'.$payload, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $header.'.'.$payload.'.'.self::base64Url($signature);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}