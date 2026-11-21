<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ApiDocsTest extends TestCase
{
    public function test_every_versioned_api_route_is_documented(): void
    {
        $spec = (string) file_get_contents(base_path('docs/openapi.yaml'));

        preg_match_all('/^  (\/[^\s:]+):/m', $spec, $matches);

        $documented = array_map(
            fn (string $path) => preg_replace('/\{[^}]+\}/', '{}', $path),
            $matches[1] ?? [],
        );

        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $normalized = preg_replace('/\{[^}]+\}/', '{}', substr($uri, strlen('api/v1')));

            if (! in_array($normalized, $documented, true)) {
                $missing[] = $uri;
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Routes missing from docs/openapi.yaml');
    }

    public function test_every_versioned_api_route_method_is_documented(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));
        $verbs = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head'];
        $documented = [];

        foreach (($spec['paths'] ?? []) as $path => $item) {
            $methods = array_values(array_intersect($verbs, array_map('strtolower', array_keys($item))));
            $documented[preg_replace('/\{[^}]+\}/', '{}', $path)] = $methods;
        }

        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/')) {
                continue;
            }

            $normalized = preg_replace('/\{[^}]+\}/', '{}', substr($uri, strlen('api/v1')));

            foreach ($route->methods() as $method) {
                $method = strtolower($method);

                if ($method === 'head') {
                    continue;
                }

                if (! in_array($method, $documented[$normalized] ?? [], true)) {
                    $missing[] = strtoupper($method).' '.$uri;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), 'Route methods missing from docs/openapi.yaml');
    }

    public function test_spec_advertises_the_current_api_version(): void
    {
        $spec = (string) file_get_contents(base_path('docs/openapi.yaml'));

        $this->assertStringContainsString('version: 1.5.0', $spec);
        $this->assertStringContainsString('/mini-apps:', $spec);
        $this->assertStringContainsString('/nearby:', $spec);
        $this->assertStringContainsString('/vendor/registration:', $spec);
        $this->assertStringContainsString('/vendor/nrc:', $spec);
    }

    public function test_every_operation_has_a_unique_operation_id(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));

        $missing = [];
        $seen = [];
        $duplicates = [];

        foreach (($spec['paths'] ?? []) as $path => $item) {
            foreach ($item as $method => $operation) {
                if (! is_array($operation) || ! isset($operation['responses'])) {
                    continue;
                }

                $operationId = $operation['operationId'] ?? null;

                if ($operationId === null) {
                    $missing[] = strtoupper((string) $method).' '.$path;

                    continue;
                }

                if (isset($seen[$operationId])) {
                    $duplicates[] = $operationId;
                }

                $seen[$operationId] = true;
            }
        }

        $this->assertSame([], $missing, 'Operations missing operationId');
        $this->assertSame([], array_values(array_unique($duplicates)), 'Duplicate operationIds');
    }

    public function test_integration_events_are_documented(): void
    {
        $spec = Yaml::parseFile(base_path('docs/openapi.yaml'));

        $catalogue = $spec['x-integration-events'] ?? [];
        $events = $catalogue['events'] ?? [];

        $this->assertNotEmpty($catalogue['delivery'] ?? null);
        $this->assertArrayHasKey('signature', $catalogue['delivery']);
        $this->assertArrayHasKey('payload', $catalogue);

        foreach ([
            'order.created',
            'wallet.topup',
            'wallet.transfer_received',
            'hire.offer_accepted',
            'marketplace.offer_received',
            'job.application_received',
            'taxi.ride_requested',
            'taxi.ride_completed',
        ] as $event) {
            $this->assertArrayHasKey($event, $events, 'Missing integration event: '.$event);
        }
    }
}
