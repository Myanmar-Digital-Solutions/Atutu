<?php

declare(strict_types=1);

namespace App\Modules\Shared\Models\Concerns;

use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Support\TerritoryContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Territory ownership for platform tables an agent looks after.
 *
 * `BelongsToWorkspace` is the same idea for a company's own rows; this is the half
 * that was missing, where the line around a record is a piece of the country rather
 * than a tenant. Both traits exist because the two answers are different: a business
 * inside Mandalay workspace is not the same set as everything on Mandalay ground.
 *
 * Three guarantees, kept here so no controller has to remember them. Every read is
 * narrowed to the territories the acting seat can see before any other clause; a
 * write names a territory that is either inherited from the seat or already inside
 * what the seat can see, never simply taken from the request; and outside an agent
 * request — a scheduler, a seeder, an admin console — the scope stands down entirely,
 * because nobody acting with platform authority should find rows missing.
 */
trait BelongsToTerritory
{
    public function initializeBelongsToTerritory(): void
    {
        $this->mergeFillable(['territory_id']);
    }

    protected static function bootBelongsToTerritory(): void
    {
        static::addGlobalScope('territory', function (Builder $query): void {
            $context = app(TerritoryContext::class);

            if (! $context->has()) {
                return;
            }

            $table = $query->getModel()->getTable();

            // An empty set is a real answer: a seat whose territory row was deleted
            // sees nothing, and `whereIn` on [] already compiles to a false clause.
            $query->whereIn($table.'.territory_id', $context->territoryIds());
        });

        static::creating(function (Model $model): void {
            $context = app(TerritoryContext::class);

            if (! $context->has()) {
                if ($model->territory_id === null) {
                    throw new \RuntimeException(sprintf(
                        '%s is territory-owned and cannot be created outside an agent request without an explicit territory_id.',
                        $model::class,
                    ));
                }

                return;
            }

            // The seat decides what the payload may claim. A territory id from a
            // request body is only honoured when it already falls inside the ground
            // the person acting is accountable for.
            if ($model->territory_id === null) {
                $model->territory_id = $context->territoryId();

                return;
            }

            abort_unless(
                $context->canSee((int) $model->territory_id),
                403,
                'That territory is outside the ground you represent.'
            );
        });
    }

    public function territory(): BelongsTo
    {
        return $this->belongsTo(GeoDivision::class, 'territory_id');
    }

    public function scopeForTerritory(Builder $query, int $territoryId): Builder
    {
        return $query->where($query->getModel()->getTable().'.territory_id', $territoryId);
    }

    /**
     * Rows inside a whole territory tree, for a state agent reading past one
     * township without knowing how many townships it holds.
     *
     * @param  array<int>  $territoryIds
     */
    public function scopeForTerritories(Builder $query, array $territoryIds): Builder
    {
        return $query->whereIn($query->getModel()->getTable().'.territory_id', $territoryIds);
    }

    /**
     * Escapes the global scope on purpose: the platform-side count of a territory
     * nobody acting as an agent stands in.
     */
    public function scopeIgnoringTerritory(Builder $query): Builder
    {
        return $query->withoutGlobalScope('territory');
    }
}
