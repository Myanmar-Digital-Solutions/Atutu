<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicHttpCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalogues_send_cache_validators(): void
    {
        $response = $this->getJson('/api/v1/currencies')->assertOk();

        $etag = $response->headers->get('ETag');
        $this->assertNotNull($etag);
        $this->assertStringStartsWith('"', $etag);

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=600', $cacheControl);
        $this->assertStringContainsString('stale-while-revalidate', $cacheControl);

        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
        $this->assertStringContainsString('Authorization', (string) $response->headers->get('Vary'));

        $response->assertHeader('X-RateLimit-Limit', '240');
    }

    public function test_a_matching_etag_yields_not_modified(): void
    {
        $etag = $this->getJson('/api/v1/currencies')->headers->get('ETag');

        $this->getJson('/api/v1/currencies', ['If-None-Match' => $etag])
            ->assertStatus(304)
            ->assertHeader('ETag', $etag);
    }

    public function test_a_stale_etag_returns_a_fresh_body(): void
    {
        $this->getJson('/api/v1/currencies', ['If-None-Match' => '"stale-value"'])
            ->assertOk()
            ->assertJsonStructure(['success', 'data']);
    }

    public function test_legacy_api_is_marked_deprecated_but_v1_is_not(): void
    {
        $legacy = $this->getJson('/api/currencies')->assertOk();

        $legacy->assertHeader('Deprecation', 'true');
        $this->assertNotNull($legacy->headers->get('Sunset'));
        $this->assertStringContainsString('successor-version', (string) $legacy->headers->get('Link'));
        $this->assertStringContainsString('/api/v1', (string) $legacy->headers->get('Warning'));
        $this->assertNotNull($legacy->headers->get('ETag'));

        $versioned = $this->getJson('/api/v1/currencies')->assertOk();

        $this->assertNull($versioned->headers->get('Deprecation'));
        $this->assertNull($versioned->headers->get('Sunset'));
    }

    public function test_vary_follows_renamed_market_headers(): void
    {
        config([
            'markets.header_country' => 'X-Market-Country',
            'markets.header_city' => 'X-Market-City',
        ]);

        $vary = (string) $this->getJson('/api/v1/currencies')->assertOk()->headers->get('Vary');

        $this->assertStringContainsString('X-Market-Country', $vary);
        $this->assertStringContainsString('X-Market-City', $vary);
        $this->assertStringNotContainsString('X-Atutu-Country', $vary);
    }

    public function test_health_endpoint_is_never_cached(): void
    {
        $response = $this->getJson('/api/health');

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertNull($response->headers->get('ETag'));
    }

    public function test_authenticated_api_responses_are_not_publicly_cached(): void
    {
        $response = $this->getJson('/api/v1/notifications');

        $this->assertSame(401, $response->status());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
