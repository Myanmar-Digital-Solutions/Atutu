<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireProfession;
use App\Modules\HireMe\Models\HireProfile;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminHireProfessionController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');

        $professions = HireProfession::query()
            ->withCount(['profiles', 'serviceRequests'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('code', 'like', '%'.$search.'%')
                        ->orWhere('name_en', 'like', '%'.$search.'%')
                        ->orWhere('name_mm', 'like', '%'.$search.'%')
                        ->orWhere('group', 'like', '%'.$search.'%');
                });
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'hidden', fn ($query) => $query->where('is_active', false))
            ->ordered()
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => HireProfession::query()->count(),
            'active' => HireProfession::query()->where('is_active', true)->count(),
            'hidden' => HireProfession::query()->where('is_active', false)->count(),
            'licensed' => HireProfession::query()->where('requires_license', true)->count(),
            'profiles' => HireProfile::query()->count(),
            'requests' => HireServiceRequest::query()->count(),
        ];

        return view('admin.hireme.professions.index', compact('professions', 'stats', 'search', 'status'));
    }

    public function create(): View
    {
        return view('admin.hireme.professions.form', [
            'profession' => new HireProfession([
                'is_active' => true,
                'sort_order' => (int) HireProfession::query()->max('sort_order') + 10,
            ]),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $this->validated($request);

        $profession = HireProfession::query()->create([
            'code' => $this->normalizeCode($validated['code'] ?? $validated['name_en']),
            'name_en' => $validated['name_en'],
            'name_mm' => $validated['name_mm'] ?? null,
            'icon' => $validated['icon'] ?? null,
            'group' => $validated['group'] ?? null,
            'description' => $validated['description'] ?? null,
            'requires_license' => $request->boolean('requires_license'),
            'commission_bps' => $this->commissionBps($validated['commission_percent'] ?? null),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ]);

        $audit->log('admin.hire_profession_created', $request->user(), $profession, [
            'code' => $profession->code,
        ]);

        return redirect()
            ->route('admin.hireme.professions.index')
            ->with('status', $profession->name_en.' is now available in the HireMe! profession picker.');
    }

    public function edit(HireProfession $profession): View
    {
        return view('admin.hireme.professions.form', compact('profession'));
    }

    public function update(
        Request $request,
        HireProfession $profession,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $this->validated($request, $profession);
        $before = $profession->only([
            'name_en', 'name_mm', 'icon', 'group', 'requires_license', 'commission_bps', 'is_active',
        ]);

        $profession->forceFill([
            'name_en' => $validated['name_en'],
            'name_mm' => $validated['name_mm'] ?? null,
            'icon' => $validated['icon'] ?? null,
            'group' => $validated['group'] ?? null,
            'description' => $validated['description'] ?? null,
            'requires_license' => $request->boolean('requires_license'),
            'commission_bps' => $this->commissionBps($validated['commission_percent'] ?? null),
            'sort_order' => (int) ($validated['sort_order'] ?? $profession->sort_order),
            'is_active' => $request->boolean('is_active'),
        ])->save();

        $audit->log('admin.hire_profession_updated', $request->user(), $profession, [
            'before' => $before,
            'after' => $profession->only([
                'name_en', 'name_mm', 'icon', 'group', 'requires_license', 'commission_bps', 'is_active',
            ]),
        ]);

        return redirect()
            ->route('admin.hireme.professions.index')
            ->with('status', $profession->name_en.' updated. The mobile app reads this list from the API.');
    }

    public function toggle(Request $request, HireProfession $profession, AuditLogger $audit): RedirectResponse
    {
        $profession->forceFill(['is_active' => ! $profession->is_active])->save();

        $audit->log('admin.hire_profession_toggled', $request->user(), $profession, [
            'is_active' => $profession->is_active,
        ]);

        return redirect()
            ->route('admin.hireme.professions.index')
            ->with('status', $profession->is_active
                ? $profession->name_en.' is visible to professionals and customers.'
                : $profession->name_en.' is hidden from new profiles and requests.');
    }

    public function destroy(Request $request, HireProfession $profession, AuditLogger $audit): RedirectResponse
    {
        if ($profession->profiles()->exists() || $profession->serviceRequests()->exists()) {
            return redirect()
                ->route('admin.hireme.professions.index')
                ->withErrors([
                    'profession' => $profession->name_en.' is used by existing profiles or requests. Hide it instead of deleting.',
                ]);
        }

        $audit->log('admin.hire_profession_deleted', $request->user(), $profession, [
            'code' => $profession->code,
            'name_en' => $profession->name_en,
        ]);

        $profession->delete();

        return redirect()
            ->route('admin.hireme.professions.index')
            ->with('status', 'Profession deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?HireProfession $profession = null): array
    {
        if ($profession === null) {
            $request->merge([
                'code' => $this->normalizeCode((string) ($request->input('code') ?: $request->input('name_en'))),
            ]);
        }

        $rules = [
            'name_en' => ['required', 'string', 'max:80'],
            'name_mm' => ['nullable', 'string', 'max:120'],
            'icon' => ['nullable', 'string', Rule::in(array_keys(HireProfession::ICONS))],
            'group' => ['nullable', 'string', Rule::in(array_keys(HireProfession::GROUPS))],
            'description' => ['nullable', 'string', 'max:2000'],
            'requires_license' => ['nullable', 'boolean'],
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
        ];

        if ($profession === null) {
            $rules['code'] = [
                'required',
                'string',
                'max:50',
                'regex:/^[a-z][a-z0-9_]*$/',
                Rule::unique('hire_professions', 'code'),
            ];
        }

        return $request->validate($rules);
    }

    private function normalizeCode(string $value): string
    {
        return Str::slug(trim($value), '_');
    }

    private function commissionBps(mixed $percent): ?int
    {
        if ($percent === null || $percent === '') {
            return null;
        }

        return (int) round(((float) $percent) * 100);
    }
}
