<?php

/**
 * Throwaway rewriter for the atutu / atutu_business split.
 *
 * Works on the source text, using the AST only to find what to change, so the
 * diff stays limited to the lines that actually move:
 *
 *  A) Route Schema:: and DB:: calls that touch a Business Suite table onto the
 *     `business` connection.
 *  B) Drop the foreign keys that would now cross schemas (one side business, the
 *     other not), keeping the column's own modifiers.
 *  C) Re-declare the index the dropped constraint used to provide, once per
 *     table and column across the whole migration set.
 *  D) Report raw SQL strings naming a business table so they get handled by hand.
 */
require __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/../app/Modules/Suite/Support/BusinessSchema.php';

use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\ParserFactory;

$business = array_flip(BusinessSchema::TABLES);
$parser = (new ParserFactory)->createForNewestSupportedVersion();
$files = glob((getenv('MIG_DIR') ?: __DIR__.'/../database/migrations').'/*.php');
sort($files);

const FK_DROP_METHODS = ['constrained', 'references', 'on', 'cascadeOnDelete', 'cascadeOnUpdate',
    'nullOnDelete', 'restrictOnDelete', 'setNullOnDelete', 'setDefault', 'onDelete', 'onUpdate'];
const COLUMN_KEEP_METHODS = ['nullable', 'default', 'after', 'comment'];

function tokenBytes(array $tokens): array
{
    $starts = [];
    $lengths = [];
    $byte = 0;
    foreach ($tokens as $i => $tok) {
        $text = is_array($tok) ? $tok[1] : $tok;
        $starts[$i] = $byte;
        $lengths[$i] = strlen($text);
        $byte += strlen($text);
    }

    return [$starts, $lengths];
}

function byteRange(Node $node, array $starts, array $lengths): ?array
{
    $s = $node->getAttribute('startTokenPos');
    $e = $node->getAttribute('endTokenPos');
    if (! is_int($s) || ! is_int($e)) {
        return null;
    }

    return [$starts[$s], $starts[$e] + $lengths[$e]];
}

function ident(?Node $node): ?string
{
    return $node instanceof Node\Identifier ? $node->name : null;
}

function strValue(?Node\Arg $arg): ?string
{
    $v = $arg?->value ?? null;

    return $v instanceof Node\Scalar\String_ ? $v->value : null;
}

function isFacade(Node\Expr\StaticCall $call, string $facade): bool
{
    return $call->class instanceof Node\Name
        && in_array($call->class->toString(), [$facade, 'Illuminate\\Support\\Facades\\'.$facade], true);
}

function chain(Node\Expr $expr): array
{
    $out = [];
    while ($expr instanceof Node\Expr\MethodCall) {
        array_unshift($out, $expr);
        $expr = $expr->var;
    }

    return $out;
}

function onTable(array $methods): bool
{
    $root = $methods[0] ?? null;

    return $root !== null && $root->var instanceof Node\Expr\Variable && $root->var->name === 'table';
}

/** All Schema:: and DB::table() calls with the table they name. */
function calls(array $ast): array
{
    $out = [];
    $walk = function (Node $node) use (&$walk, &$out) {
        if ($node instanceof Node\Expr\StaticCall) {
            $method = ident($node->name);
            if (isFacade($node, 'Schema')
                && in_array($method, ['create', 'table', 'dropIfExists', 'drop', 'hasTable', 'hasColumn', 'rename'], true)) {
                foreach (array_filter([strValue($node->args[0] ?? null), $method === 'rename' ? strValue($node->args[1] ?? null) : null]) as $table) {
                    $out[] = ['Schema', $node, $table];
                }
            } elseif (isFacade($node, 'DB') && $method === 'table') {
                $table = strValue($node->args[0] ?? null);
                if ($table !== null) {
                    $out[] = ['DB', $node, $table];
                }
            }
        }
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                $walk($sub);
            } elseif (is_array($sub)) {
                foreach ($sub as $s) {
                    if ($s instanceof Node) {
                        $walk($s);
                    }
                }
            }
        }
    };
    foreach ($ast as $n) {
        $walk($n);
    }

    return $out;
}

/** @return array<int,array{0:Node\Expr\StaticCall,1:Node\Expr\Closure,2:string}> */
function blocks(array $ast): array
{
    $out = [];
    $seen = [];
    foreach (calls($ast) as [$kind, $call, $table]) {
        if ($kind !== 'Schema' || ! in_array(ident($call->name), ['create', 'table'], true)) {
            continue;
        }
        $closure = $call->args[1]?->value ?? null;
        $key = spl_object_id($call).'|'.$table;
        if ($closure instanceof Node\Expr\Closure && ! isset($seen[$key])) {
            $seen[$key] = true;
            $out[] = [$call, $closure, $table];
        }
    }

    return $out;
}

function strings(array $ast): array
{
    $out = [];
    $walk = function (Node $node) use (&$walk, &$out) {
        if ($node instanceof Node\Scalar\String_) {
            $out[] = $node->value;
        }
        foreach ($node->getSubNodeNames() as $name) {
            $sub = $node->{$name};
            if ($sub instanceof Node) {
                $walk($sub);
            } elseif (is_array($sub)) {
                foreach ($sub as $s) {
                    if ($s instanceof Node) {
                        $walk($s);
                    }
                }
            }
        }
    };
    foreach ($ast as $n) {
        $walk($n);
    }

    return $out;
}

/** Columns that already lead an index/unique/constraint, per table, over every file. */
$indexed = [];
$parsed = [];
foreach ($files as $file) {
    $code = file_get_contents($file);
    $ast = $parser->parse($code);
    if ($ast === null) {
        continue;
    }
    $parsed[$file] = $ast;
    foreach (blocks($ast) as [$call, $closure, $table]) {
        foreach ($closure->stmts as $stmt) {
            if (! $stmt instanceof Node\Stmt\Expression || ! $stmt->expr instanceof Node\Expr\MethodCall) {
                continue;
            }
            foreach (chain($stmt->expr) as $m) {
                if (! in_array(ident($m->name), ['index', 'unique', 'primary', 'constrained'], true)) {
                    continue;
                }
                $first = $m->args[0]?->value ?? null;
                if ($first instanceof Node\Expr\Array_ && isset($first->items[0]->value)
                    && $first->items[0]->value instanceof Node\Scalar\String_) {
                    $indexed[$table][$first->items[0]->value->value] = true;
                } elseif ($first instanceof Node\Scalar\String_) {
                    $indexed[$table][$first->value] = true;
                }
            }
        }
    }
}

$report = [];

foreach ($files as $file) {
    if (! isset($parsed[$file])) {
        continue;
    }
    $code = file_get_contents($file);
    $ast = $parsed[$file];
    [$starts, $lengths] = tokenBytes(token_get_all($code));

    $edits = [];
    $log = [];
    $lost = [];
    $blockByTable = [];

    // A) facade routing
    foreach (calls($ast) as [$kind, $call, $table]) {
        if (! isset($business[$table])) {
            continue;
        }
        $r = byteRange($call->name, $starts, $lengths);
        if ($r === null) {
            continue;
        }
        $edits[] = [$r[0], $r[1], "connection('business')->".ident($call->name)];
        $log[] = "route $kind $table";
    }

    // B) constraints that would cross the schema line
    foreach (blocks($ast) as [$call, $closure, $table]) {
        if (isset($business[$table]) && (! isset($blockByTable[$table]) || ident($blockByTable[$table][0]->name) === 'table')) {
            $blockByTable[$table] = [$call, $closure];
        }
        $isBusiness = isset($business[$table]);

        foreach ($closure->stmts as $stmt) {
            if (! $stmt instanceof Node\Stmt\Expression || ! $stmt->expr instanceof Node\Expr\MethodCall) {
                continue;
            }
            $methods = chain($stmt->expr);
            if (! onTable($methods)) {
                continue;
            }
            $rootName = ident($methods[0]->name);
            if (! in_array($rootName, ['foreignId', 'foreign'], true)) {
                continue;
            }
            $column = strValue($methods[0]->args[0] ?? null);
            $parent = null;
            foreach ($methods as $m) {
                $mn = ident($m->name);
                if ($mn === 'constrained') {
                    $parent = strValue($m->args[0] ?? null)
                        ?? ($column !== null ? Str::plural((string) preg_replace('/_id$/', '', $column)) : null);
                } elseif ($mn === 'on') {
                    $parent = strValue($m->args[0] ?? null) ?? $parent;
                }
            }
            if ($column === null || $parent === null || isset($business[$parent]) === $isBusiness) {
                continue;
            }
            $r = byteRange($stmt->expr, $starts, $lengths);
            if ($r === null) {
                continue;
            }

            if ($rootName === 'foreign') {
                // Constraint-only statement; the column itself is declared elsewhere.
                $nlBefore = strrpos(substr($code, 0, $r[0]), "\n");
                $nlAfter = strpos($code, "\n", $r[1]);
                $edits[] = [$nlBefore === false ? 0 : $nlBefore + 1, ($nlAfter === false ? strlen($code) : $nlAfter) + 1, ''];
                $log[] = "drop foreign() $table.$column -> $parent";
                $lost[] = [$table, $column];

                continue;
            }

            $kept = '';
            foreach (array_slice($methods, 1) as $m) {
                if (! in_array(ident($m->name), COLUMN_KEEP_METHODS, true)) {
                    continue;
                }
                $nameRange = byteRange($m->name, $starts, $lengths);
                $mRange = byteRange($m, $starts, $lengths);
                if ($nameRange === null || $mRange === null) {
                    continue;
                }
                $kept .= substr($code, $nameRange[0] - 2, $mRange[1] - $nameRange[0] + 2);
            }
            $edits[] = [$r[0], $r[1], '$table->unsignedBigInteger('.var_export($column, true).')'.$kept];
            $log[] = "drop FK $table.$column -> $parent";
            $lost[] = [$table, $column];
        }
    }

    // C) keep an index for the column that lost its constraint
    foreach ($lost as [$table, $column]) {
        if (isset($indexed[$table][$column])) {
            continue;
        }
        $indexed[$table][$column] = true;
        if (! isset($blockByTable[$table])) {
            $log[] = "NO CREATE BLOCK for $table — index($column) not inserted";

            continue;
        }
        [, $closure] = $blockByTable[$table];
        $last = null;
        foreach ($closure->stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Expression) {
                $last = $stmt;
            }
        }
        $r = $last !== null ? byteRange($last, $starts, $lengths) : byteRange($closure, $starts, $lengths);
        if ($r === null) {
            continue;
        }
        $lineStart = strrpos(substr($code, 0, $r[0]), "\n");
        $indent = str_repeat(' ', max(0, $r[0] - $lineStart - 1));
        $edits[] = [$r[1], $r[1], "\n".$indent.'$table->index('.var_export($column, true).');'];
        $log[] = "add index $table.$column";
    }

    // D) raw SQL worth a human look
    foreach (strings($ast) as $text) {
        if (preg_match_all('/\b(?:from|join|into|update|table)\s+`?([a-z_][a-z0-9_]*)`?/i', $text, $m)) {
            foreach (array_unique($m[1]) as $t) {
                if (isset($business[$t])) {
                    $log[] = "REVIEW raw sql: $t";
                }
            }
        }
    }

    if ($edits === []) {
        continue;
    }

    usort($edits, fn ($a, $b) => $b[0] <=> $a[0] ?: $b[1] <=> $a[1]);
    $guard = PHP_INT_MAX;
    foreach ($edits as [$s, $e, $text]) {
        if ($e > $guard) {
            $log[] = "SKIP overlapping edit $s..$e";

            continue;
        }
        $code = substr($code, 0, $s).$text.substr($code, $e);
        $guard = $s;
    }

    file_put_contents($file, $code);
    $report[basename($file)] = array_values(array_unique($log));
}

foreach ($report as $f => $lines) {
    echo "== $f\n   ".implode("\n   ", $lines)."\n";
}
echo 'FILES REWRITTEN: '.count($report)."\n";
echo 'TOTAL EDITS: '.array_sum(array_map('count', $report))."\n";
