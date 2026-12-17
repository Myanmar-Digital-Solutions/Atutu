<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A promise the desk can be measured against.
 *
 * Until now the deadline on a ticket was a hard-coded number of hours per urgency,
 * counted in wall-clock time: a shop that closes at six was expected to answer a
 * low-priority ticket at two in the morning, and a workspace that promises four
 * hours to an urgent call could not say so. A policy is the shop's own answer —
 * who it applies to, how long first reply and resolution may take, the hours the
 * clock is actually running, and what happens when it is missed.
 *
 * The ticket carries the two deadlines the policy produced plus the moment each
 * was noticed to have broken, so a breach stays on the record after the ticket is
 * fixed and the report does not have to rebuild history from timestamps.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('business')->hasTable('desk_tickets')) {
            return;
        }

        if (! Schema::connection('business')->hasTable('desk_sla_policies')) {
            Schema::connection('business')->create('desk_sla_policies', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('workspace_id');
                $table->string('name', 120);
                $table->string('status', 20)->default('active');
                $table->unsignedInteger('position')->default(0);

                // The criteria: an empty list means "any", which is how a shop
                // writes "everything except the ones above".
                $table->json('priorities')->nullable();
                $table->json('channels')->nullable();

                $table->unsignedInteger('first_response_mins')->nullable();
                $table->unsignedInteger('resolution_mins')->nullable();

                // Business hours: ISO weekdays (1 = Monday) plus one window per
                // day. Without both, the clock runs with the wall.
                $table->json('work_week')->nullable();
                $table->string('work_start', 5)->nullable();
                $table->string('work_end', 5)->nullable();

                // Statuses the clock stops for, because a ticket waiting on the
                // customer is not a ticket the team is late on.
                $table->json('pause_statuses')->nullable();

                $table->string('escalate_priority', 20)->nullable();
                $table->unsignedBigInteger('escalate_to_member_id')->nullable();

                $table->timestamps();

                $table->index(['workspace_id', 'status']);
                $table->index('escalate_to_member_id');
            });
        }

        $columns = [
            'sla_policy_id' => function (Blueprint $table): void {
                $table->foreignId('sla_policy_id')
                    ->nullable()
                    ->constrained('desk_sla_policies')
                    ->nullOnDelete();
            },
            'first_response_due_at' => function (Blueprint $table): void {
                $table->dateTime('first_response_due_at')->nullable();
            },
            'resolution_due_at' => function (Blueprint $table): void {
                $table->dateTime('resolution_due_at')->nullable();
            },
            'first_response_breached_at' => function (Blueprint $table): void {
                $table->dateTime('first_response_breached_at')->nullable();
            },
            'resolution_breached_at' => function (Blueprint $table): void {
                $table->dateTime('resolution_breached_at')->nullable();
            },
            'sla_paused_at' => function (Blueprint $table): void {
                $table->dateTime('sla_paused_at')->nullable();
            },
        ];

        foreach ($columns as $column => $define) {
            if (Schema::connection('business')->hasColumn('desk_tickets', $column)) {
                continue;
            }

            Schema::connection('business')->table('desk_tickets', function (Blueprint $table) use ($define): void {
                $define($table);
            });
        }

        Schema::connection('business')->table('desk_tickets', function (Blueprint $table): void {
            $table->index(['workspace_id', 'first_response_due_at'], 'desk_tickets_ws_fr_due_index');
            $table->index(['workspace_id', 'resolution_due_at'], 'desk_tickets_ws_res_due_index');
        });
    }

    public function down(): void
    {
        if (! Schema::connection('business')->hasTable('desk_tickets')) {
            return;
        }

        Schema::connection('business')->table('desk_tickets', function (Blueprint $table): void {
            $table->dropIndex('desk_tickets_ws_fr_due_index');
            $table->dropIndex('desk_tickets_ws_res_due_index');
        });

        $columns = [
            'sla_policy_id',
            'first_response_due_at',
            'resolution_due_at',
            'first_response_breached_at',
            'resolution_breached_at',
            'sla_paused_at',
        ];

        $present = array_values(array_filter(
            $columns,
            static fn (string $column): bool => Schema::connection('business')->hasColumn('desk_tickets', $column),
        ));

        if ($present !== []) {
            Schema::connection('business')->table('desk_tickets', function (Blueprint $table) use ($present): void {
                $table->dropColumn($present);
            });
        }

        Schema::connection('business')->dropIfExists('desk_sla_policies');
    }
};
