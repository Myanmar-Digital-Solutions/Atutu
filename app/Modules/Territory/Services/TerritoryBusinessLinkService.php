<?php

declare(strict_types=1);

namespace App\Modules\Territory\Services;

use App\Modules\MiniApps\Models\Business;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use Illuminate\Validation\ValidationException;

/**
 * The agent's book of merchants.
 *
 * Two decisions are made here so no controller has to repeat them. The territory a
 * link is filed under is read off the merchant's own township, so a roster cannot be
 * padded by dropping a shop into a friendlier bucket; and the agent a link belongs to
 * is always the seat acting, never an id from the form.
 *
 * A drawn fence then narrows that answer. It never widens it, and it is silent where
 * no outline has been drawn yet, so a township still on the centroid rule keeps the
 * authority it always had.
 */
class TerritoryBusinessLinkService
{
    public function __construct(private readonly TerritoryBoundaryService $fences) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public function record(TerritoryAgent $seat, Business $business, string $role, array $details = []): TerritoryBusinessLink
    {
        if (! in_array($role, TerritoryBusinessLink::ROLES, true)) {
            throw ValidationException::withMessages(['role' => ['Unknown relationship to this merchant.']]);
        }

        $territory = $this->territoryFor($seat, $business);

        $link = TerritoryBusinessLink::query()->firstOrNew([
            'agent_id' => (int) $seat->id,
            'business_id' => (int) $business->id,
            'role' => $role,
        ]);

        // A re-filed row keeps the day it was first recorded; `since_at` is the
        // agent's length of service on this merchant, not a last-touched stamp.
        $link->fill([
            'territory_id' => $territory->id,
            'status' => $details['status'] ?? TerritoryBusinessLink::STATUS_ACTIVE,
            'contact_name' => $this->text($details, 'contact_name', $link->contact_name),
            'contact_phone' => $this->text($details, 'contact_phone', $link->contact_phone),
            'note' => $this->text($details, 'note', $link->note),
        ]);

        if (! $link->exists) {
            $link->since_at = now();
        }

        $link->save();

        return $link;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function revise(TerritoryBusinessLink $link, array $details): TerritoryBusinessLink
    {
        // Only the keys the caller spoke about are written. An agent editing one
        // note in a drawer must not blank the contact number beside it.
        $link->fill(array_intersect_key($details, array_flip(['contact_name', 'contact_phone', 'note', 'status'])));
        $link->save();

        return $link;
    }

    /**
     * Where the merchant actually sits.
     *
     * A listing with no mapped township is filed under the seat's own ground, which
     * is the honest answer for a hand-made area row. A listing mapped outside it is
     * refused rather than silently re-filed: the agent's book should say which
     * townships they really cover.
     */
    private function territoryFor(TerritoryAgent $seat, Business $business): GeoDivision
    {
        $mapped = $business->area?->geo_division_id === null
            ? null
            : GeoDivision::query()->find($business->area->geo_division_id);

        if ($mapped === null) {
            $seatTerritory = $seat->territory ?? GeoDivision::query()->find($seat->territory_id);

            if ($seatTerritory === null) {
                throw ValidationException::withMessages([
                    'business_id' => ['Your appointment has no territory to file this merchant under.'],
                ]);
            }

            // The same line answers whether the merchant's area is bridged to the
            // ladder or not; otherwise an unbridged ward would be a loophole.
            $this->guardFence($seat, $business);

            return $seatTerritory;
        }

        $seatTerritoryId = (int) ($seat->territory_id ?? 0);

        if ($seatTerritoryId > 0 && ! in_array((int) $mapped->id, GeoDivision::subtreeIds([$seatTerritoryId]), true)) {
            throw ValidationException::withMessages([
                'business_id' => [sprintf(
                    '%s is listed in %s, which is outside the territory you represent.',
                    $business->name,
                    $mapped->fullName(),
                )],
            ]);
        }

        // The ladder says the ward is yours; the line says this particular door is not.
        $this->guardFence($seat, $business);

        return $mapped;
    }

    /**
     * Where a fence exists for the seat's ground, it decides the edge of it. A listing
     * with no coordinate is left to the ladder, because an absent pin is not evidence
     * that a shop is outside anybody's town.
     */
    private function guardFence(TerritoryAgent $seat, Business $business): void
    {
        if ($business->latitude === null || $business->longitude === null) {
            return;
        }

        if (! $this->fences->seatHasFence($seat)) {
            return;
        }

        if ($this->fences->coversSeat($seat, (float) $business->latitude, (float) $business->longitude)) {
            return;
        }

        throw ValidationException::withMessages([
            'business_id' => [sprintf(
                '%s sits at a point your boundary does not reach, so it is not yours to keep a book for. If the line is wrong, say so on the boundary screen and Atutu will look at it.',
                $business->name,
            )],
        ]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function text(array $details, string $key, ?string $current): ?string
    {
        if (! array_key_exists($key, $details)) {
            return $current;
        }

        $value = trim((string) $details[$key]);

        return $value === '' ? null : $value;
    }
}
