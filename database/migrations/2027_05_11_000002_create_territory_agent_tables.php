<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The exclusive representative (ကိုယ်စားလှယ် အပိုင်စား) layer.
 *
 * An agent is a platform user holding one rung of `geo_divisions`. Their authority
 * is the territory, not a workspace: a township agent is the local steward of
 * records that fall inside their subtree, and of the merchants they personally
 * onboarded, whether or not those merchants run the Business Suite at all.
 *
 * `exclusive_key` is the whole point of the design. အပိုင်စား means one holder per
 * township, and two admins approving two applications for the same empty township
 * in the same second is exactly the race a "check then insert" loses. Neither MySQL
 * nor SQLite has partial unique indexes, so the row writes its own lock: the key
 * carries the territory id while the seat is an active exclusive, and NULL in every
 * other state — pending, rejected, suspended, expired, or an associate sharing the
 * ground with others. A unique index ignores NULLs on both engines, so the database
 * refuses the second active exclusive and stays out of the way of everyone else.
 *
 * `territory_business_links` is the book an agent keeps. It deliberately records the
 * agent's own facts about a merchant (who brought them in, who looks after them, the
 * contact the agent actually calls) instead of opening `businesses` up for editing:
 * the listing belongs to the seller, and an agent's notes about it belong to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('territory_agents')) {
            Schema::create('territory_agents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('territory_id')->constrained('geo_divisions')->restrictOnDelete();
                // exclusive = အပိုင်စား, one live holder per territory.
                // associate = ပါရန်သူ့ကိုယ်စားလှယ်, may share the territory.
                $table->string('kind', 16)->default('exclusive');
                // pending | active | rejected | suspended | expired
                $table->string('status', 16)->default('pending');
                $table->string('application_note', 280)->nullable();
                $table->string('review_note', 280)->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('decided_at')->nullable();
                $table->timestamp('appointed_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->string('exclusive_key', 40)->nullable();
                $table->timestamps();

                $table->unique('exclusive_key');
                $table->unique(['user_id', 'territory_id', 'kind'], 'territory_agents_holder_unique');
                $table->index(['territory_id', 'status']);
                $table->index(['status', 'requested_at']);
                $table->index(['user_id', 'status']);
            });
        }

        if (! Schema::hasTable('territory_business_links')) {
            Schema::create('territory_business_links', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('territory_id')->constrained('geo_divisions')->cascadeOnDelete();
                $table->foreignId('agent_id')->constrained('territory_agents')->cascadeOnDelete();
                $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
                // managed = I am the local agent for this merchant.
                // referred = I brought them onto the platform.
                // verified = I checked the listing exists as described.
                $table->string('role', 16)->default('managed');
                $table->string('status', 16)->default('active');
                $table->string('contact_name', 120)->nullable();
                $table->string('contact_phone', 40)->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamp('since_at')->nullable();
                $table->timestamps();

                $table->unique(['agent_id', 'business_id', 'role'], 'territory_business_links_holder_unique');
                $table->index(['territory_id', 'role']);
                $table->index(['business_id', 'role']);
                $table->index(['agent_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('territory_business_links');
        Schema::dropIfExists('territory_agents');
    }
};
