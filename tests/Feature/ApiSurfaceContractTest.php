<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiSurfaceContractTest extends TestCase
{
    /**
     * @return array<string, list<string>>
     */
    private function surface(string $prefix): array
    {
        $routes = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, $prefix.'/')) {
                continue;
            }

            if ($prefix === 'api' && str_starts_with($uri, 'api/v1')) {
                continue;
            }

            $path = preg_replace('/\{[^}]+\}/', '{}', substr($uri, strlen($prefix)));
            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            sort($methods);

            $routes[$path] = $methods;
        }

        return $routes;
    }

    public function test_legacy_and_versioned_surfaces_expose_the_same_routes(): void
    {
        $v1 = $this->surface('api/v1');
        $legacy = $this->surface('api');

        $v1Paths = array_keys($v1);
        $legacyPaths = array_keys($legacy);
        sort($v1Paths);
        sort($legacyPaths);

        $this->assertSame(
            $v1Paths,
            $legacyPaths,
            'The legacy and versioned API surfaces expose different paths.',
        );

        foreach ($v1 as $path => $methods) {
            $this->assertSame(
                $methods,
                $legacy[$path],
                "The legacy and versioned surfaces expose different methods for {$path}.",
            );
        }
    }

    public function test_pwa_calls_only_use_registered_legacy_routes(): void
    {
        $app = (string) file_get_contents(public_path('web/app.js'));

        preg_match_all('/\bapi\(\s*([`\'"])(.+?)\1/s', $app, $matches);

        $legacy = array_keys($this->surface('api'));
        $missing = [];

        foreach ($matches[2] as $path) {
            $path = $this->normalizeTemplate($path);

            if (! str_starts_with($path, '/')) {
                continue;
            }

            if (! $this->matchesAnyRoute($path, $legacy)) {
                $missing[$path] = true;
            }
        }

        $this->assertSame([], array_keys($missing), 'PWA calls routes that are not registered on /api.');
    }

    private function normalizeTemplate(string $path): string
    {
        $normalized = '';
        $length = strlen($path);

        for ($i = 0; $i < $length; $i++) {
            if ($path[$i] !== '$' || ($path[$i + 1] ?? '') !== '{') {
                $normalized .= $path[$i];

                continue;
            }

            $depth = 1;
            $end = $i + 2;

            while ($end < $length && $depth > 0) {
                if ($path[$end] === '{') {
                    $depth++;
                } elseif ($path[$end] === '}') {
                    $depth--;
                }

                $end++;
            }

            $expression = substr($path, $i + 2, $end - $i - 3);

            // Template expressions that build a query string are not path segments.
            $normalized .= str_contains($expression, '?') ? '' : '{}';
            $i = $end - 1;
        }

        return preg_replace('/[?#].*$/', '', $normalized);
    }

    /**
     * @param  list<string>  $routes
     */
    private function matchesAnyRoute(string $path, array $routes): bool
    {
        $segments = explode('/', trim($path, '/'));

        foreach ($routes as $route) {
            $candidate = explode('/', trim($route, '/'));

            if (count($segments) !== count($candidate)) {
                continue;
            }

            $matches = true;

            foreach ($segments as $index => $segment) {
                if ($segment === '{}' || $candidate[$index] === '{}') {
                    continue;
                }

                if ($segment !== $candidate[$index]) {
                    $matches = false;

                    break;
                }
            }

            if ($matches) {
                return true;
            }
        }

        return false;
    }
}
