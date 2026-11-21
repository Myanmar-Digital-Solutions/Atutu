<?php

namespace App\Modules\MiniApps\Platform;

use Illuminate\Support\Facades\Cache;

/**
 * Finds the platform classes a module publishes and caches the class names.
 *
 * Manifests live in `Support/Manifests`, everything a module offers the platform
 * (capability handlers, related providers, event subscribers, search backends)
 * lives in `Platform`. Presence on disk is the only registration step.
 */
class ClassLocator
{
    public function __construct(private readonly int $ttl = 3600) {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return list<class-string<T>>
     */
    public function implementing(string $contract, string $pattern): array
    {
        $classes = [];

        foreach ($this->classes($pattern) as $class) {
            if (is_a($class, $contract, true)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @return list<string>
     */
    public function classes(string $pattern): array
    {
        $paths = glob(base_path($pattern)) ?: [];
        sort($paths);

        return Cache::remember($this->key($pattern, $paths), $this->ttl, function () use ($paths): array {
            // glob() echoes the pattern's separators while base_path() uses the native
            // ones, so both sides are flattened before the app root is stripped.
            $root = $this->slashes(base_path('app')).'/';
            $classes = [];

            foreach ($paths as $path) {
                $path = $this->slashes($path);
                $relative = str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
                $class = 'App\\'.str_replace('/', '\\', substr($relative, 0, -4));

                if (class_exists($class)) {
                    $classes[] = $class;
                }
            }

            sort($classes);

            return $classes;
        });
    }

    private function slashes(string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }

    /**
     * The file set is part of the key, so adding, removing or editing a module
     * class takes effect on the next request instead of waiting out a cache.
     *
     * @param  list<string>  $paths
     */
    private function key(string $pattern, array $paths): string
    {
        $fingerprint = [];

        foreach ($paths as $path) {
            $fingerprint[] = basename($path).'@'.(string) (@filemtime($path) ?: 0);
        }

        return 'atutu:platform:classes:'.md5($pattern).':'.md5(implode('|', $fingerprint));
    }
}
