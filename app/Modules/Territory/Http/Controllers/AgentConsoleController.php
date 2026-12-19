<?php

declare(strict_types=1);

namespace App\Modules\Territory\Http\Controllers;

use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBoundary;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use App\Modules\Territory\Models\TerritoryChangeRequest;
use App\Modules\Territory\Services\TerritoryAgentService;
use App\Modules\Territory\Services\TerritoryBoundaryService;
use App\Modules\Territory\Services\TerritoryBusinessLinkService;
use App\Modules\Territory\Services\TerritoryChangeRequestService;
use App\Modules\Territory\Support\TerritoryContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * What an exclusive representative actually does all day.
 *
 * Two views of the same ground, and the difference between them is the point: the
 * territory is everything inside it, which the agent reads, and the book is what the
 * agent is answerable for, which they write. A township's listings never become the
 * agent's to edit, because the listing belongs to the shop — so the console offers an
 * ask instead of a form, and the ask carries the reason the write was refused.
 */
class AgentConsoleController extends Controller
{
    public function __construct(
        private readonly TerritoryContext $context,
        private readonly TerritoryAgentService $applications,
        private readonly TerritoryBusinessLinkService $links,
        private readonly TerritoryBoundaryService $fences,
        private readonly TerritoryChangeRequestService $asks,
    ) {}

    public function apply(Request $request): View
    {
        $search = trim((string) $request->query('q'));

        $open = $this->applications->openTerritories($search);
        $mine = TerritoryAgent::query()
            ->with('territory')
            ->forUser((int) $request->user()->id)
            ->latest('id')
            ->get();

        return view('territory.apply', [
            'open' => $open,
            'mine' => $mine,
            'search' => $search,
            'selected' => $request->integer('territory') ?: null,
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'territory_id' => ['required', 'integer', Rule::exists('geo_divisions', 'id')],
            'kind' => ['required', Rule::in(TerritoryAgent::KINDS)],
            'note' => ['required', 'string', 'min:12', 'max:280'],
        ]);

        $territory = GeoDivision::query()->findOrFail($validated['territory_id']);

        $agent = $this->applications->apply(
            $request->user(),
            $territory,
            $validated['kind'],
            $validated['note'],
        );

        return redirect()
            ->route('agent.apply')
            ->with('status', $agent->isExclusive()
                ? 'Your request to represent '.$territory->fullName().' is with Atutu for review.'
                : 'Your request to work '.$territory->fullName().' as an associate is with Atutu for review.');
    }

    public function dashboard(): View
    {
        $seat = $this->context->seat();
        $territory = $seat->territory;

        return view('territory.dashboard', [
            'seat' => $seat,
            'territory' => $territory,
            'seats' => TerritoryAgent::liveSeatsFor((int) $seat->user_id),
            'stats' => $this->coverageStats($seat),
            'recent' => $this->bookQuery()->latest('id')->limit(6)->get(),
        ]);
    }

    public function territory(Request $request): View
    {
        $seat = $this->context->seat();
        $search = trim((string) $request->query('q'));

        $query = $this->territoryBusinesses($seat)
            ->with(['area.geoDivision', 'vendors'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('address', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('rating');

        return view('territory.territory', [
            'seat' => $seat,
            'territory' => $seat->territory,
            'businesses' => $query->paginate(24)->withQueryString(),
            'search' => $search,
            'filed' => $this->filedBusinessIds($seat),
        ]);
    }

    public function book(Request $request): View
    {
        $seat = $this->context->seat();
        $search = trim((string) $request->query('q'));
        $role = (string) $request->query('role', '');

        $links = $this->bookQuery()
            ->with(['business.area.geoDivision', 'territory'])
            ->when(in_array($role, TerritoryBusinessLink::ROLES, true), fn (Builder $query) => $query->role($role))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->whereHas('business', fn (Builder $business): Builder => $business
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"));
            })
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        $editing = $request->filled('edit')
            ? $this->ownedLink((int) $request->integer('edit'))
            : null;

        return view('territory.book', [
            'seat' => $seat,
            'links' => $links,
            'editing' => $editing,
            'adding' => $request->integer('add') ?: null,
            'search' => $search,
            'role' => $role,
            'suggested' => $this->suggestedMerchants($seat, $request->integer('add') ?: null),
        ]);
    }

    public function record(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'business_id' => ['required', 'integer', Rule::exists('businesses', 'id')],
            'role' => ['required', Rule::in(TerritoryBusinessLink::ROLES)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $business = Business::query()->withTrashed()->findOrFail($validated['business_id']);

        $link = $this->links->record(
            $this->context->seat(),
            $business,
            $validated['role'],
            array_intersect_key($validated, array_flip(['contact_name', 'contact_phone', 'note'])),
        );

        return redirect()
            ->route('agent.book')
            ->with('status', $business->name.' added to your book as '.$link->role.'.');
    }

    public function revise(Request $request, TerritoryBusinessLink $link): RedirectResponse
    {
        $owned = $this->ownedLink((int) $link->id);

        $validated = $request->validate([
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', Rule::in(TerritoryBusinessLink::STATUSES)],
        ]);

        // Blank means cleared only for the fields this form posts; a drawer editing
        // the note must not wipe the phone number beside it.
        $posted = array_intersect_key($validated, array_flip(['contact_name', 'contact_phone', 'note', 'status']));

        $this->links->revise($owned, $posted);

        return back()->with('status', 'Saved.');
    }

    public function archive(TerritoryBusinessLink $link): RedirectResponse
    {
        $owned = $this->ownedLink((int) $link->id);

        $owned->forceFill(['status' => TerritoryBusinessLink::STATUS_ARCHIVED])->save();

        return back()->with('status', 'Archived. The merchant stays on the territory, off your book.');
    }

    /**
     * The fence, and what it leaves out.
     *
     * An agent whose township has no outline still governs by the subtree rule, so
     * the screen says so instead of showing an empty map; and once an outline exists,
     * the useful thing to show is the merchants the line does not reach — those are
     * the ones that will be refused as outside the ground, and the reason to ask for
     * a re-file rather than a fight.
     */
    public function fence(Request $request): View
    {
        $seat = $this->context->seat();
        $ids = $seat->visibleTerritoryIds();

        $rings = TerritoryBoundary::query()
            ->active()
            ->whereIn('territory_id', $ids ?: [0])
            ->with('territory')
            ->limit(120)
            ->get();

        $merchants = $this->territoryBusinesses($seat)
            ->with('area.geoDivision')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('name')
            ->limit(600)
            ->get();

        $hasFence = $this->fences->seatHasFence($seat);
        $points = [];
        $outside = [];
        $inside = 0;

        foreach ($merchants as $business) {
            $covered = $hasFence && $this->fences->coversSeat($seat, (float) $business->latitude, (float) $business->longitude);

            $row = [
                'id' => (int) $business->id,
                'name' => $business->name,
                'lat' => (float) $business->latitude,
                'lng' => (float) $business->longitude,
                'inside' => $covered,
                'area' => $business->area?->name,
            ];

            $points[] = $row;

            if ($covered) {
                $inside++;
            } else {
                $outside[] = $business;
            }
        }

        return view('territory.fence', [
            'seat' => $seat,
            'territory' => $seat->territory,
            'hasFence' => $hasFence,
            'map' => [
                'tile' => (string) config('atutu.taxi.map.tile_url'),
                'attribution' => (string) config('atutu.taxi.map.tile_attribution'),
                'fallback' => (string) config('atutu.taxi.map.tile_fallback_url', ''),
                'fallbackAttribution' => (string) config('atutu.taxi.map.tile_fallback_attribution', ''),
                'maxZoom' => (int) config('atutu.taxi.map.max_zoom', 19),
                'lat' => (float) ($seat->territory?->latitude ?: config('atutu.taxi.map.default_lat', 16.8409)),
                'lng' => (float) ($seat->territory?->longitude ?: config('atutu.taxi.map.default_lng', 96.1735)),
            ],
            'rings' => $rings->map(fn (TerritoryBoundary $boundary): array => [
                'name' => (string) $boundary->territory?->name,
                'source' => $boundary->sourceLabel(),
                'level' => (string) $boundary->territory?->level,
                'ring' => $boundary->latLngRing(),
            ])->all(),
            'points' => $points,
            'outside' => $outside,
            'stats' => [
                'merchants' => count($points),
                'inside' => $inside,
                'outside' => $hasFence ? count($outside) : 0,
                'fences' => $rings->count(),
            ],
            'open' => TerritoryChangeRequest::query()
                ->where('user_id', $seat->user_id)
                ->pending()
                ->count(),
        ]);
    }

    /**
     * The agent's own asks, and the form that files a new one.
     *
     * Arriving from a merchant row carries the record with it, so the person who was
     * just refused does not have to describe the refusal again.
     */
    public function requests(Request $request): View
    {
        $seat = $this->context->seat();

        $rows = TerritoryChangeRequest::query()
            ->with(['territory', 'decider'])
            ->where('user_id', $seat->user_id)
            ->orderByRaw('case when status = ? then 0 else 1 end', [TerritoryChangeRequest::STATUS_PENDING])
            ->latest('id')
            ->limit(120)
            ->get();

        $target = null;
        $targetType = TerritoryChangeRequest::ENTITY_BUSINESS;

        if ($request->filled('business')) {
            $target = Business::query()
                ->withTrashed()
                ->with(['area.geoDivision'])
                ->find($request->integer('business'));
        } elseif ($request->filled('area')) {
            $targetType = TerritoryChangeRequest::ENTITY_AREA;
            $target = Area::query()->with('geoDivision')->find($request->integer('area'));
        }

        return view('territory.requests', [
            'seat' => $seat,
            'rows' => $rows,
            'target' => $target,
            'targetType' => $targetType,
            'areas' => Area::query()
                ->whereIn('geo_division_id', $seat->visibleTerritoryIds() ?: [0])
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name', 'geo_division_id']),
            'territories' => GeoDivision::query()
                ->whereIn('id', $seat->visibleTerritoryIds() ?: [0])
                ->orderBy('level')
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name', 'name_local', 'level']),
            'reasons' => $this->askableReasons(),
            'open' => $rows->filter->isPending()->count(),
        ]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $seat = $this->context->seat();

        $validated = $request->validate([
            'entity_type' => ['required', Rule::in([TerritoryChangeRequest::ENTITY_BUSINESS, TerritoryChangeRequest::ENTITY_AREA])],
            'entity_id' => ['required', 'integer'],
            'action' => ['required', Rule::in([
                TerritoryChangeRequest::ACTION_EDIT,
                TerritoryChangeRequest::ACTION_DELETE,
                TerritoryChangeRequest::ACTION_MOVE,
            ])],
            'reason_code' => ['required', Rule::in(array_keys($this->askableReasons()))],
            'note' => ['required', 'string', 'min:12', 'max:500'],
            'name' => ['nullable', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'area_id' => ['nullable', 'integer', Rule::exists('areas', 'id')],
            'geo_division_id' => ['nullable', 'integer', Rule::exists('geo_divisions', 'id')],
        ]);

        $model = $validated['entity_type'] === TerritoryChangeRequest::ENTITY_BUSINESS ? Business::class : Area::class;
        $record = $model::query()->find($validated['entity_id']);

        if (! $record instanceof Model) {
            throw ValidationException::withMessages(['entity_id' => ['That record is not on the platform.']]);
        }

        $this->guardAskable($seat, $record, $validated);

        $proposed = array_filter(
            array_intersect_key($validated, array_flip(['name', 'phone', 'address', 'latitude', 'longitude', 'area_id', 'geo_division_id'])),
            fn ($value): bool => $value !== null && $value !== ''
        );

        $ask = $this->asks->file(
            $request->user(),
            $seat,
            $validated['entity_type'],
            (int) $record->id,
            $validated['action'],
            $validated['reason_code'],
            $validated['note'],
            $proposed,
        );

        return redirect()
            ->route('agent.requests')
            ->with('status', 'Request #'.$ask->id.' is with Atutu. You will see the answer here.');
    }

    public function withdraw(Request $request, TerritoryChangeRequest $change): RedirectResponse
    {
        $this->asks->withdraw($change, $request->user());

        return back()->with('status', 'Request withdrawn.');
    }

    /**
     * The reasons a representative can raise themselves. The rest of the catalogue is
     * what the platform says when it stops a write — a refused territory rename is not
     * something a person chooses to file — so the form offers only the ones that
     * describe a thing the agent can actually have noticed.
     *
     * @return array<string, array{label: string, local: string, what: string}>
     */
    private function askableReasons(): array
    {
        $codes = [
            'seller_owned',
            'platform_owned',
            'imported_field',
            'outside_fence',
            'merchants_filed',
            'needs_second_pair',
        ];

        return collect($codes)
            ->mapWithKeys(fn (string $code): array => [$code => TerritoryChangeRequest::reason($code)])
            ->all();
    }

    /**
     * An ask has to be about ground this person can reach, or about a record they are
     * asking to bring onto it. Without that, the queue would be every representative
     * editing every shop in the country.
     *
     * @param  array<string, mixed>  $validated
     */
    private function guardAskable(TerritoryAgent $seat, Model $record, array $validated): void
    {
        $ground = $seat->visibleTerritoryIds();

        if ($record instanceof Business) {
            $territoryId = (int) ($record->area?->geo_division_id ?? 0);
            $wanted = isset($validated['area_id']) ? $this->areaTerritoryId((int) $validated['area_id']) : null;

            if (in_array($territoryId, $ground, true) || ($wanted !== null && in_array($wanted, $ground, true))) {
                return;
            }
        }

        if ($record instanceof Area) {
            $wanted = isset($validated['geo_division_id']) ? (int) $validated['geo_division_id'] : null;

            if (in_array((int) $record->geo_division_id, $ground, true) || ($wanted !== null && in_array($wanted, $ground, true))) {
                return;
            }
        }

        throw ValidationException::withMessages([
            'entity_id' => ['This is outside the ground you represent, so Atutu will not take a request about it.'],
        ]);
    }

    private function areaTerritoryId(int $areaId): ?int
    {
        $area = Area::query()->find($areaId);

        return $area === null ? null : (int) $area->geo_division_id;
    }

    /**
     * A route-bound link is inside the caller's ground thanks to the global scope,
     * but ground is shared: an associate working the same township must not reach
     * another agent's note about a merchant. Ownership is checked on the seat.
     */
    private function ownedLink(int $linkId): TerritoryBusinessLink
    {
        return TerritoryBusinessLink::query()
            ->mine($this->context->agentId())
            ->findOrFail($linkId);
    }

    private function bookQuery(): Builder
    {
        return TerritoryBusinessLink::query()
            ->mine($this->context->agentId())
            ->where('status', TerritoryBusinessLink::STATUS_ACTIVE);
    }

    /**
     * Every listing on the agent's ground, read through the area bridge rather than
     * a second copy of the address, so the directory stays the single source of
     * where a shop is.
     */
    private function territoryBusinesses(TerritoryAgent $seat): Builder
    {
        $areaIds = Area::query()
            ->whereIn('geo_division_id', $seat->visibleTerritoryIds())
            ->pluck('id')
            ->all();

        return Business::query()
            ->active()
            ->whereIn('area_id', $areaIds ?: [0]);
    }

    /**
     * @return array<int, true>
     */
    private function filedBusinessIds(TerritoryAgent $seat): array
    {
        return TerritoryBusinessLink::query()
            ->mine((int) $seat->id)
            ->where('status', TerritoryBusinessLink::STATUS_ACTIVE)
            ->pluck('business_id')
            ->mapWithKeys(fn (int $id): array => [$id => true])
            ->all();
    }

    /**
     * Merchants sitting on the agent's ground that nobody has taken responsibility
     * for yet — the short list that makes the console worth opening.
     *
     * A merchant passed in from the territory page is always offered, even when it
     * falls outside the first page of suggestions, so arriving here with "Add" on a
     * row never lands on a form that cannot see the row.
     *
     * @return list<Business>
     */
    private function suggestedMerchants(TerritoryAgent $seat, ?int $pinned = null): array
    {
        $filed = TerritoryBusinessLink::query()->pluck('business_id')->all();

        $rows = $this->territoryBusinesses($seat)
            ->whereNotIn('id', $filed ?: [0])
            ->limit(40)
            ->get();

        if ($pinned !== null && ! $rows->contains('id', $pinned)) {
            $extra = Business::query()->withTrashed()->find($pinned);

            if ($extra !== null) {
                $rows = $rows->prepend($extra);
            }
        }

        return $rows->values()->all();
    }

    /**
     * @return array<string, int>
     */
    private function coverageStats(TerritoryAgent $seat): array
    {
        return [
            'townships' => count($seat->visibleTerritoryIds()),
            'merchants' => $this->territoryBusinesses($seat)->count(),
            'mine' => TerritoryBusinessLink::query()->mine((int) $seat->id)
                ->where('status', TerritoryBusinessLink::STATUS_ACTIVE)->count(),
            'verified' => TerritoryBusinessLink::query()->mine((int) $seat->id)
                ->role(TerritoryBusinessLink::ROLE_VERIFIED)->count(),
        ];
    }
}
