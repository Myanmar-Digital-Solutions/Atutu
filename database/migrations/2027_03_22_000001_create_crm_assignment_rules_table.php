<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a new lead goes to when nobody said who.
 *
 * A shop with four sellers does not want its founder hand-picking every inbound
 * lead, and it does not want the same person receiving all the Monday morning
 * ones either. A rule says: for leads that look like this, deal them out among
 * these seats — taking turns, or giving one to whoever is holding the least.
 *
 * The pool is a list of seat ids in the order they are stepped through, and the
 * cursor is where that stepping got to. Both are stored rather than derived: a
 * round robin that forgets its place is a round robin that starves whoever is
 * first in line. A seat that leaves the workspace simply stops being picked —
 * the rule checks the seat is still a member at run time instead of trusting
 * that the row it saved months ago still means anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('crm_leads') || Schema::connection('business')->hasTable('crm_assignment_rules')) {
            return;
        }

        Schema::connection('business')->create('crm_assignment_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->string('subject', 10)->default('lead');
            $table->string('name', 120);
            $table->string('match_field', 40)->nullable();
            $table->string('match_operator', 20)->default('any');
            $table->string('match_value', 160)->nullable();
            $table->json('member_ids');
            $table->string('strategy', 20)->default('round_robin');
            $table->unsignedSmallInteger('max_open')->nullable();
            $table->smallInteger('position')->default(0);
            $table->unsignedInteger('cursor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('assigned_count')->default(0);
            $table->timestamp('last_assigned_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'subject', 'is_active', 'position'], 'crm_assignment_rules_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::connection('business')->dropIfExists('crm_assignment_rules');
    }
};
