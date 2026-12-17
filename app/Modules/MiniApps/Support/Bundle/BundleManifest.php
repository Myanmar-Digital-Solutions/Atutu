<?php

namespace App\Modules\MiniApps\Support\Bundle;

/**
 * The `atutu.json` that sits at the root of every downloadable bundle.
 *
 * A bundle carries its own copy of the truth because it is versioned independently of
 * the server: the phone validates the artifact against this document before it renders
 * anything, so a manifest row that drifted from the bytes cannot put the wrong screens
 * on screen.
 */
final class BundleManifest
{
    public const FILENAME = 'atutu.json';

    public const SCHEMA = 1;

    private function __construct(
        public readonly int $schema,
        public readonly string $slug,
        public readonly string $version,
        public readonly string $tier,
        public readonly string $entry,
        public readonly array $name,
        public readonly array $description,
        public readonly ?string $icon,
        public readonly ?string $color,
        public readonly ?string $minHostVersion,
        /** @var list<string> */
        public readonly array $capabilities,
        /** @var list<array<string, mixed>> */
        public readonly array $links,
        public readonly array $extra,
    ) {}

    /**
     * @param  array<string, mixed>  $json
     */
    public static function fromArray(array $json): self
    {
        $links = [];

        foreach ((array) ($json['links'] ?? []) as $link) {
            if (is_array($link) && isset($link['key'], $link['screen'])) {
                $links[] = [
                    'key' => (string) $link['key'],
                    'screen' => (string) $link['screen'],
                    'params' => array_values(array_filter(
                        (array) ($link['params'] ?? []),
                        static fn ($value): bool => is_string($value) && $value !== '',
                    )),
                    'label' => isset($link['label']) ? (string) $link['label'] : null,
                    // An SDUI module is one JSON file per screen, so a link names
                    // the page it opens rather than only the screen inside it.
                    'spec' => self::nullableText($link['spec'] ?? null),
                ];
            }
        }

        return new self(
            schema: (int) ($json['schema'] ?? self::SCHEMA),
            slug: self::text($json['slug'] ?? null),
            version: self::text($json['version'] ?? null),
            tier: BundleTier::normalize(self::text($json['tier'] ?? null)),
            entry: self::text($json['entry'] ?? null),
            name: self::localized($json['name'] ?? null),
            description: self::localized($json['description'] ?? null),
            icon: self::nullableText($json['icon'] ?? null),
            color: self::nullableText($json['color'] ?? null),
            minHostVersion: self::nullableText($json['min_host_version'] ?? null),
            capabilities: array_values(array_unique(array_filter(
                (array) ($json['capabilities'] ?? []),
                static fn ($value): bool => is_string($value) && $value !== '',
            ))),
            links: $links,
            extra: array_diff_key($json, array_flip([
                'schema', 'slug', 'version', 'tier', 'entry', 'name', 'description',
                'icon', 'color', 'min_host_version', 'capabilities', 'links',
            ])),
        );
    }

    /**
     * Why this bundle may not be published, phrased for a developer at a terminal.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];

        if ($this->schema > self::SCHEMA) {
            $problems[] = "Bundle schema {$this->schema} is newer than this server understands (".self::SCHEMA.').';
        }

        if (! preg_match('/^[a-z][a-z0-9-]{1,30}$/', $this->slug)) {
            $problems[] = 'Bundle slug ['.$this->slug.'] must be lowercase kebab-case.';
        }

        if (! BundleVersion::isValid($this->version)) {
            $problems[] = "Bundle version [{$this->version}] must look like 1.2 or 1.2.0.";
        }

        if (! BundleTier::isRemote($this->tier)) {
            $problems[] = "Bundle tier [{$this->tier}] is not a downloadable one; a bundle must be web or sdui.";
        }

        if ($this->entry === '' || ! self::isRelativePath($this->entry)) {
            $problems[] = "Bundle entry [{$this->entry}] must be a relative path inside the bundle.";
        }

        $expected = $this->tier === BundleTier::WEB ? 'html' : 'json';

        if ($this->entry !== '' && strtolower(pathinfo($this->entry, PATHINFO_EXTENSION)) !== $expected) {
            $problems[] = "A {$this->tier} bundle must enter on a .{$expected} file, not [{$this->entry}].";
        }

        if ($this->name === []) {
            $problems[] = 'Bundle needs a display name.';
        }

        foreach ($this->capabilities as $capability) {
            if (! preg_match('/^[a-z][a-z0-9-]*\.[a-z][a-z0-9_.]*$/', $capability)) {
                $problems[] = "Bundle capability [{$capability}] must be namespaced, e.g. wallet.charge.";
            }
        }

        if (count($this->capabilities) !== count(array_unique($this->capabilities))) {
            $problems[] = 'Bundle declares the same capability twice.';
        }

        if ($this->minHostVersion !== null && ! BundleVersion::isValid($this->minHostVersion)) {
            $problems[] = "Bundle min_host_version [{$this->minHostVersion}] is not a version.";
        }

        $keys = array_column($this->links, 'key');

        if (count($keys) !== count(array_unique($keys))) {
            $problems[] = 'Bundle links repeat a key, so the launcher cannot resolve them.';
        }

        // The endpoint serves a link's spec file out of the zip, so a link is the
        // only allow-list there: it has to be a bundle-relative path or it is a
        // way to read something the publisher never meant to ship.
        foreach ($this->links as $link) {
            $spec = $link['spec'] ?? null;

            if (is_string($spec) && $spec !== '' && ! self::isRelativePath($spec)) {
                $key = $link['key'] ?? '?';
                $problems[] = "Bundle link [{$key}] spec [{$spec}] must be a relative path inside the bundle.";
            }
        }

        return $problems;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'schema' => $this->schema,
            'slug' => $this->slug,
            'version' => $this->version,
            'tier' => $this->tier,
            'entry' => $this->entry,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $this->color,
            'min_host_version' => $this->minHostVersion,
            'capabilities' => $this->capabilities,
            'links' => $this->links,
        ] + $this->extra, static fn ($value): bool => $value !== null && $value !== []);
    }

    /**
     * A path a phone may be handed: relative, no traversal, no scheme.
     */
    public static function isRelativePath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        return $normalized !== ''
            && ! str_starts_with($normalized, '/')
            && ! preg_match('#^[a-zA-Z]:#', $normalized)
            && ! str_contains($normalized, '://')
            && ! in_array('..', explode('/', $normalized), true);
    }

    /**
     * @return array<string, string>
     */
    private static function localized(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            return ['en' => $value];
        }

        if (! is_array($value)) {
            return [];
        }

        return array_filter(
            array_combine(
                array_map(static fn ($key): string => strtolower((string) $key), array_keys($value)),
                array_map(static fn ($item): string => self::text($item), array_values($value)),
            ),
            static fn (string $text): bool => $text !== '',
        );
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function nullableText(mixed $value): ?string
    {
        return self::text($value) === '' ? null : self::text($value);
    }
}
