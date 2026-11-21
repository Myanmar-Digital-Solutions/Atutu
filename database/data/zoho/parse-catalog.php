#!/usr/bin/env php
<?php

/**
 * Rebuilds the Zoho capability snapshot that
 * `php artisan db:seed --class=Database\\Seeders\\ZohoCapabilitySeeder` loads
 * into `zoho_capability_refs`.
 *
 * The input is a text dump of Zoho's product directory (the listing behind the
 * "Products" menu on zoho.com). That layout encodes all structure through line
 * order, so this script reconstructs it instead of hand-retyping ~130 rows:
 *
 *   category   name / blurb / spacer line / <first child>
 *   sub-heading name / spacer line / <first child>      (e.g. the ManageEngine block)
 *   product    name / tagline / "Try now"
 *   badge      a bare "NEW"/"FREE" line belongs to the product *after* it
 *
 * The dump is never fetched automatically: the taglines are Zoho's own
 * marketing copy and only name + tagline are kept, as third-party reference.
 *
 * Usage:
 *   php parse-catalog.php <dump.txt>            # write catalog.json
 *   php parse-catalog.php <dump.txt> --report   # print the parse, write nothing
 */

array_shift($argv);

$input = array_shift($argv);
$reportOnly = in_array('--report', $argv ?? [], true);
$flags = ['NEW' => 'new', 'FREE' => 'free', 'BETA' => 'beta'];
// "Try now" is the field that closes a product entry, so it stays in the stream.
$noise = ['ManageEngine is a division of Zoho Corporation.'];

if (! is_string($input) || ! is_file($input)) {
    fwrite(STDERR, "Usage: php parse-catalog.php <dump.txt> [--report]\n");
    exit(1);
}

/** @var list<array{text: string, gap: bool, line: int}> $tokens */
$tokens = [];

foreach (file($input, FILE_IGNORE_NEW_LINES) ?: [] as $index => $line) {
    $text = trim((string) $line);
    $lineNumber = $index + 1;

    if ($text === '') {
        // A truly empty line separates fields; a whitespace-only line is the
        // spacer Zoho renders under a category blurb. Only the spacer matters.
        if ($line !== '') {
            $tokens[] = ['text' => '', 'gap' => true, 'line' => $lineNumber];
        }

        continue;
    }

    if (in_array($text, $noise, true)) {
        continue;
    }

    $tokens[] = ['text' => $text, 'gap' => false, 'line' => $lineNumber];
}

$key = static fn (string $name): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

$at = 0;
$total = count($tokens);
$categoryOrder = [];
$products = [];
$problems = [];
$badge = null;
$current = null;

$peek = static fn (int $offset): ?array => $tokens[$offset] ?? null;

while ($at < $total) {
    $token = $tokens[$at];
    $name = $token['text'];
    $second = $peek($at + 1);
    $third = $peek($at + 2);

    if ($name === '') {
        $at++;

        continue;
    }

    if (isset($flags[$name])) {
        $badge = $flags[$name];
        $at++;

        continue;
    }

    if ($name === 'Try now') {
        $at++;

        continue;
    }

    // product: name / tagline / "Try now"
    if ($second !== null && ! $second['gap'] && $second['text'] !== 'Try now'
        && $third !== null && $third['text'] === 'Try now') {
        if ($current === null) {
            $problems[] = "line {$token['line']}: product [{$name}] precedes every category header.";
            $at += 3;

            continue;
        }

        $products[] = [
            'name' => $name,
            'tagline' => $second['text'],
            'badge' => $badge,
            'category' => $current,
            'line' => $token['line'],
        ];
        $badge = null;
        $at += 3;

        continue;
    }

    $isTextField = $second !== null && ! $second['gap'] && $second['text'] !== 'Try now';
    $nextIsSpacer = $third !== null && $third['gap'];
    $nextIsBadge = $third !== null && isset($flags[$third['text']]);

    // category: name / blurb / spacer   |   sub-heading: name / spacer
    $isHeader = $second !== null && ($second['gap']
        || ($isTextField && ($nextIsSpacer || $nextIsBadge)));

    if ($isHeader) {
        $blurb = ($second !== null && !$second['gap'] && !isset($flags[$second['text']])) ? $second['text'] : null;
        $current = $key($name);
        $categoryOrder[$current] = ['name' => $name, 'blurb' => $blurb, 'line' => $token['line']];
        $badge = null;
        $at += $blurb === null ? 1 : 2;

        continue;
    }

    $problems[] = "line {$token['line']}: unclassified line [{$name}].";
    $at++;
}

// One product is listed under several categories; keep a single row per app.
$catalogue = [];

foreach ($products as $entry) {
    $slug = $key($entry['name']);
    $existing = $catalogue[$slug] ?? null;

    if ($existing === null) {
        $catalogue[$slug] = [
            'key' => $slug,
            'name' => $entry['name'],
            'tagline' => $entry['tagline'],
            'badge' => $entry['badge'],
            'primary_category' => $entry['category'],
            'listed_in' => [$entry['category']],
            'taglines' => [$entry['tagline']],
            'first_seen_line' => $entry['line'],
        ];

        continue;
    }

    $existing['listed_in'][] = $entry['category'];

    if (! in_array($entry['tagline'], $existing['taglines'], true)) {
        $existing['taglines'][] = $entry['tagline'];
    }

    // Zoho rewords some apps per category (TrainerCentral, IoT, Sign); show the
    // fullest phrasing and keep the rest for reference.
    if (strlen($entry['tagline']) > strlen($existing['tagline'])) {
        $existing['tagline'] = $entry['tagline'];
    }

    $existing['badge'] ??= $entry['badge'];
    $catalogue[$slug] = $existing;
}

uasort($catalogue, static fn (array $a, array $b): int => $a['first_seen_line'] <=> $b['first_seen_line']);

foreach ($catalogue as $slug => $product) {
    $extra = array_values(array_diff($product['listed_in'], [$product['primary_category']]));
    $catalogue[$slug]['also_listed_in'] = $extra;

    if ($extra !== []) {
        $catalogue[$slug]['listed_in'] = array_values(array_unique($product['listed_in']));
    } else {
        unset($catalogue[$slug]['listed_in']);
    }

    if (count($product['taglines']) === 1) {
        unset($catalogue[$slug]['taglines']);
    }
}

$categories = [];

foreach ($categoryOrder as $slug => $category) {
    $members = array_values(array_filter(
        $catalogue,
        static fn (array $product): bool => in_array($slug, array_merge(
            [$product['primary_category']],
            $product['also_listed_in'] ?? [],
        ), true),
    ));

    if ($members === []) {
        continue;
    }

    $categories[] = [
        'key' => $slug,
        'name' => $category['name'],
        'blurb' => $category['blurb'],
        'is_sub_section' => $category['blurb'] === null,
        'product_keys' => array_column($members, 'key'),
    ];
}

foreach ($catalogue as $slug => $product) {
    $catalogue[$slug]['category_count'] = count($product['listed_in'] ?? [$product['primary_category']]);
}

$multiListed = array_values(array_filter(
    $catalogue,
    static fn (array $product): bool => ($product['category_count'] ?? 1) > 1,
));

$out = [
    'source' => [
        'publisher' => 'Zoho Corporation',
        'kind' => 'Product directory listing (zoho.com "Products" menu)',
        'captured_on' => '2026-11-19',
        'licence' => 'Product names, taglines and NEW/FREE badges are Zoho marketing copy, '
            .'kept as third-party reference data for Atutu capability analysis only.',
        'regenerate' => 'php database/data/zoho/parse-catalog.php <dump.txt>',
    ],
    'stats' => [
        'categories' => count($categories),
        'products' => count($catalogue),
        'listed_entries' => count($products),
        'multi_category_products' => count($multiListed),
        'badge_new' => count(array_filter($catalogue, static fn (array $p): bool => $p['badge'] === 'new')),
        'badge_free' => count(array_filter($catalogue, static fn (array $p): bool => $p['badge'] === 'free')),
    ],
    'categories' => $categories,
    'products' => array_values($catalogue),
];

echo 'Categories ('.count($categories)."):\n";

foreach ($categories as $category) {
    echo '  '.str_pad((string) count($category['product_keys']), 2, ' ', STR_PAD_LEFT).'  '
        .$category['name'].($category['is_sub_section'] ? '  [sub-section]' : '')."\n";
}

echo "\nProducts: {$out['stats']['products']} apps from {$out['stats']['listed_entries']} listed entries\n";
echo 'Cross-listed: '.$out['stats']['multi_category_products'].'  ';
echo 'badges new='.$out['stats']['badge_new'].' free='.$out['stats']['badge_free']."\n\n";

$noBadge = array_values(array_filter($catalogue, static fn (array $p): bool => $p['badge'] === null));
echo 'Uncategorised/badgeless sanity: badgeless='.count($noBadge).' of '.$out['stats']['products']."\n";

foreach ($multiListed as $product) {
    echo '  * '.$product['name'].' -> '.implode(', ', $product['listed_in'])."\n";
}

foreach ($problems as $problem) {
    fwrite(STDERR, "PROBLEM {$problem}\n");
}

if ($reportOnly) {
    exit($problems === [] ? 0 : 1);
}

$snapshotDir = __DIR__.'/catalog.json';
file_put_contents(
    $snapshotDir,
    (string) json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
);

echo "\nWrote {$snapshotDir}\n";
