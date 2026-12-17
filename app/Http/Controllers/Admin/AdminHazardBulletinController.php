<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Weather\Models\HazardBulletin;
use App\Modules\Weather\Support\HazardAlert;
use App\Modules\Weather\Support\HazardCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Operator-published hazard bulletins — the hazards with no machine feed.
 *
 * Volcano, dam, industrial and official-warning text lands here so the merged
 * disaster report can cover the slow, human-announced disasters too.
 */
class AdminHazardBulletinController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $filters = [
            'q' => trim((string) $request->query('q')),
            'hazard' => (string) $request->query('hazard', ''),
            'state' => (string) $request->query('state', 'all'),
        ];

        if (! in_array($filters['hazard'], HazardCatalog::keys(), true)) {
            $filters['hazard'] = '';
        }

        if (! in_array($filters['state'], ['all', 'live', 'scheduled', 'expired', 'hidden'], true)) {
            $filters['state'] = 'all';
        }

        $bulletins = HazardBulletin::query()
            ->when($filters['q'] !== '', fn (Builder $query) => $query->search($filters['q']))
            ->when($filters['hazard'] !== '', fn (Builder $query) => $query->where('hazard', $filters['hazard']))
            ->when($filters['state'] === 'live', fn (Builder $query) => $query->activeNow())
            ->when($filters['state'] === 'scheduled', fn (Builder $query) => $query->where('is_active', true)->where('published_at', '>', now()))
            ->when($filters['state'] === 'expired', fn (Builder $query) => $query->whereNotNull('expires_at')->where('expires_at', '<=', now()))
            ->when($filters['state'] === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->orderByDesc('published_at')
            ->paginate(100)
            ->withQueryString();

        return view('admin.weather.bulletins', [
            'bulletins' => $bulletins,
            'editing' => $request->filled('edit_bulletin')
                ? HazardBulletin::query()->find($request->integer('edit_bulletin'))
                : null,
            'filters' => $filters,
            'hazards' => collect(HazardCatalog::all())
                ->map(fn (array $hazard, string $key) => ['key' => $key] + $hazard)
                ->values(),
            'severities' => [HazardAlert::DANGER, HazardAlert::WARNING, HazardAlert::WATCH],
            'stats' => [
                'total' => HazardBulletin::query()->count(),
                'live' => HazardBulletin::query()->activeNow()->count(),
                'geo' => HazardBulletin::query()->activeNow()->whereNotNull('lat')->count(),
                'hidden' => HazardBulletin::query()->where('is_active', false)->count(),
            ],
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $bulletin = HazardBulletin::query()->create($this->validated($request) + ['created_by' => $request->user()?->id]);

        $audit->log('admin.hazard_bulletin_created', $request->user(), $bulletin, ['hazard' => $bulletin->hazard]);

        return redirect()
            ->route('admin.weather.bulletins')
            ->with('status', 'Bulletin "'.$bulletin->title.'" published to the disaster report.');
    }

    public function update(Request $request, HazardBulletin $bulletin, AuditLogger $audit): RedirectResponse
    {
        $bulletin->fill($this->validated($request, $bulletin))->save();

        $audit->log('admin.hazard_bulletin_updated', $request->user(), $bulletin, ['hazard' => $bulletin->hazard]);

        return redirect()
            ->route('admin.weather.bulletins')
            ->with('status', 'Bulletin updated.');
    }

    public function toggle(Request $request, HazardBulletin $bulletin, AuditLogger $audit): RedirectResponse
    {
        $bulletin->forceFill(['is_active' => ! $bulletin->is_active])->save();

        $audit->log('admin.hazard_bulletin_updated', $request->user(), $bulletin, ['is_active' => $bulletin->is_active]);

        return back()->with('status', 'Bulletin '.($bulletin->is_active ? 'visible' : 'hidden').'.');
    }

    public function destroy(Request $request, HazardBulletin $bulletin, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.hazard_bulletin_deleted', $request->user(), $bulletin, ['title' => $bulletin->title]);
        $bulletin->delete();

        return back()->with('status', 'Bulletin deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?HazardBulletin $bulletin = null): array
    {
        $validated = $request->validate([
            'hazard' => ['required', Rule::in(HazardCatalog::keys())],
            'severity' => ['required', Rule::in([HazardAlert::DANGER, HazardAlert::WARNING, HazardAlert::WATCH])],
            'title' => ['required', 'string', 'max:180'],
            'title_myanmar' => ['nullable', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:5000'],
            'body_myanmar' => ['nullable', 'string', 'max:5000'],
            'advice' => ['nullable', 'string', 'max:4000'],
            'place' => ['nullable', 'string', 'max:160'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', Rule::requiredIf(fn () => $request->filled('lat'))],
            'radius_km' => ['nullable', 'integer', 'min:0', 'max:'.HazardBulletin::MAX_RANGE_KM, Rule::requiredIf(fn () => $request->filled('lat'))],
            'source_name' => ['required', 'string', 'max:140'],
            'source_url' => ['nullable', 'url', 'max:400'],
            'published_at' => ['required', 'date'],
            'expires_at' => ['nullable', 'date', 'after:published_at'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['advice'] = $this->lines((string) ($validated['advice'] ?? ''));
        $validated['title_myanmar'] = ($validated['title_myanmar'] ?? '') ?: null;
        $validated['body_myanmar'] = ($validated['body_myanmar'] ?? '') ?: null;
        $validated['source_url'] = ($validated['source_url'] ?? '') ?: null;
        $validated['is_active'] = $request->boolean('is_active');

        return $validated;
    }

    /**
     * @return list<string>
     */
    private function lines(string $value): array
    {
        return collect(preg_split('/\r\n|\r|\n/', $value) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter()
            ->values()
            ->all();
    }
}
