<?php

namespace App\Modules\Shared\Models\Concerns;

use App\Modules\Suite\Support\BusinessSchema;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant ownership for EBS platform tables.
 *
 * Three guarantees, all enforced here so no caller can forget them: a row is
 * never created without the workspace the current request is acting in (the
 * context, not a payload), every read is filtered to that workspace before any
 * other where clause, and the model reads the schema the tenant rows live on.
 * Outside a request — a queued job, a seeder — the scope stands down and
 * the caller must set workspace_id explicitly, which keeps jobs honest without
 * breaking bootstrapping.
 */
trait BelongsToWorkspace
{
    public function initializeBelongsToWorkspace(): void
    {
        $this->mergeFillable(['workspace_id']);

        // The inventory decides, not the model: a workspace's own rows live in
        // `atutu_business`, while the tables that name the tenant and the seat
        // stay with the accounts. Detail rows below a tenant table carry their
        // own `$connection`, because they have no workspace_id to inherit from.
        if (BusinessSchema::owns($this->getTable())) {
            $this->setConnection(BusinessSchema::CONNECTION);
        }
    }

    protected static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope('workspace', function (Builder $query): void {
            $context = app(SuiteContext::class);

            if ($context->has()) {
                $query->where($query->getModel()->getTable().'.workspace_id', $context->id());
            }
        });

        static::creating(function (Model $model): void {
            $context = app(SuiteContext::class);

            // The context wins even when a payload carried a workspace_id: the
            // tenant is resolved from the authenticated seat, never from input.
            if ($context->has()) {
                $model->workspace_id = $context->id();

                return;
            }

            if ($model->workspace_id === null) {
                throw new \RuntimeException(sprintf(
                    '%s is tenant-owned and cannot be created outside a workspace context without an explicit workspace_id.',
                    $model::class,
                ));
            }
        });
    }

    public function scopeForWorkspace(Builder $query, int $workspaceId): Builder
    {
        return $query->where($query->getModel()->getTable().'.workspace_id', $workspaceId);
    }
}
