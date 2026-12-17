<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\PublicServices\Models\PublicService;
use App\Modules\PublicServices\Models\PublicServiceOffice;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminPublicServicesController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $filters = [
            'q' => trim((string) $request->query('q')),
            'category' => (string) $request->query('category', ''),
            'state' => (string) $request->query('state', 'all'),
            'city' => (string) $request->query('city', ''),
        ];

        if (! array_key_exists($filters['category'], PublicService::CATEGORIES)) {
            $filters['category'] = '';
        }
        if (! in_array($filters['state'], ['all', 'active', 'hidden'], true)) {
            $filters['state'] = 'all';
        }

        $services = PublicService::query()
            ->with('office')
            ->when($filters['q'] !== '', fn (Builder $query) => $query->search($filters['q']))
            ->when($filters['category'] !== '', fn (Builder $query) => $query->where('category', $filters['category']))
            ->when($filters['state'] === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($filters['state'] === 'hidden', fn (Builder $query) => $query->where('is_active', false))
            ->when($filters['city'] !== '', fn (Builder $query) => $query->whereHas('office', fn (Builder $office) => $office->where('city', $filters['city'])))
            ->orderByDesc('is_featured')
            ->orderBy('name')
            ->paginate(100)
            ->withQueryString();

        $editingService = $request->filled('edit_service')
            ? PublicService::query()->find($request->integer('edit_service'))
            : null;
        $editingOffice = $request->filled('edit_office')
            ? PublicServiceOffice::query()->find($request->integer('edit_office'))
            : null;

        $offices = PublicServiceOffice::query()
            ->withCount(['services' => fn (Builder $query) => $query->where('is_active', true)])
            ->orderBy('city')
            ->orderBy('name')
            ->get();

        $categoryCounts = PublicService::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category');

        $stats = [
            'services' => PublicService::query()->count(),
            'active' => PublicService::query()->where('is_active', true)->count(),
            'featured' => PublicService::query()->where('is_featured', true)->count(),
            'offices' => PublicServiceOffice::query()->count(),
            'free' => PublicService::query()->where('is_active', true)->where('fee', 0)->count(),
        ];

        $categories = collect(PublicService::CATEGORIES)
            ->map(fn (string $label, string $key) => [
                'key' => $key,
                'label' => $label,
                'count' => (int) ($categoryCounts[$key] ?? 0),
            ])
            ->values();

        $cities = PublicServiceOffice::query()->orderBy('city')->distinct()->pluck('city')->values();

        return view('admin.public-services.index', compact(
            'services',
            'offices',
            'editingService',
            'editingOffice',
            'filters',
            'stats',
            'categories',
            'cities',
        ));
    }

    public function storeService(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateService($request);

        $service = PublicService::query()->create($validated);

        $audit->log('admin.public_service_created', $request->user(), $service, ['slug' => $service->slug]);

        return redirect()
            ->route('admin.public-services.index')
            ->with('status', 'Service "'.$service->name.'" created.');
    }

    public function updateService(Request $request, PublicService $service, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateService($request, $service);

        $service->fill($validated)->save();

        $audit->log('admin.public_service_updated', $request->user(), $service, ['slug' => $service->slug]);

        return redirect()
            ->route('admin.public-services.index')
            ->with('status', 'Service "'.$service->name.'" updated.');
    }

    public function toggleService(Request $request, PublicService $service, AuditLogger $audit): RedirectResponse
    {
        $service->forceFill(['is_active' => ! $service->is_active])->save();

        $audit->log('admin.public_service_updated', $request->user(), $service, ['is_active' => $service->is_active]);

        return back()->with('status', 'Service "'.$service->name.'" '.($service->is_active ? 'published' : 'hidden').'.');
    }

    public function destroyService(Request $request, PublicService $service, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.public_service_deleted', $request->user(), $service, ['slug' => $service->slug]);
        $service->delete();

        return back()->with('status', 'Service deleted.');
    }

    public function storeOffice(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateOffice($request);

        $office = PublicServiceOffice::query()->create($validated);

        $audit->log('admin.public_service_office_created', $request->user(), $office, ['slug' => $office->slug]);

        return redirect()
            ->route('admin.public-services.index')
            ->with('status', 'Office "'.$office->name.'" created.');
    }

    public function updateOffice(Request $request, PublicServiceOffice $office, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validateOffice($request, $office);

        $office->fill($validated)->save();

        $audit->log('admin.public_service_office_updated', $request->user(), $office, ['slug' => $office->slug]);

        return redirect()
            ->route('admin.public-services.index')
            ->with('status', 'Office "'.$office->name.'" updated.');
    }

    public function destroyOffice(Request $request, PublicServiceOffice $office, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.public_service_office_deleted', $request->user(), $office, ['slug' => $office->slug]);
        $office->delete();

        return back()->with('status', 'Office deleted. Its services now have no office assigned.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $audit->log('admin.public_services_exported', $request->user());

        $services = PublicService::query()
            ->with('office')
            ->orderBy('name')
            ->get();

        return $this->csvDownload(
            'public-services-'.now()->format('Ymd-His').'.csv',
            ['Slug', 'Name', 'Name (Myanmar)', 'Category', 'Fee', 'Fee note', 'Processing time', 'Office', 'City', 'Phone', 'Website', 'Featured', 'Active'],
            $services->map(fn (PublicService $service) => [
                $service->slug,
                $service->name,
                $service->name_myanmar,
                $service->categoryLabel(),
                $service->fee,
                $service->fee_note,
                $service->processing_time,
                $service->office?->name,
                $service->office?->city,
                $service->phone,
                $service->website,
                $service->is_featured ? 'yes' : 'no',
                $service->is_active ? 'yes' : 'no',
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateService(Request $request, ?PublicService $service = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:100', 'alpha_dash', Rule::unique('public_services', 'slug')->ignore($service?->id)],
            'name_myanmar' => ['nullable', 'string', 'max:255'],
            'category' => ['required', Rule::in(array_keys(PublicService::CATEGORIES))],
            'summary' => ['required', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'fee' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'fee_note' => ['nullable', 'string', 'max:120'],
            'processing_time' => ['nullable', 'string', 'max:120'],
            'required_documents' => ['nullable', 'string', 'max:5000'],
            'steps' => ['nullable', 'string', 'max:10000'],
            'office_id' => ['nullable', 'integer', Rule::exists('public_service_offices', 'id')],
            'phone' => ['nullable', 'string', 'max:60'],
            'website' => ['nullable', 'url', 'max:255'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(PublicService::class, $validated['name']);
        $validated['required_documents'] = $this->lines((string) ($validated['required_documents'] ?? ''));
        $validated['steps'] = $this->steps((string) ($validated['steps'] ?? ''));
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['is_active'] = $request->boolean('is_active');

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateOffice(Request $request, ?PublicServiceOffice $office = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:80', 'alpha_dash', Rule::unique('public_service_offices', 'slug')->ignore($office?->id)],
            'name_myanmar' => ['nullable', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:255'],
            'township' => ['nullable', 'string', 'max:80'],
            'city' => ['required', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:60'],
            'opening_hours' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $validated['slug'] = ($validated['slug'] ?? '') ?: $this->uniqueSlug(PublicServiceOffice::class, $validated['name']);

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

    /**
     * @return list<array{title: string, detail: string}>
     */
    private function steps(string $value): array
    {
        return collect(preg_split('/\r\n|\r|\n/', $value) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter()
            ->map(function (string $line): array {
                [$title, $detail] = array_pad(explode('|', $line, 2), 2, '');

                return ['title' => trim($title), 'detail' => trim($detail)];
            })
            ->filter(fn (array $step) => $step['title'] !== '')
            ->values()
            ->all();
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function uniqueSlug(string $model, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name) ?: 'service';
        $slug = $base;
        $suffix = 2;

        while ($model::query()->where('slug', $slug)->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
