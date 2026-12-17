<?php

namespace Tests\Feature;

use App\Modules\Desk\Models\Ticket;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class TmpDiagTest extends TestCase
{
    public function test_diag(): void
    {
        $class = Ticket::class;
        $methods = (new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC);
        $typed = [];

        foreach ($methods as $m) {
            $t = $m->getReturnType();
            $typed[$m->getName()] = get_class($t ?? new \stdClass).':'.($t?->getName() ?? 'none');
        }

        fwrite(STDERR, "\nTicket methods=".count($methods)."\n");
        fwrite(STDERR, print_r(array_slice($typed, 0, 30, false), true)."\n");
        fwrite(STDERR, 'workspace(): '.json_encode($typed['workspace'] ?? null)."\n");
        fwrite(STDERR, 'is_subclass_of(BelongsTo, Relation): '.var_export(is_subclass_of(BelongsTo::class, Relation::class), true)."\n");
        $this->assertTrue(true);
    }
}
