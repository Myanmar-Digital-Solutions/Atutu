#!/usr/bin/env php
<?php

/**
 * Validates the Zoho capability snapshot against the Atutu suite mapping and
 * renders the two documentation tables from it, so the prose can never drift
 * from the data it is generated from.
 *
 * Checks, all fatal:
 *   - every parsed product has exactly one mapping entry, and no entry is orphaned
 *   - every referenced Atutu module exists under app/Modules
 *   - every referenced suite app is still declared in SuiteApps
 *
 * Usage:
 *   php render-matrix.php            # check and print the tables
 *   php render-matrix.php --counts   # check and print only the tally
 *   php render-matrix.php --docs     # check and write the tables into the two documents
 */

$root = dirname(__DIR__, 3);
$catalog = json_decode((string) file_get_contents(__DIR__.'/catalog.json'), true);
$map = json_decode((string) file_get_contents(__DIR__.'/suite-capability-map.json'), true);

if (! is_array($catalog) || ! is_array($map)) {
    fwrite(STDERR, "Both snapshots must be valid JSON.\n");
    exit(1);
}

$errors = [];
$countsOnly = in_array('--counts', $argv ?? [], true);
$docsOnly = in_array('--docs', $argv ?? [], true);

$moduleDirs = array_map(
    'basename',
    glob($root.'/app/Modules/*', GLOB_ONLYDIR) ?: [],
);

$suiteApps = [];

foreach (explode("\n", (string) file_get_contents($root.'/app/Modules/Suite/Support/SuiteApps.php')) as $line) {
    if (preg_match("/public const [A-Z_]+ = '([a-z-]+)'/", $line, $matches)) {
        $suiteApps[] = $matches[1];
    }
}

$productKeys = array_column($catalog['products'], 'key');
$entryKeys = array_keys($map['products']);

foreach (array_diff($productKeys, $entryKeys) as $missing) {
    $errors[] = "No mapping entry for parsed product [{$missing}].";
}

foreach (array_diff($entryKeys, $productKeys) as $orphan) {
    $errors[] = "Mapping entry [{$orphan}] is not in the parsed catalogue.";
}

$verdictTally = [];
$appTally = [];

foreach ($map['products'] as $key => $entry) {
    foreach (['app', 'verdict', 'module', 'note'] as $field) {
        if (! array_key_exists($field, $entry)) {
            $errors[] = "Entry [{$key}] is missing the [{$field}] field.";
        }
    }

    $verdict = $entry['verdict'] ?? null;

    if (! isset($map['verdicts'][$verdict])) {
        $errors[] = "Entry [{$key}] has unknown verdict [{$verdict}].";
    }

    $verdictTally[$verdict] = ($verdictTally[$verdict] ?? 0) + 1;
    $appTally[$entry['app'] ?? '_none'] = ($appTally[$entry['app'] ?? '_none'] ?? 0) + 1;

    if ($entry['module'] !== null && ! in_array($entry['module'], $moduleDirs, true)) {
        $errors[] = "Entry [{$key}] references module [{$entry['module']}] which has no app/Modules directory.";
    }

    if ($entry['app'] !== null && $entry['app'] !== 'platform' && ! in_array($entry['app'], $suiteApps, true)) {
        $errors[] = "Entry [{$key}] targets suite app [{$entry['app']}] which SuiteApps does not declare.";
    }
}

// Cross-references inside the narrative sections must resolve to real products.
foreach ($map['apps'] as $app => $section) {
    foreach ($section['zoho_bar'] ?? [] as $key) {
        if (! isset($map['products'][$key])) {
            $errors[] = "apps.{$app}.zoho_bar names unknown product [{$key}].";

            continue;
        }

        $verdict = $map['products'][$key]['verdict'] ?? null;

        if (in_array($verdict, ['skip', 'bundle'], true)) {
            $errors[] = "apps.{$app}.zoho_bar names [{$key}] which is verdict [{$verdict}], not a capability bar.";
        }
    }
}

foreach ($map['platform_primitives'] as $primitive) {
    foreach ($primitive['zoho_reference'] ?? [] as $key) {
        if (! isset($map['products'][$key])) {
            $errors[] = "primitive [{$primitive['key']}] names unknown product [{$key}].";
        }
    }

    foreach ($primitive['needed_by'] ?? [] as $app) {
        if ($app !== 'platform' && ! in_array($app, $suiteApps, true)) {
            $errors[] = "primitive [{$primitive['key']}] needs suite app [{$app}] which SuiteApps does not declare.";
        }
    }
}

foreach ($map['candidate_suite_apps'] as $candidate) {
    foreach ($candidate['zoho_reference'] ?? [] as $key) {
        if (! isset($map['products'][$key])) {
            $errors[] = "candidate [{$candidate['app']}] names unknown product [{$key}].";
        }
    }

    foreach ($candidate['atutu_reuse'] ?? [] as $clause) {
        preg_match('/^([A-Z][A-Za-z]+)/', $clause, $matches);
        $named = $matches[1] ?? null;

        if ($named !== null && ! in_array($named, $moduleDirs, true)) {
            $errors[] = "candidate [{$candidate['app']}] claims reuse of unknown module [{$named}].";
        }
    }
}

foreach ($errors as $error) {
    fwrite(STDERR, "ERROR {$error}\n");
}

if ($errors !== []) {
    exit(1);
}

printf(
    "OK  %d products mapped, %d modules resolvable, suite apps = %s\n",
    count($entryKeys),
    count($moduleDirs),
    implode('/', $suiteApps),
);

echo 'Verdicts: ';

foreach ($map['verdicts'] as $verdict => $_) {
    printf('%s=%d  ', $verdict, $verdictTally[$verdict] ?? 0);
}

echo "\nTargets: ";

foreach (['_none', 'accounting', 'crm', 'desk', 'help-center', 'platform'] as $target) {
    printf('%s=%d  ', $target, $appTally[$target] ?? 0);
}

echo "\n";

if ($countsOnly) {
    exit(0);
}

$byKey = array_column($catalog['products'], null, 'key');

$catalogueTable = "| Category | Apps | Products |\n| --- | --- | --- |\n";

foreach ($catalog['categories'] as $category) {
    $cells = [];

    foreach ($category['product_keys'] as $key) {
        $product = $byKey[$key];
        $suffix = match ($product['badge'] ?? null) {
            'new' => ' (new)',
            'free' => ' (free)',
            default => '',
        };
        $extra = ($product['category_count'] ?? 1) > 1 ? ' ⟲' : '';
        $cells[] = $product['name'].$suffix.$extra;
    }

    $catalogueTable .= sprintf(
        "| %s%s | %d | %s |\n",
        $category['name'],
        $category['is_sub_section'] ? ' *(sub-section)*' : '',
        count($category['product_keys']),
        implode(' · ', $cells),
    );
}

$order = array_flip(['core', 'adjacent', 'later', 'skip', 'bundle']);
$rows = $map['products'];
uasort($rows, static fn (array $a, array $b): int => ($order[$a['verdict']] ?? 9) <=> ($order[$b['verdict']] ?? 9));

$mappingTable = '';

foreach ($rows as $key => $entry) {
    $mappingTable .= sprintf(
        "| %s | %s | %s | %s | %s |\n",
        $byKey[$key]['name'],
        $entry['app'] ?? '—',
        $entry['verdict'],
        $entry['module'] ?? '—',
        $entry['note'],
    );
}

// Cross-listed apps, most-shared first, with their real category count.
$crossListed = array_values(array_filter($byKey, static fn (array $p): bool => ($p['category_count'] ?? 1) > 1));

usort($crossListed, static function (array $a, array $b): int {
    return [$b['category_count'], $a['name']] <=> [$a['category_count'], $b['name']];
});

$groups = [];

foreach ($crossListed as $product) {
    $groups[$product['category_count']][] = $product['name'];
}

krsort($groups);

$crossListedSentence = implode(' · ', array_map(
    static fn (int $count, array $names): string => implode(', ', $names).' (×'.$count.')',
    array_keys($groups),
    $groups,
));

if (! $docsOnly) {
    echo "\n===== TABLE: cleaned catalogue by category =====\n\n".$catalogueTable;
    echo "\n===== TABLE: suite mapping by verdict =====\n\n".$mappingTable;
    echo "\n===== CROSSTAB: cross-listed apps ({$crossListedSentence}) =====\n";

    exit(0);
}

$targets = [
    $root.'/docs/integration/zoho-product-catalog.md' => [
        'CATALOGUE' => $catalogueTable,
        'CROSSLIST' => $crossListedSentence,
    ],
    $root.'/docs/atutu/ATUTU_SUITE_CAPABILITY_MAP.md' => [
        'MAPPING' => $mappingTable,
    ],
];

foreach ($targets as $path => $blocks) {
    if (! is_file($path)) {
        fwrite(STDERR, "ERROR document [{$path}] is missing.\n");
        exit(1);
    }

    $document = (string) file_get_contents($path);

    foreach ($blocks as $marker => $body) {
        $begin = "<!-- BEGIN GENERATED:{$marker} -->";
        $end = "<!-- END GENERATED:{$marker} -->";
        $start = strpos($document, $begin);
        $stop = strpos($document, $end);

        if ($start === false || $stop === false || $stop < $start) {
            fwrite(STDERR, "ERROR document [{$path}] has no {$marker} block.\n");
            exit(1);
        }

        // Tables need to sit on their own lines; a sentence is inlined between
        // the markers it replaces.
        $padding = str_ends_with($body, "\n") ? '' : "\n";

        $document = substr($document, 0, $start)
            .$begin."\n".$body.$padding.$end
            .substr($document, $stop + strlen($end));
    }

    file_put_contents($path, $document);
    printf("Updated %s (%d blocks)\n", str_replace($root.'/', '', $path), count($blocks));
}
