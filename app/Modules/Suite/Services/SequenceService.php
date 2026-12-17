<?php

namespace App\Modules\Suite\Services;

use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\BusinessSchema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one place a workspace-unique running number is handed out.
 *
 * Documents, payments, tickets and quotations all need a number that nobody
 * else in the workspace carries. Allocating it reads and moves a single counter
 * row inside one locked transaction, so two requests that arrive in the same
 * instant get neighbouring numbers instead of the same one. The counter is
 * keyed by `workspace_id` plus a caller-chosen key, so each workspace keeps its
 * own series and one app's numbering never eats another's.
 */
class SequenceService
{
    /**
     * Take the next value for a series.
     *
     * `$seed` runs only the first time a series is seen, and answers "what is the
     * highest number already stored by other means?" — which is how a workspace
     * whose documents were numbered before this counter existed carries on from
     * where it left off instead of colliding with its own history.
     *
     * @param  callable(): int|null  $seed
     */
    public function allocate(SuiteWorkspace $workspace, string $key, ?callable $seed = null): int
    {
        return BusinessSchema::transaction(function () use ($workspace, $key, $seed): int {
            $row = $this->table()
                ->where('workspace_id', $workspace->id)
                ->where('key', $key)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                // Insert-or-ignore rather than insert: two callers can meet here
                // for the first time, and the loser must not surface a duplicate
                // key error to a seller raising an invoice.
                $this->table()->insertOrIgnore([
                    'workspace_id' => $workspace->id,
                    'key' => $key,
                    'current' => $seed === null ? 0 : max(0, (int) $seed()),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $row = $this->table()
                    ->where('workspace_id', $workspace->id)
                    ->where('key', $key)
                    ->lockForUpdate()
                    ->first();
            }

            $next = (int) $row->current + 1;

            $this->table()->where('id', $row->id)->update([
                'current' => $next,
                'updated_at' => now(),
            ]);

            return $next;
        });
    }

    /**
     * Where a series stands, without moving it. Used by the next-number previews
     * a seller sees on a draft form.
     */
    public function current(SuiteWorkspace $workspace, string $key): int
    {
        return (int) $this->table()
            ->where('workspace_id', $workspace->id)
            ->where('key', $key)
            ->value('current');
    }

    private function table(): Builder
    {
        return DB::connection('business')->table('suite_sequences');
    }
}
