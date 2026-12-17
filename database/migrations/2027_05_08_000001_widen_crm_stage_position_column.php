<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PipelineService::place() renumbers a route in two passes because
     * (`pipeline_id`, `position`) is unique: the moving stages are first parked at
     * `PARKED` (10,000) plus their target, then dropped into place. A tinyint tops
     * out at 255, so every reorder — and every stage inserted ahead of an exit —
     * answered 1264 on MySQL while SQLite stored 10,006 without comment. The width is
     * only storage, so the same rebuild runs on every engine.
     */
    public function up(): void
    {
        if (! Schema::connection('business')->hasColumn('crm_stages', 'position')) {
            return;
        }

        Schema::connection('business')->table('crm_stages', function (Blueprint $schema): void {
            $schema->unsignedInteger('position')->change();
        });
    }

    public function down(): void
    {
        // Narrowing would drop the rows the widening exists to keep.
    }
};
