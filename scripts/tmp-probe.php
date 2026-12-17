<?php

require __DIR__.'/../vendor/autoload.php';
$app = require_once __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

$root = realpath(__DIR__.'/..');
$classes = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app')) as $entry) {
    $file = str_replace('/', '\\', $entry->getPathname());

    if (! $entry->isFile() || ! str_ends_with($file, '.php')
        || ! str_contains($file, '\\Models\\')
        || ! str_contains(str_replace('\\', '/', $file), '/Modules/')) {
        continue;
    }
    $class = 'App\\'.substr(str_replace('/', '\\', substr($file, strlen($root.'\\app\\'))), 0, -4);

    if (! class_exists($class)) {
        continue;
    }
    $reflector = new ReflectionClass($class);
    if ($reflector->isAbstract() || ! $reflector->isSubclassOf(Model::class)) {
        continue;
    }
    $classes[] = $class;
}
sort($classes);

$flagged = [];
$relations = 0;
$threw = 0;

foreach ($classes as $class) {
    $parent = new $class;

    foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        $type = $method->getReturnType();

        if (! $type instanceof ReflectionNamedType
            || ! is_subclass_of($type->getName(), Relation::class)
            || $method->getNumberOfRequiredParameters() > 0
            || $method->isStatic()
            || is_a($type->getName(), MorphTo::class, true)) {
            continue;
        }

        try {
            $related = $parent->{$method->getName()}()->getRelated();
        } catch (Throwable $e) {
            $threw++;

            continue;
        }
        $relations++;

        $expected = BusinessSchema::owns($related->getTable()) ? BusinessSchema::CONNECTION : (string) config('database.default');
        $actual = $related->getConnectionName() ?? (string) config('database.default');

        if ($actual !== $expected) {
            $flagged[] = $class.'::'.$method->getName().'() -> '.$related->getTable().' on '.$actual;
        }
    }
}

echo 'models: '.count($classes).'  relations: '.$relations.'  threw: '.$threw."\n";
foreach (array_unique($flagged) as $line) {
    echo "  $line\n";
}
echo 'flagged: '.count(array_unique($flagged))."\n";
