<?php

namespace App\Modules\Shared\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Every screen the admin console owns, described once for the palette and the breadcrumb.
 *
 * The sidebar cannot list 285 screens, so it lists 73 sections and each module's
 * sub-screens hang off them. Both the search index and the crumb trail are derived
 * from that same list instead of a second hand-written one, so a screen added to a
 * module becomes searchable and breadcrumb-able by existing, not by remembering to
 * tell a second place about it.
 */
final class AdminScreens
{
    /** The console's own doors: not screens, and never offered as one. */
    private const AUTH_ROUTES = [
        'admin.login',
        'admin.password.request',
    ];

    /** The bell dropdown asks for JSON; the palette would only send an admin to raw text. */
    private const DATA_ROUTES = [
        'admin.notifications.inbox',
    ];

    /**
     * The screens a search should be able to find.
     *
     * @param  array<string, list<array{route: string, label: string, pattern: string|list<string>}>>  $navGroups
     * @return list<array{group: string, label: string, href: string}>
     */
    public static function index(array $navGroups): array
    {
        $owners = [];
        $order = [];

        foreach ($navGroups as $section => $links) {
            foreach ($links as $link) {
                $owners[$link['route']] = [
                    'section' => $section,
                    'label' => $link['label'],
                    'pattern' => (array) $link['pattern'],
                    'sub' => [],
                ];
                $order[] = $link['route'];
            }
        }

        $orphans = [];

        foreach (self::reachable() as $name) {
            $owner = self::claim($name, $owners);

            if ($owner === null) {
                $orphans[] = $name;

                continue;
            }

            if ($owner === $name) {
                continue;
            }

            $owners[$owner]['sub'][] = [
                'label' => $owners[$owner]['label'].' · '.self::tail($name, $owner),
                'href' => self::path($name),
            ];
        }

        $index = [];

        foreach ($order as $route) {
            $entry = $owners[$route];
            $sub = collect($entry['sub'])->unique('href')->sortBy('label')->values()->all();

            $index[] = [
                'group' => $entry['section'],
                'label' => $entry['label'],
                'href' => self::path($route),
            ];

            foreach ($sub as $screen) {
                $index[] = [
                    'group' => $entry['section'],
                    'label' => $screen['label'],
                    'href' => $screen['href'],
                ];
            }
        }

        // A screen no sidebar section claimed is still a screen someone can reach,
        // so it lands at the end of the index rather than vanishing from it.
        foreach ($orphans as $name) {
            $index[] = [
                'group' => 'Console',
                'label' => Str::headline(Str::after($name, 'admin.')),
                'href' => self::path($name),
            ];
        }

        return $index;
    }

    /**
     * Where the screen being rendered sits: section, owning entry, and the sub-screen
     * when the current route is one of its own indexed screens.
     *
     * @param  array<string, list<array{route: string, label: string, pattern: string|list<string>}>>  $navGroups
     * @return list<string>
     */
    public static function crumbs(array $navGroups): array
    {
        $current = Route::currentRouteName();

        if ($current === null || ! str_starts_with($current, 'admin.')) {
            return [];
        }

        $owners = [];

        foreach ($navGroups as $section => $links) {
            foreach ($links as $link) {
                $owners[$link['route']] = [
                    'section' => $section,
                    'label' => $link['label'],
                    'pattern' => (array) $link['pattern'],
                ];
            }
        }

        $owner = self::claim($current, $owners);

        if ($owner === null) {
            return [];
        }

        $crumbs = [$owners[$owner]['section'], $owners[$owner]['label']];

        if ($owner !== $current && in_array($current, self::reachable(), true)) {
            $crumbs[] = self::tail($current, $owner);
        }

        return $crumbs;
    }

    /**
     * Route names this console serves as a screen: admin-gated, GET, needing no
     * parameter, returning a page rather than a file or a payload.
     *
     * @return list<string>
     */
    private static function reachable(): array
    {
        static $names = null;

        if ($names !== null) {
            return $names;
        }

        $names = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();

            if ($name === null
                || ! str_starts_with($name, 'admin.')
                || str_contains($route->uri(), '{')
                || in_array($name, array_merge(self::AUTH_ROUTES, self::DATA_ROUTES), true)
                || str_contains($route->uri(), '/export')
                || str_ends_with($name, '.export')
                || ! in_array('GET', $route->methods(), true)
                || ! in_array('admin', $route->gatherMiddleware(), true)) {
                continue;
            }

            if (self::answersJson($route)) {
                continue;
            }

            $names[] = $name;
        }

        return $names;
    }

    private static function answersJson($route): bool
    {
        $action = $route->getAction('uses');

        if (! is_string($action) || ! str_contains($action, '@')) {
            return false;
        }

        [$class, $method] = explode('@', $action, 2);

        if (! class_exists($class) || ! method_exists($class, $method)) {
            return false;
        }

        return str_contains((string) (new \ReflectionMethod($class, $method))->getReturnType(), 'Json');
    }

    /**
     * Which sidebar entry a screen belongs to. More than one pattern can match a
     * name, so the entry that reaches deepest into it wins.
     *
     * @param  array<string, array{pattern: list<string>}>  $owners
     */
    private static function claim(string $name, array $owners): ?string
    {
        $best = null;
        $bestDepth = -1;
        $nameSegments = explode('.', $name);

        foreach ($owners as $route => $owner) {
            $matched = false;

            foreach ($owner['pattern'] as $pattern) {
                if (Str::is($pattern, $name)) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                continue;
            }

            $depth = 0;

            foreach (explode('.', $route) as $index => $segment) {
                if (($nameSegments[$index] ?? null) === $segment) {
                    $depth++;
                } else {
                    break;
                }
            }

            if ($depth > $bestDepth) {
                $best = $route;
                $bestDepth = $depth;
            }
        }

        return $best;
    }

    /**
     * What to call a screen inside its own entry: "Settings", not "admin.users.settings".
     */
    private static function tail(string $name, string $owner): string
    {
        $root = str_ends_with($owner, '.index') ? Str::beforeLast($owner, '.index') : $owner;

        if (! str_starts_with($name, $root.'.')) {
            return Str::headline(Str::after($name, 'admin.'));
        }

        $tail = Str::after($name, $root.'.');
        $tail = str_replace(['.index', '.', '-'], [' ', ' ', ' '], $tail);
        $tail = trim($tail);

        return $tail === '' ? Str::headline(Str::after($name, 'admin.')) : Str::headline($tail);
    }

    private static function path(string $name): string
    {
        return parse_url((string) route($name), PHP_URL_PATH) ?: '';
    }
}
