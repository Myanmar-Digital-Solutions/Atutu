<?php

namespace App\Http\Controllers\Admin;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\Publisher;
use App\Modules\Users\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminPublisherController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');

        if (! in_array($status, ['all', ...Publisher::STATUSES], true)) {
            $status = 'all';
        }

        $publishers = Publisher::query()
            ->with('owner:id,name,phone')
            ->withCount(['products' => fn ($query) => $query->where('product_type', Product::TYPE_EBOOK)])
            ->when($search !== '', fn ($query) => $query->where(
                fn ($query) => $query
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%'),
            ))
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate(100)
            ->withQueryString();

        return view('admin.shop.publishers.index', [
            'publishers' => $publishers,
            'search' => $search,
            'status' => $status,
            'totals' => [
                'all' => Publisher::query()->count(),
                'active' => Publisher::query()->where('status', Publisher::STATUS_ACTIVE)->count(),
                'suspended' => Publisher::query()->where('status', Publisher::STATUS_SUSPENDED)->count(),
                'ebooks' => Product::query()
                    ->where('product_type', Product::TYPE_EBOOK)
                    ->whereNotNull('publisher_id')
                    ->count(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('admin.shop.publishers.form', [
            'publisher' => new Publisher(['status' => Publisher::STATUS_ACTIVE]),
        ]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $publisher = Publisher::query()->create(
            $this->validated($request) + ['created_by' => $request->user()->id],
        );

        $audit->log('admin.publisher_created', $request->user(), $publisher, [
            'name' => $publisher->name,
        ]);

        return redirect()
            ->route('admin.shop.publishers.index')
            ->with('status', 'Publisher "'.$publisher->name.'" created.');
    }

    public function edit(Publisher $publisher): View
    {
        return view('admin.shop.publishers.form', ['publisher' => $publisher]);
    }

    public function update(Request $request, Publisher $publisher, AuditLogger $audit): RedirectResponse
    {
        $publisher->fill($this->validated($request, $publisher))->save();

        $audit->log('admin.publisher_updated', $request->user(), $publisher, [
            'name' => $publisher->name,
            'status' => $publisher->status,
        ]);

        return redirect()
            ->route('admin.shop.publishers.index')
            ->with('status', 'Publisher "'.$publisher->name.'" updated.');
    }

    public function toggle(Publisher $publisher, AuditLogger $audit): RedirectResponse
    {
        $publisher->forceFill([
            'status' => $publisher->isActive()
                ? Publisher::STATUS_SUSPENDED
                : Publisher::STATUS_ACTIVE,
        ])->save();

        $audit->log('admin.publisher_status_updated', request()->user(), $publisher, [
            'status' => $publisher->status,
        ]);

        return back()->with(
            'status',
            'Publisher "'.$publisher->name.'" is now '.$publisher->status.'.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Publisher $publisher = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => [
                'nullable',
                'string',
                'max:180',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('publishers', 'slug')->ignore($publisher?->id),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'website' => ['nullable', 'url', 'max:255'],
            'logo_url' => ['nullable', 'url', 'max:500'],
            'owner_phone' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', Rule::in(Publisher::STATUSES)],
        ]);

        $slug = isset($validated['slug']) && $validated['slug'] !== ''
            ? $validated['slug']
            : Str::slug($validated['name']);

        $validated['slug'] = $this->uniqueSlug($slug !== '' ? $slug : 'publisher', $publisher?->id);
        $validated['status'] = $validated['status'] ?? Publisher::STATUS_ACTIVE;

        $phone = trim((string) ($validated['owner_phone'] ?? ''));

        if ($phone !== '') {
            $owner = User::query()->byPhone($phone)->first();

            if ($owner === null) {
                throw ValidationException::withMessages([
                    'owner_phone' => ['No Atutu account uses this phone number.'],
                ]);
            }

            $validated['user_id'] = $owner->id;
        } else {
            $validated['user_id'] = null;
        }

        unset($validated['owner_phone']);

        return $validated;
    }

    private function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $slug = $base;
        $suffix = 2;

        while (Publisher::withTrashed()
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
