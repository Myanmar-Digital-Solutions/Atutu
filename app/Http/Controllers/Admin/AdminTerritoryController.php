<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MiniApps\Models\Area;
use App\Modules\MiniApps\Models\Business;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Territory\Models\GeoDivision;
use App\Modules\Territory\Models\TerritoryAgent;
use App\Modules\Territory\Models\TerritoryBoundary;
use App\Modules\Territory\Models\TerritoryBusinessLink;
use App\Modules\Territory\Models\TerritoryChangeRequest;
use App\Modules\Territory\Services\TerritoryAgentService;
use App\Modules\Territory\Services\TerritoryBoundaryService;
use App\Modules\Territory\Services\TerritoryChangeRequestService;
use App\Modules\Territory\Support\GeoRing;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The territory desk: the ladder the country is cut into, who holds each rung, what
 * the fence around each rung looks like, and what the representatives are asking for.
 *
 * Four screens because the four questions an operator asks are different — what the
 * ladder looks like, who is on it, what is waiting for a decision, and where the
 * ground actually ends.
 */
class AdminTerritoryController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(
        private readonly TerritoryAgentService $agents,
        private readonly TerritoryBoundaryService $fences,
        private readonly TerritoryChangeRequestService $requests,
    ) {}

    public function divisions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $editing = null;

        if ($request->filled('edit')) {
            $editing = GeoDivision::query()->find($request->integer('edit'));
        }

        $rows = GeoDivision::query()
            ->withCount(['agents' => fn (Builder $query): Builder => $query->live()])
            ->with('parent')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('name_local', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->orderBy('level')
            ->orderBy('name')
            ->limit(400)
            ->get();

        $stats = [
            'total' => GeoDivision::query()->count(),
            'regions' => GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->count(),
            'districts' => GeoDivision::query()->level(GeoDivision::LEVEL_DISTRICT)->count(),
            'townships' => GeoDivision::query()->level(GeoDivision::LEVEL_TOWNSHIP)->count(),
            'bridged_areas' => Area::query()->whereNotNull('geo_division_id')->count(),
            'held' => GeoDivision::query()->whereIn('id', TerritoryAgent::query()->live()->pluck('territory_id'))->count(),
        ];

        return view('admin.territory.divisions', compact('rows', 'editing', 'search', 'stats') + [
            'regions' => GeoDivision::query()->level(GeoDivision::LEVEL_REGION)->orderBy('name')->get(),
            'districts' => GeoDivision::query()->level(GeoDivision::LEVEL_DISTRICT)->orderBy('name')->get(),
        ]);
    }

    public function storeDivision(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateDivision($request);

        $validated['slug'] = ($validated['slug'] ?? '') ?: GeoDivision::uniqueSlug($validated['name']);

        $division = GeoDivision::query()->create($validated);

        GeoDivision::forgetSubtreeCache();
        $audit->log('admin.geo_division_created', $request->user(), $division, ['slug' => $division->slug, 'level' => $division->level]);

        return redirect()
            ->route('admin.territory.divisions')
            ->with('status', $division->levelLabel().' "'.$division->name.'" created.');
    }

    public function updateDivision(Request $request, GeoDivision $division, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateDivision($request, $division);

        $validated['slug'] = ($validated['slug'] ?? '') ?: GeoDivision::uniqueSlug($validated['name'], $division->id);

        // A territory row is an appointment's ground and a merchant's filing
        // address, so it retires rather than disappears.
        if ($request->boolean('delete')) {
            return $this->retireDivision($request, $division, $audit);
        }

        $division->fill($validated)->save();

        GeoDivision::forgetSubtreeCache();
        $audit->log('admin.geo_division_updated', $request->user(), $division, ['slug' => $division->slug]);

        return redirect()
            ->route('admin.territory.divisions')
            ->with('status', 'Territory "'.$division->name.'" updated.');
    }

    public function toggleDivision(Request $request, GeoDivision $division, AuditLogger $audit): RedirectResponse
    {
        $division->forceFill(['is_active' => ! $division->is_active])->save();

        GeoDivision::forgetSubtreeCache();
        $audit->log('admin.geo_division_updated', $request->user(), $division, ['is_active' => $division->is_active]);

        return back()->with('status', 'Territory "'.$division->name.'" '.($division->is_active ? 'activated' : 'hidden').'.');
    }

    private function retireDivision(Request $request, GeoDivision $division, AuditLogger $audit): RedirectResponse
    {
        if ($division->children()->exists()) {
            return back()->withErrors(['division' => 'Move or remove the territories below "'.$division->name.'" first.']);
        }

        if ($division->agents()->live()->exists()) {
            return back()->withErrors(['division' => 'Suspend the agents holding "'.$division->name.'" first.']);
        }

        if (TerritoryBusinessLink::query()->ignoringTerritory()->forTerritory((int) $division->id)->exists()) {
            return back()->withErrors(['division' => 'Merchants are filed under "'.$division->name.'" — re-file them first.']);
        }

        $name = $division->name;

        $division->delete();

        GeoDivision::forgetSubtreeCache();
        $audit->log('admin.geo_division_deleted', $request->user(), null, ['name' => $name]);

        return redirect()->route('admin.territory.divisions')->with('status', 'Territory "'.$name.'" deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateDivision(Request $request, ?GeoDivision $division = null): array
    {
        $validated = $request->validate([
            'level' => ['required', Rule::in(GeoDivision::LEVELS)],
            'parent_id' => ['nullable', 'integer', Rule::exists('geo_divisions', 'id')],
            'kind' => ['nullable', Rule::in(array_keys(GeoDivision::KINDS))],
            'name' => ['required', 'string', 'max:160'],
            'name_local' => ['nullable', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:180', 'alpha_dash', Rule::unique('geo_divisions', 'slug')->ignore($division?->id)],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['parent_id'] = ($validated['parent_id'] ?? '') === '' ? null : (int) $validated['parent_id'];
        $validated['kind'] = ($validated['kind'] ?? '') === '' ? null : $validated['kind'];
        $validated['name_local'] = blank($validated['name_local'] ?? null) ? null : $validated['name_local'];
        $validated['position'] = (int) ($validated['position'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active', $division?->is_active ?? true);

        $this->guardParentage($validated, $division);

        return $validated;
    }

    /**
     * The ladder is only worth anything if a rung may not sit on a lower one, so
     * the level is checked against the parent rather than trusted from the form.
     *
     * @param  array<string, mixed>  $validated
     */
    private function guardParentage(array $validated, ?GeoDivision $division): void
    {
        $parentId = $validated['parent_id'];

        if ($parentId === null) {
            if ($validated['level'] !== GeoDivision::LEVEL_REGION) {
                throw ValidationException::withMessages([
                    'parent_id' => ['Only a region or state sits at the top of the ladder.'],
                ]);
            }

            return;
        }

        if ($division !== null && (int) $parentId === (int) $division->id) {
            throw ValidationException::withMessages([
                'parent_id' => ['A territory cannot be its own parent.'],
            ]);
        }

        $parent = GeoDivision::query()->find($parentId);

        // A township hangs on a district when one has been drawn and straight on the
        // region when it has not, because the snapshot ladder has no district rung
        // and an operator is entitled to appoint before they have drawn one.
        $allowed = match ($validated['level']) {
            GeoDivision::LEVEL_DISTRICT => [GeoDivision::LEVEL_REGION],
            GeoDivision::LEVEL_TOWNSHIP => [GeoDivision::LEVEL_REGION, GeoDivision::LEVEL_DISTRICT],
            default => [],
        };

        if ($parent === null || ! in_array($parent->level, $allowed, true)) {
            throw ValidationException::withMessages([
                'parent_id' => [sprintf(
                    '%s must sit under a %s, and this parent is a %s.',
                    GeoDivision::LEVEL_LABELS[$validated['level']],
                    implode(' or ', array_map(fn (string $level): string => GeoDivision::LEVEL_LABELS[$level], $allowed)) ?: 'nothing',
                    GeoDivision::LEVEL_LABELS[$parent->level] ?? $parent->level,
                )],
            ]);
        }

        if ($division !== null && in_array((int) $division->id, GeoDivision::subtreeIds([(int) $parentId]), true)) {
            throw ValidationException::withMessages([
                'parent_id' => ['That would hang a territory underneath itself.'],
            ]);
        }
    }

    public function agents(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', '');
        $editing = null;

        if ($request->filled('edit')) {
            $editing = TerritoryAgent::query()->find($request->integer('edit'));
        }

        $rows = TerritoryAgent::query()
            ->with(['user', 'territory', 'decider'])
            ->withCount('businessLinks')
            ->when($status !== '' && in_array($status, TerritoryAgent::STATUSES, true), fn (Builder $query) => $query->where('status', $status))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('user', fn (Builder $user): Builder => $user
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%"))
                        ->orWhereHas('territory', fn (Builder $territory): Builder => $territory
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('name_local', 'like', "%{$search}%"));
                });
            })
            ->latest('id')
            ->limit(200)
            ->get();

        $stats = [
            'active' => TerritoryAgent::query()->live()->count(),
            'exclusive' => TerritoryAgent::query()->live()->where('kind', TerritoryAgent::KIND_EXCLUSIVE)->count(),
            'pending' => TerritoryAgent::query()->where('status', TerritoryAgent::STATUS_PENDING)->count(),
            'territories' => TerritoryAgent::query()->live()->distinct()->count('territory_id'),
        ];

        return view('admin.territory.agents', compact('rows', 'editing', 'search', 'status', 'stats') + [
            // The person is found by name or phone before the appointment is made,
            // so an admin never types a user id they guessed.
            'candidates' => $this->candidateUsers($request),
            'territories' => GeoDivision::query()
                ->orderBy('level')
                ->orderBy('name')
                ->limit(400)
                ->get(['id', 'name', 'name_local', 'level', 'kind']),
        ]);
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function candidateUsers(Request $request): \Illuminate\Support\Collection
    {
        $wanted = trim((string) $request->query('who'));

        if ($wanted === '') {
            return User::query()->orderByDesc('id')->limit(12)->get(['id', 'name', 'phone', 'username']);
        }

        return User::query()
            ->where('name', 'like', "%{$wanted}%")
            ->orWhere('phone', 'like', "%{$wanted}%")
            ->orWhere('username', 'like', "%{$wanted}%")
            ->orderBy('name')
            ->limit(12)
            ->get(['id', 'name', 'phone', 'username']);
    }

    /**
     * Appointing from the console is the same decision as approving an application,
     * so it goes through the service and inherits its exclusivity guard. An admin
     * picking a taken township hears the same sentence the review queue would say.
     */
    public function appoint(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'territory_id' => ['required', 'integer', Rule::exists('geo_divisions', 'id')],
            'kind' => ['required', Rule::in(TerritoryAgent::KINDS)],
            'expires_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:280'],
        ]);

        $user = User::query()->findOrFail($validated['user_id']);
        $territory = GeoDivision::query()->findOrFail($validated['territory_id']);

        $agent = $this->agents->apply(
            $user,
            $territory,
            $validated['kind'],
            $validated['note'] ?? ('Appointed from the console by '.$request->user()?->displayName()),
        );

        $this->agents->approve(
            $agent,
            $request->user(),
            $validated['note'] ?? null,
            empty($validated['expires_at']) ? null : Carbon::parse($validated['expires_at']),
        );

        $audit->log('admin.territory_agent_appointed', $request->user(), $agent, [
            'agent_user_id' => $user->id,
            'territory_id' => $territory->id,
            'kind' => $agent->kind,
        ]);

        return redirect()
            ->route('admin.territory.agents')
            ->with('status', $user->displayName().' is now the '.($agent->isExclusive() ? 'exclusive' : 'associate').' representative for '.$territory->fullName().'.');
    }

    public function suspend(Request $request, TerritoryAgent $agent, AuditLogger $audit): RedirectResponse
    {
        $this->agents->suspend($agent, $request->user(), $this->reviewNote($request));

        $audit->log('admin.territory_agent_suspended', $request->user(), $agent, ['user_id' => $agent->user_id]);

        return back()->with('status', 'Appointment suspended; the territory is open again.');
    }

    public function reinstate(Request $request, TerritoryAgent $agent, AuditLogger $audit): RedirectResponse
    {
        $this->agents->reinstate($agent, $request->user(), $this->reviewNote($request));

        $audit->log('admin.territory_agent_reinstated', $request->user(), $agent, ['user_id' => $agent->user_id]);

        return back()->with('status', 'Appointment reinstated.');
    }

    public function applications(Request $request): View
    {
        $rows = TerritoryAgent::query()
            ->with(['user', 'territory'])
            ->whereIn('status', [TerritoryAgent::STATUS_PENDING, TerritoryAgent::STATUS_REJECTED])
            ->orderByRaw('case when status = ? then 0 else 1 end', [TerritoryAgent::STATUS_PENDING])
            ->latest('requested_at')
            ->limit(200)
            ->get();

        $stats = [
            'pending' => TerritoryAgent::query()->where('status', TerritoryAgent::STATUS_PENDING)->count(),
            'rejected' => TerritoryAgent::query()->where('status', TerritoryAgent::STATUS_REJECTED)->count(),
            'approved' => TerritoryAgent::query()->where('status', TerritoryAgent::STATUS_ACTIVE)->count(),
            'open_territories' => count($this->agents->openTerritories()),
        ];

        return view('admin.territory.applications', compact('rows', 'stats'));
    }

    public function approve(Request $request, TerritoryAgent $agent, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:280'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $this->agents->approve(
            $agent,
            $request->user(),
            $validated['note'] ?? null,
            empty($validated['expires_at']) ? null : Carbon::parse($validated['expires_at']),
        );

        $audit->log('admin.territory_agent_approved', $request->user(), $agent, [
            'user_id' => $agent->user_id,
            'territory_id' => $agent->territory_id,
        ]);

        return redirect()
            ->route('admin.territory.applications')
            ->with('status', $agent->user?->displayName().' appointed for '.$agent->territory?->fullName().'.');
    }

    public function reject(Request $request, TerritoryAgent $agent, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:280']]);

        $this->agents->reject($agent, $request->user(), $validated['note']);

        $audit->log('admin.territory_agent_rejected', $request->user(), $agent, ['user_id' => $agent->user_id]);

        return redirect()
            ->route('admin.territory.applications')
            ->with('status', 'Application rejected and the reason recorded.');
    }

    private function reviewNote(Request $request): ?string
    {
        $note = trim((string) $request->input('note'));

        // The form allows a longer sentence than the decision column holds, so the
        // stored answer is cut here instead of failing on strict MySQL.
        return $note === '' ? null : Str::limit($note, 280, '');
    }

    /**
     * The fence desk: which rungs have an outline, and the map a township's outline
     * is drawn on.
     *
     * Merchants of the territory are passed as points so the line can be drawn
     * against the thing it is supposed to enclose. A fence that looks right and
     * leaves forty shops outside it is the failure this screen exists to prevent.
     */
    public function boundaries(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $level = in_array((string) $request->query('level'), GeoDivision::LEVELS, true)
            ? (string) $request->query('level')
            : GeoDivision::LEVEL_TOWNSHIP;
        $source = (string) $request->query('source', '');

        $rows = GeoDivision::query()
            ->with('boundary')
            ->level($level)
            ->when($source === 'osm' || $source === 'drawn', fn (Builder $query): Builder => $query
                ->whereHas('boundary', fn (Builder $inner): Builder => $inner->where('source', $source)))
            ->when($source === 'none', fn (Builder $query): Builder => $query->whereDoesntHave('boundary'))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('name_local', 'like', "%{$search}%")
                        ->orWhere('slug', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->limit(200)
            ->get();

        $editing = $request->filled('edit')
            ? GeoDivision::query()->with(['boundary', 'parent'])->find($request->integer('edit'))
            : null;

        return view('admin.territory.boundaries', [
            'rows' => $rows,
            'editing' => $editing,
            'search' => $search,
            'level' => $level,
            'source' => $source,
            'stats' => $this->fences->stats() + ['missing' => GeoDivision::query()->active()->whereDoesntHave('boundary')->count()],
            'pending' => $editing === null ? [] : $this->territoryPoints($editing),
            'neighbours' => $editing === null ? [] : $this->neighbourRings($editing),
            'waiting' => $this->fences->withoutBoundary(8),
            'map' => [
                'tile' => (string) config('atutu.taxi.map.tile_url'),
                'attribution' => (string) config('atutu.taxi.map.tile_attribution'),
                'fallback' => (string) config('atutu.taxi.map.tile_fallback_url', ''),
                'fallbackAttribution' => (string) config('atutu.taxi.map.tile_fallback_attribution', ''),
                'maxZoom' => (int) config('atutu.taxi.map.max_zoom', 19),
                'lat' => (float) ($editing?->latitude ?: config('atutu.taxi.map.default_lat', 16.8409)),
                'lng' => (float) ($editing?->longitude ?: config('atutu.taxi.map.default_lng', 96.1735)),
            ],
        ]);
    }

    public function saveBoundary(Request $request, GeoDivision $division, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'ring' => ['required', 'string', 'max:400000'],
        ]);

        $decoded = json_decode($validated['ring'], true);

        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'ring' => ['The ring did not read as a list of [longitude, latitude] pairs.'],
            ]);
        }

        // GeoRing sets the vertex floor, closes the ring, and refuses a line that
        // encloses nothing, so a half-drawn fence never becomes somebody's boundary.
        $ring = GeoRing::normalise($decoded, 'ring');

        $previous = TerritoryBoundary::query()->where('territory_id', $division->id)->first();

        $boundary = $this->fences->put(
            $division,
            $ring,
            TerritoryBoundary::SOURCE_DRAWN,
            null,
            $request->user(),
        );

        $audit->log('admin.territory_boundary_drawn', $request->user(), $division, [
            'vertices' => $boundary->vertex_count,
            'area_km2' => $boundary->area_km2,
            'replaced' => $previous?->source,
        ]);

        return redirect()
            ->route('admin.territory.boundaries', ['edit' => $division->id, 'level' => $division->level])
            ->with('status', $division->name.' fence saved — '.$boundary->vertex_count.' corners, '.number_format((float) $boundary->area_km2, 1).' km².');
    }

    /**
     * Drop a drawn fence so the imported outline can be re-imported over the top.
     */
    public function clearBoundary(Request $request, GeoDivision $division, AuditLogger $audit): RedirectResponse
    {
        $boundary = TerritoryBoundary::query()->where('territory_id', $division->id)->first();

        if ($boundary === null) {
            return back()->withErrors(['boundary' => $division->name.' has no fence to remove.']);
        }

        $boundary->delete();

        GeoDivision::forgetSubtreeCache();
        $audit->log('admin.territory_boundary_cleared', $request->user(), $division, ['source' => $boundary->source]);

        return redirect()
            ->route('admin.territory.boundaries', ['level' => $division->level])
            ->with('status', $division->name.' fence removed. Run territory:import-boundaries to bring the outline back.');
    }

    /**
     * The change-request queue, branched by the reason that stopped the agent.
     *
     * The reason is the filter an operator actually wants: a hundred `seller_owned`
     * asks is one conversation about letting sellers edit their own listings, while
     * twenty `imported_field` asks is a bug in the snapshot. Grouped here, they are
     * two different jobs.
     */
    public function requests(Request $request): View
    {
        $status = in_array((string) $request->query('status'), array_keys(TerritoryChangeRequest::STATUS_LABELS), true)
            ? (string) $request->query('status')
            : TerritoryChangeRequest::STATUS_PENDING;
        $reason = (string) $request->query('reason', '');
        $entity = (string) $request->query('entity', '');
        $search = trim((string) $request->query('q'));

        $rows = TerritoryChangeRequest::query()
            ->with(['user', 'territory', 'agent.territory', 'decider'])
            ->when($status !== '', fn (Builder $query): Builder => $query->where('status', $status))
            ->when(isset(TerritoryChangeRequest::REASONS[$reason]), fn (Builder $query): Builder => $query->where('reason_code', $reason))
            ->when(in_array($entity, TerritoryChangeRequest::ENTITIES, true), fn (Builder $query): Builder => $query->where('entity_type', $entity))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $inner) use ($search): void {
                    $inner->where('entity_name', 'like', "%{$search}%")
                        ->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderByRaw('case when status = ? then 0 else 1 end', [TerritoryChangeRequest::STATUS_PENDING])
            ->orderByDesc('requested_at')
            ->limit(150)
            ->get();

        return view('admin.territory.requests', [
            'rows' => $rows,
            'status' => $status,
            'reason' => $reason,
            'entity' => $entity,
            'search' => $search,
            'stats' => [
                'pending' => TerritoryChangeRequest::query()->pending()->count(),
                'asking' => TerritoryChangeRequest::query()->where('status', TerritoryChangeRequest::STATUS_NEEDS_INFO)->count(),
                'to_carry' => TerritoryChangeRequest::query()
                    ->where('status', TerritoryChangeRequest::STATUS_APPROVED)
                    ->whereNull('applied_at')->count(),
                'week' => TerritoryChangeRequest::query()->where('requested_at', '>=', now()->subWeek())->count(),
            ],
            'reasons' => TerritoryChangeRequest::query()->pending()
                ->selectRaw('reason_code, count(*) as aggregate')
                ->groupBy('reason_code')
                ->pluck('aggregate', 'reason_code'),
        ]);
    }

    public function decideRequest(Request $request, TerritoryChangeRequest $change, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(TerritoryChangeRequest::DECISIONS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $decision = $validated['decision'];

        if ($decision === TerritoryChangeRequest::STATUS_REJECTED) {
            $request->validate(['note' => ['required', 'string', 'min:8', 'max:500']]);
        }

        $this->requests->decide($change, $request->user(), $decision, $this->reviewNote($request));

        $audit->log('admin.territory_request_'.$decision, $request->user(), $change, [
            'entity_type' => $change->entity_type,
            'entity_id' => $change->entity_id,
            'reason_code' => $change->reason_code,
        ]);

        return redirect()
            ->route('admin.territory.requests', ['status' => $change->status])
            ->with('status', $change->subjectLabel().' — '.$change->statusLabel().($change->applied_at !== null ? ' and applied.' : '.'));
    }

    /**
     * Carry out an approved removal. Separate from the decision because the agent was
     * refused precisely on the grounds that this cannot be undone.
     */
    public function carryOutRequest(Request $request, TerritoryChangeRequest $change, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'confirm' => ['required', Rule::in(['yes'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->requests->carryOut($change, $request->user(), $validated['note'] ?? null);

        $audit->log('admin.territory_request_applied', $request->user(), $change, [
            'entity_type' => $change->entity_type,
            'entity_id' => $change->entity_id,
        ]);

        return redirect()
            ->route('admin.territory.requests', ['status' => TerritoryChangeRequest::STATUS_APPROVED])
            ->with('status', $change->subjectLabel().' carried out.');
    }

    /**
     * The merchants this territory is supposed to enclose, as map points.
     *
     * Read through the same area bridge the console uses, and only where the listing
     * carries a coordinate — an unlocated shop cannot tell you whether the line is
     * wrong.
     *
     * @return list<array{lat: float, lng: float, name: string, id: int}>
     */
    private function territoryPoints(GeoDivision $division): array
    {
        $areaIds = Area::query()
            ->whereIn('geo_division_id', GeoDivision::subtreeIds([(int) $division->id]))
            ->pluck('id')
            ->all();

        if ($areaIds === []) {
            return [];
        }

        return Business::query()
            ->whereIn('area_id', $areaIds)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderByDesc('id')
            ->limit(400)
            ->get(['id', 'name', 'latitude', 'longitude'])
            ->map(fn ($business): array => [
                'id' => (int) $business->id,
                'name' => $business->name,
                'lat' => (float) $business->latitude,
                'lng' => (float) $business->longitude,
            ])
            ->all();
    }

    /**
     * The adjoining outlines, so a redrawn township can be matched to its neighbours
     * instead of leaving a strip of nobody's ground between them.
     *
     * @return list<array{name: string, source: string, ring: list<array{0: float, 1: float}>}>
     */
    private function neighbourRings(GeoDivision $division): array
    {
        $siblings = $division->parent_id === null
            ? GeoDivision::query()->level($division->level)->whereKeyNot($division->id)->limit(24)->get()
            : GeoDivision::query()->where('parent_id', $division->parent_id)->whereKeyNot($division->id)->limit(24)->get();

        $out = [];

        foreach (TerritoryBoundary::query()
            ->whereIn('territory_id', $siblings->pluck('id')->all() ?: [0])
            ->with('territory')
            ->get() as $boundary
        ) {
            $out[] = [
                'name' => (string) $boundary->territory?->name,
                'source' => $boundary->source,
                'ring' => $boundary->latLngRing(),
            ];
        }

        return $out;
    }
}
