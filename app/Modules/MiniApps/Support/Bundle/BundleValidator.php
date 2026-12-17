<?php

namespace App\Modules\MiniApps\Support\Bundle;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads a bundle directory and answers whether it is safe to hand to a phone.
 *
 * Two separate mistakes are being guarded against. A path that escapes its folder
 * becomes arbitrary file writes once the phone unpacks it, and a bundle that reaches
 * for code the WebView was never meant to load turns a mini app into a remote code
 * channel. Nothing here trusts the author of the bundle.
 */
final class BundleValidator
{
    /**
     * Only content a WebView renders. A bundle cannot carry a binary the host would
     * have to load, which is the whole reason this tier is allowed at all.
     *
     * @var list<string>
     */
    private const ALLOWED = [
        'html', 'htm', 'css', 'js', 'mjs', 'json', 'map', 'txt',
        'svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif', 'ico',
        'woff', 'woff2', 'ttf', 'otf',
        'mp3', 'm4a', 'wav', 'ogg', 'opus', 'mp4', 'webm',
    ];

    /** @var list<string> */
    private const BLOCKED = [
        'php', 'php3', 'php4', 'php5', 'phtml', 'phar', 'pl', 'py', 'rb', 'sh', 'bash',
        'bat', 'cmd', 'com', 'exe', 'dll', 'so', 'dylib', 'class', 'jar', 'apk', 'aab',
        'dill', 'kernel', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'tar',
    ];

    /**
     * @return array{problems: list<string>, warnings: list<string>, files: list<array{path: string, bytes: int}>, manifest: ?BundleManifest, bytes: int}
     */
    public function validate(string $directory): array
    {
        $problems = [];
        $warnings = [];
        $files = [];
        $bytes = 0;
        $manifest = null;

        $root = rtrim(str_replace('\\', '/', $directory), '/');

        if (! is_dir($root)) {
            return [
                'problems' => ["Bundle source [{$root}] is not a directory."],
                'warnings' => [],
                'files' => [],
                'manifest' => null,
                'bytes' => 0,
            ];
        }

        foreach ($this->walk($root) as $file) {
            $relative = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($root)), '/');

            if ($relative === BundleManifest::FILENAME) {
                $decoded = json_decode((string) file_get_contents($file->getPathname()), true);

                if (! is_array($decoded)) {
                    $problems[] = BundleManifest::FILENAME.' is not valid JSON.';
                    $manifest = null;

                    continue;
                }

                $manifest = BundleManifest::fromArray($decoded);
                $problems = array_merge($problems, $manifest->problems());
            } elseif (pathinfo($relative, PATHINFO_BASENAME) === BundleManifest::FILENAME) {
                $problems[] = "Bundle manifest must sit at the root, found again in [{$relative}].";
            }

            $extension = strtolower($file->getExtension());

            if (in_array($extension, self::BLOCKED, true)) {
                $problems[] = "Bundle may not carry a .{$extension} file: [{$relative}].";

                continue;
            }

            if (! in_array($extension, self::ALLOWED, true)) {
                $problems[] = "Bundle file [{$relative}] has an extension the phone will not load.";

                continue;
            }

            $size = $file->getSize();

            if ($size > (int) config('atutu.platform.bundle_max_file_bytes', 2_000_000)) {
                $problems[] = "Bundle file [{$relative}] is larger than the per-file limit.";
            }

            if (in_array($extension, ['html', 'htm'], true)) {
                $warnings = array_merge($warnings, $this->remoteAssetWarnings($relative, (string) file_get_contents($file->getPathname())));
            }

            $files[] = ['path' => $relative, 'bytes' => $size];
            $bytes += $size;
        }

        if ($manifest === null) {
            $problems[] = 'A bundle needs a '.BundleManifest::FILENAME.' at its root.';

            return compact('problems', 'warnings', 'files', 'manifest') + ['bytes' => $bytes];
        }

        if ($manifest->entry !== '' && ! in_array($manifest->entry, array_column($files, 'path'), true)) {
            $problems[] = "Bundle entry [{$manifest->entry}] is not in the bundle.";
        }

        // A link is what `GET /mini-apps/{app}/ui?link=` is allowed to serve, so a
        // link pointing at a page that was never packed would be a 500 on the phone
        // rather than a publish-time mistake.
        $paths = array_column($files, 'path');

        foreach ($manifest->links as $link) {
            $spec = $link['spec'] ?? null;

            if (is_string($spec) && $spec !== '' && ! in_array($spec, $paths, true)) {
                $key = $link['key'] ?? '?';
                $problems[] = "Bundle link [{$key}] serves [{$spec}], which is not in the bundle.";
            }
        }

        $max = (int) config('atutu.platform.bundle_max_bytes', 8_000_000);

        if ($bytes > $max) {
            $problems[] = 'This bundle is '.self::human($bytes).' packed, over the '.self::human($max).' limit.';
        }

        $maxFiles = (int) config('atutu.platform.bundle_max_files', 400);

        if (count($files) > $maxFiles) {
            $problems[] = count($files)." files is over the {$maxFiles} file limit; bundle assets together.";
        }

        return compact('problems', 'warnings', 'files', 'manifest') + ['bytes' => $bytes];
    }

    /**
     * The declared edges a bundle may use, cross-checked against its manifest.
     *
     * @param  list<string>  $granted
     * @return list<string>
     */
    public static function capabilityProblems(BundleManifest $manifest, array $granted): array
    {
        $problems = [];

        foreach ($manifest->capabilities as $capability) {
            if (! in_array($capability, $granted, true)) {
                $problems[] = "Bundle asks for [{$capability}] which the mini app manifest never declares.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function remoteAssetWarnings(string $path, string $html): array
    {
        $warnings = [];

        if (preg_match_all('#(?:src|href)="(https?://[^"]+)#i', $html, $matches) === false) {
            return $warnings;
        }

        foreach (array_unique($matches[1]) as $url) {
            $warnings[] = "[{$path}] loads {$url}, which an offline launch cannot reach.";
        }

        if (preg_match('#navigator\.serviceWorker#i', $html) === 1) {
            $warnings[] = "[{$path}] registers a service worker, which the host sandbox does not persist.";
        }

        return $warnings;
    }

    /**
     * Symlinks are skipped: they are how a bundle that looks like a folder of assets
     * turns out to be pointing at a file the packer should never have read.
     *
     * @return list<SplFileInfo>
     */
    private function walk(string $root): array
    {
        $found = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isLink()) {
                continue;
            }

            if ($entry->isFile()) {
                $found[] = $entry;
            }
        }

        return $found;
    }

    public static function human(int $bytes): string
    {
        return $bytes >= 1_000_000
            ? number_format($bytes / 1_000_000, 1).' MB'
            : number_format($bytes / 1_000, 0).' KB';
    }
}
