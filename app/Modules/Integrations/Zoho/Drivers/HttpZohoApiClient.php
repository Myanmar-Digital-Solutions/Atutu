<?php

namespace App\Modules\Integrations\Zoho\Drivers;

use App\Modules\Integrations\Zoho\Contracts\ZohoApiClient;
use App\Modules\Integrations\Zoho\Support\ZohoTokenVault;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HttpZohoApiClient implements ZohoApiClient
{
    /** Zoho issues an hour-long token; replace it before the clock actually runs out. */
    private const REFRESH_MARGIN = 60;

    public function __construct(
        private readonly ZohoTokenVault $tokens,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $accountsBaseUrl,
        private readonly string $apiBaseUrl,
        private readonly string $organizationId,
        private readonly string $fallbackRefreshToken,
        private readonly int $timeout,
    ) {}

    public function driverName(): string
    {
        return 'http';
    }

    public function connect(string $grantCode): array
    {
        $issued = $this->tokenEndpoint([
            'grant_type' => 'authorization_code',
            'code' => $grantCode,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ], 'Zoho refused the grant code');

        $this->tokens->put($issued);

        return [
            'connected' => true,
            'scope' => (string) ($issued['scope'] ?? ''),
            'expires_in' => (int) ($issued['expires_in'] ?? 3600),
            'refresh_token_stored' => (string) ($issued['refresh_token'] ?? '') !== '',
        ];
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('get', $path, $this->scoped($query));
    }

    public function post(string $path, array $payload = [], array $query = []): array
    {
        return $this->send('post', $path, $this->scoped($query), $payload);
    }

    /**
     * @param  array<string, string>  $params
     * @return array<string, mixed>
     */
    private function tokenEndpoint(array $params, string $whenRefused): array
    {
        $this->requireCredentials();

        // Zoho reads the token parameters from the query string and rejects them in a body.
        $response = Http::timeout($this->timeout)
            ->post($this->accountsBaseUrl.'/oauth/v2/token?'.http_build_query($params));

        $issued = $response->json();

        if (! $response->successful() || ! is_array($issued) || ($issued['access_token'] ?? '') === '') {
            throw new RuntimeException($whenRefused.': '.$this->describe($response));
        }

        return $issued;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $query, array $payload = []): array
    {
        $url = rtrim($this->apiBaseUrl, '/').'/'.ltrim($path, '/');

        $response = $this->attempt($method, $url, $query, $payload, $this->accessToken());

        // Zoho keeps only fifteen live access tokens per refresh token and drops the oldest,
        // so a token this side still believes in can be refused. Refresh and try once.
        if ($response->status() === 401) {
            $response = $this->attempt($method, $url, $query, $payload, $this->accessToken(force: true));
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'Zoho '.$method.' '.$path.' failed: '.$this->describe($response)
            );
        }

        $decoded = $response->json();

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $payload
     */
    private function attempt(string $method, string $url, array $query, array $payload, string $token): Response
    {
        $request = Http::timeout($this->timeout)
            ->withHeaders(['Authorization' => 'Zoho-oauthtoken '.$token])
            ->withQueryParameters($query)
            ->acceptJson();

        return $method === 'post' ? $request->post($url, $payload) : $request->get($url);
    }

    private function accessToken(bool $force = false): string
    {
        $stored = $this->tokens->get();
        $token = (string) ($stored['access_token'] ?? '');

        if (! $force && $token !== '' && (int) ($stored['expires_at'] ?? 0) > time() + self::REFRESH_MARGIN) {
            return $token;
        }

        $refresh = (string) (($stored['refresh_token'] ?? '') ?: $this->fallbackRefreshToken);

        if ($refresh === '') {
            throw new RuntimeException($token === ''
                ? 'Atutu has no Zoho token yet. Send the user through Zoho\'s consent screen and hand the grant code to connect().'
                : 'The stored Zoho access token can no longer be refreshed because no refresh token survived. Connect again.');
        }

        $issued = $this->tokenEndpoint([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ], 'Zoho refused to refresh the access token');

        $this->tokens->put($issued);

        return (string) $issued['access_token'];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function scoped(array $query): array
    {
        if ($this->organizationId !== '' && ! isset($query['organization_id'])) {
            $query['organization_id'] = $this->organizationId;
        }

        return $query;
    }

    private function requireCredentials(): void
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new RuntimeException('The Zoho client id and secret are not configured. Register an app at api-console.zoho.com and set ZOHO_CLIENT_ID and ZOHO_CLIENT_SECRET, or set ZOHO_DRIVER=log to build against the integration without an account.');
        }
    }

    private function describe(Response $response): string
    {
        $code = (string) ($response->json('error.code') ?? $response->json('error_code') ?? '');
        $message = (string) ($response->json('error.message') ?? $response->json('error_message') ?? '');
        $detail = trim($code.' '.$message);

        return $detail === '' ? 'HTTP '.$response->status() : $detail;
    }
}
