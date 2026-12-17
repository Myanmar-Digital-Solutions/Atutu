<?php

/**
 * Throwaway: put every business table's model on the business connection.
 *
 * Tenant models are already routed by `BelongsToWorkspace`, so this only touches
 * the detail rows that hang under them. The line goes next to the model's own
 * `$table`, and the import into the `use App\…` block.
 */
require __DIR__.'/../vendor/autoload.php';

use App\Modules\Shared\Models\Concerns\BelongsToWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Eloquent\Model;

$root = realpath(__DIR__.'/../');
$import = 'use App\Modules\Suite\Support\BusinessSchema;';
$files = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Modules')) as $entry) {
    if ($entry->isFile() && str_ends_with($entry->getFilename(), '.php')) {
        $files[] = $entry->getPathname();
    }
}
sort($files);

$touched = [];
$skipped = [];

foreach ($files as $file) {
    if (! str_contains(str_replace('\\', '/', $file), '/Models/')) {
        continue;
    }

    $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root.'/app/')));
    $class = 'App\\'.substr(str_replace('/', '\\', $relative), 0, -4);

    if (! class_exists($class)) {
        continue;
    }
    $reflector = new ReflectionClass($class);
    if ($reflector->isAbstract() || ! $reflector->isSubclassOf(Model::class)
        || realpath($reflector->getFileName()) !== realpath($file)) {
        continue;
    }

    try {
        $model = new $class;
    } catch (Throwable $e) {
        $skipped[] = "$file: cannot instantiate ({$e->getMessage()})";

        continue;
    }

    if (! BusinessSchema::owns($model->getTable())) {
        continue;
    }
    if (in_array(BelongsToWorkspace::class, class_uses_recursive($class), true)) {
        continue;
    }

    $code = file_get_contents($file);
    if (str_contains($code, '$connection')) {
        $skipped[] = "$file: already names a connection";

        continue;
    }

    $property = "    protected \$connection = BusinessSchema::CONNECTION;\n\n";

    // 1. the property, beside `$table` (and above its docblock) when present
    if (preg_match('/^    protected \$table = .*;$\n/m', $code, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1];
        $before = substr($code, 0, $at);

        if (str_ends_with(rtrim($before), '*/')) {
            $at = strrpos($before, '/**');
        }
        $code = substr($code, 0, $at).$property.substr($code, $at);
    } elseif (preg_match('/^class [^\n]+\{\n/m', $code, $m) || preg_match('/^class [^\n]*\n[ \t]*\{\n/m', $code, $m)) {
        $code = str_replace($m[0], $m[0].$property, $code);
    } else {
        $skipped[] = "$file: no insertion point";

        continue;
    }

    // 2. the import: before the first App import that sorts after it, else last
    if (! str_contains($code, $import)) {
        preg_match_all('/^use App\\\\[^;]+;/m', $code, $found);

        $placed = false;
        foreach ($found[0] as $existing) {
            if (strcmp($existing, $import) > 0) {
                $code = str_replace($existing."\n", $import."\n".$existing."\n", $code);
                $placed = true;

                break;
            }
        }

        if (! $placed) {
            if ($found[0] !== []) {
                $last = end($found[0]);
                $code = str_replace($last."\n", $last."\n".$import."\n", $code);
            } elseif (preg_match('/^use [^;]+;/m', $code, $first)) {
                $code = str_replace($first[0]."\n", $import."\n".$first[0]."\n", $code);
            } else {
                $skipped[] = "$file: no import block";

                continue;
            }
        }
    }

    if (getenv('SHOW')) {
        if (getenv('ONLY') && ! str_contains($file, getenv('ONLY'))) {
            continue;
        }

        echo '===== '.str_replace($root.'/', '', $file)."\n".$code;

        continue;
    }
    if (getenv('DRY')) {
        $touched[] = str_replace($root.'/', '', $file).' -> '.$model->getTable();

        continue;
    }

    file_put_contents($file, $code);
    $touched[] = str_replace($root.'/', '', $file).' -> '.$model->getTable();
}

foreach ($touched as $line) {
    echo "OK      $line\n";
}
foreach ($skipped as $line) {
    echo "REVIEW  $line\n";
}
echo 'FILES: '.count($touched).'  SKIPPED: '.count($skipped)."\n";
